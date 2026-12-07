<?php

namespace Tests\Feature\Harvest;

use App\Models\Harvest;
use App\Models\Pledge;
use App\Models\PledgePayment;
use App\Models\PledgePurpose;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\View;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** The Pledges Report's "Paid from / Paid to" filter: what was received, on the screen and in the PDF. */
class PledgeReportPaidDatesTest extends TestCase
{
    use RefreshDatabase;

    private const DAY = ['paid_from' => '2026-12-06', 'paid_to' => '2026-12-06'];

    private Harvest $harvest;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->actingAs(User::factory()->create()->assignRole('Super Admin'));
        $this->harvest = Harvest::create(['name' => 'Year End Harvest', 'year' => 2026, 'target_amount' => 20000, 'status' => 'Active']);

        // Made in August, paid before, on and after the day
        $this->pledge('Old pledger', 1000, '2026-08-10', true, ['2026-11-30' => 100, '2026-12-06' => 250, '2026-12-07' => 40]);
        // Made on the day, two payments that day
        $this->pledge('Day pledger', 500, '2026-12-06', true, ['2026-12-06' => 300]);
        $this->pay(Pledge::where('pledger_name', 'Day pledger')->first(), 75, '2026-12-06');
        // Not tagged to the campaign
        $this->pledge('Building pledger', 800, '2026-09-01', false, ['2026-12-06' => 60], 'Building Fund');
        // No payment in the range
        $this->pledge('Early pledger', 400, '2026-12-06', true, ['2026-12-01' => 400]);
        // Its only payment on the day was deleted
        $this->pledge('Voided pledger', 900, '2026-08-10', true, ['2026-12-06' => 999]);
        Pledge::where('pledger_name', 'Voided pledger')->first()->payments()->first()->delete();
        // Cancelled pledges stay out, whatever was paid
        $this->pledge('Cancelled pledger', 700, '2026-12-06', true, ['2026-12-06' => 33]);
        Pledge::where('pledger_name', 'Cancelled pledger')->update(['status' => 'Cancelled']);
    }

    private function pledge(string $name, float $amount, string $made, bool $campaign, array $payments, string $purpose = 'Harvest'): Pledge
    {
        $pledge = Pledge::create([
            'pledger_name' => $name, 'pledge_purpose_id' => PledgePurpose::firstOrCreate(['name' => $purpose])->id,
            'harvest_id' => $campaign ? $this->harvest->id : null, 'amount_pledged' => $amount, 'date_pledged' => $made, 'status' => 'Active',
        ]);
        foreach ($payments as $date => $paid) {
            $this->pay($pledge, $paid, $date);
        }

        return $pledge;
    }

    private function pay(Pledge $pledge, float $amount, string $date): void
    {
        $pledge->payments()->create(['amount' => $amount, 'payment_date' => $date, 'payment_method' => 'Cash']);
    }

    private function report(array $query = []): TestResponse
    {
        return $this->get(route('pledges.report', $query))->assertOk();
    }

    /** @return array<string, float> pledger => what the report says was received */
    private function received(TestResponse $response): array
    {
        return $response->viewData('pledges')->mapWithKeys(fn ($r) => [$r->name => $r->received])->sortKeys()->all();
    }

    /** The PDF's HTML, as the download builds it. */
    private function pdf(array $query): string
    {
        $data = null;
        View::composer('pledges.pdf.report', function ($view) use (&$data) {
            $data = $view->getData();
        });
        $response = $this->get(route('pledges.report.pdf', $query))->assertOk();
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));

        return view('pledges.pdf.report', \Illuminate\Support\Arr::except($data, ['__env', 'app', 'errors']))->render();
    }

    public function test_a_paid_range_picks_up_pledges_made_on_other_dates(): void
    {
        $response = $this->report(self::DAY);

        $this->assertSame(['Building pledger' => 60.0, 'Day pledger' => 375.0, 'Old pledger' => 250.0], $this->received($response));
        $response->assertSee('Payments received 06 Dec 2026 to 06 Dec 2026')->assertSee('Received in range');
    }

    public function test_received_is_the_sum_of_the_payments_in_the_range(): void
    {
        $totals = $this->report(self::DAY)->viewData('totals');

        $this->assertSame(685.0, $totals['received']);
        // every live payment of that day, except the cancelled pledge's
        $this->assertSame(
            (float) PledgePayment::whereDate('payment_date', '2026-12-06')->whereHas('pledge', fn ($q) => $q->where('status', '!=', 'Cancelled'))->sum('amount'),
            $totals['received'],
        );
    }

    public function test_deleted_payments_are_left_out(): void
    {
        $response = $this->report(self::DAY);

        $this->assertArrayNotHasKey('Voided pledger', $this->received($response));
        $response->assertDontSee('999.00');
    }

    public function test_pledged_paid_balance_and_outstanding_still_describe_the_whole_pledge(): void
    {
        $all = $this->report()->viewData('pledges')->keyBy('name');
        $ranged = $this->report(self::DAY);

        foreach ($ranged->viewData('pledges') as $row) {
            foreach (['pledged', 'paid', 'balance', 'percent'] as $figure) {
                $this->assertSame($all[$row->name]->{$figure}, $row->{$figure}, "{$row->name} {$figure}");
            }
        }
        // Old: 1000 - 390; Day: 500 - 375; Building: 800 - 60
        $this->assertSame(1475.0, $ranged->viewData('totals')['outstanding']);
        $this->assertSame(
            array_sum($all->only(['Old pledger', 'Day pledger', 'Building pledger'])->pluck('balance')->all()),
            $ranged->viewData('totals')['outstanding'],
        );
    }

    public function test_either_end_may_be_open_and_both_ends_are_included(): void
    {
        $from = $this->report(['paid_from' => '2026-12-07']);
        $this->assertSame(['Old pledger' => 40.0], $this->received($from));
        $from->assertSee('Payments received from 07 Dec 2026');

        $to = $this->report(['paid_to' => '2026-11-30']);
        $this->assertSame(['Old pledger' => 100.0], $this->received($to));
        $to->assertSee('Payments received up to 30 Nov 2026');

        $this->assertSame(725.0, $this->report(['paid_from' => '2026-12-06', 'paid_to' => '2026-12-07'])->viewData('totals')['received']);
    }

    public function test_the_other_filters_still_pick_the_pledges(): void
    {
        // The Building Fund payment is of that day but its pledge is not in the campaign
        $campaign = $this->report(self::DAY + ['harvest' => $this->harvest->id]);
        $this->assertSame(['Day pledger' => 375.0, 'Old pledger' => 250.0], $this->received($campaign));
        $this->assertSame(625.0, $campaign->viewData('totals')['received']);

        $this->assertSame(['Day pledger' => 375.0], $this->received($this->report(self::DAY + ['date_from' => '2026-12-06', 'date_to' => '2026-12-06'])));
        $this->assertSame(['Building pledger' => 60.0], $this->received($this->report(self::DAY + ['purpose' => PledgePurpose::where('name', 'Building Fund')->value('id')])));
        $this->assertSame([], $this->received($this->report(self::DAY + ['year' => 2025])));
        $this->assertSame([], $this->received($this->report(self::DAY + ['payment_status' => 'paid'])));
    }

    public function test_without_a_paid_filter_there_is_no_column_card_or_note(): void
    {
        foreach ([[], ['paid_from' => '', 'paid_to' => ''], ['date_from' => '2026-12-06', 'date_to' => '2026-12-06']] as $query) {
            $response = $this->report($query);

            $response->assertDontSee('Received')->assertDontSee('(all time)')->assertSee('Pledged from')->assertSee('Pledged to');
            $this->assertFalse($response->viewData('byPayment'));
        }

        $totals = $this->report()->viewData('totals');
        $this->assertSame([5, 3600.0, 1225.0], [$totals['count'], $totals['pledged'], $totals['paid']]);

        // the pledge-date filter works as before: the pledges made that day, with everything they paid
        $made = $this->report(['date_from' => '2026-12-06', 'date_to' => '2026-12-06']);
        $this->assertSame(['Day pledger', 'Early pledger'], $made->viewData('pledges')->pluck('name')->sort()->values()->all());
        $this->assertSame(775.0, $made->viewData('totals')['paid']);

        $this->assertStringNotContainsString('Received', $this->pdf([]));
    }

    public static function badRanges(): array
    {
        return [
            'from after to'       => [['paid_from' => '2026-12-07', 'paid_to' => '2026-12-06'], 'The Paid from date must not be later than the Paid to date.'],
            'not a real date'     => [['paid_from' => '2026-02-31'], 'The Paid from date is not a valid date.'],
            'not a date'          => [['paid_to' => 'yesterday'], 'The Paid to date is not a valid date.'],
            'a list, not a value' => [['paid_to' => ['2026-12-06']], 'The Paid to date is not a valid date.'],
        ];
    }

    #[DataProvider('badRanges')]
    public function test_a_bad_range_shows_the_error_and_no_figures(array $query, string $message): void
    {
        $response = $this->report($query)->assertSee($message)->assertDontSee('Payments received');

        $this->assertCount(0, $response->viewData('pledges'));
        $this->assertSame(0, (int) array_sum($response->viewData('totals')));

        // no PDF with wrong figures either: back to the screen with the same filters
        $this->get(route('pledges.report.pdf', $query))->assertRedirect(route('pledges.report', $query));
    }

    public function test_the_pdf_follows_the_filters(): void
    {
        $html = $this->pdf(self::DAY + ['harvest' => $this->harvest->id]);

        $this->assertStringContainsString('Payments received 06 Dec 2026 to 06 Dec 2026', $html);
        $this->assertStringContainsString('Received in range', $html);
        $this->assertStringContainsString('GHS 625.00', $html);
        $this->assertStringContainsString('Old pledger', $html);
        $this->assertStringNotContainsString('Building pledger', $html);
        $this->assertStringNotContainsString('Early pledger', $html);
    }

    public function test_the_download_link_and_the_form_keep_the_paid_dates(): void
    {
        $this->report(self::DAY)
            ->assertSee(route('pledges.report.pdf', self::DAY))
            ->assertSee('name="paid_from" value="2026-12-06"', false)
            ->assertSee('name="paid_to" value="2026-12-06"', false);
    }

    public function test_it_changes_no_data(): void
    {
        $before = [Pledge::withTrashed()->orderBy('id')->get()->toJson(), PledgePayment::withTrashed()->orderBy('id')->get()->toJson()];

        $this->report(self::DAY);
        $this->pdf(self::DAY);

        $this->assertSame($before, [Pledge::withTrashed()->orderBy('id')->get()->toJson(), PledgePayment::withTrashed()->orderBy('id')->get()->toJson()]);
    }
}
