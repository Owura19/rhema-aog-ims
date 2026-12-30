<?php

namespace Tests\Feature\Funeral;

use App\Models\FuneralDuesPayment;
use App\Models\FuneralEvent;
use App\Models\FuneralLevyPayment;
use App\Models\FuneralMembership;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/** The read-only "Funeral Board" card on the Finance Report. */
class FuneralFinanceCardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);

        $a = FuneralMembership::create(['funeral_member_no' => 1, 'full_name' => 'Zz One']);
        $b = FuneralMembership::create(['funeral_member_no' => 2, 'full_name' => 'Zz Two']);
        $c = FuneralMembership::create(['funeral_member_no' => 3, 'full_name' => 'Zz Three']);
        $e1 = FuneralEvent::create(['deceased_name' => 'Zz Dead One', 'levy_amount' => '10.00']);
        $e2 = FuneralEvent::create(['deceased_name' => 'Zz Dead Two', 'levy_amount' => '10.00']);

        $due = fn ($m, $period, $amount, $date, $status = 'COMPLETED') => FuneralDuesPayment::create([
            'funeral_membership_id' => $m->id, 'period' => $period, 'amount' => $amount, 'payment_date' => $date, 'status' => $status]);
        $due($a, '2026-01', '10.00', '2026-08-02');
        $due($a, '2026-02', '10.00', '2026-08-20');
        $due($a, '2026-03', '10.00', '2026-09-05');
        $due($a, '2020-01', '5.00', '2025-08-10');
        $due($c, '2026-04', '10.00', '2026-08-03', 'VOID');   // voided: not counted, and not a payer

        $levy = fn ($m, $e, $date) => FuneralLevyPayment::create([
            'funeral_membership_id' => $m->id, 'funeral_event_id' => $e->id, 'amount' => '10.00', 'payment_date' => $date]);
        $levy($a, $e1, '2026-08-12');
        $levy($b, $e2, '2026-09-01');
    }

    private function user(array $permissions): User
    {
        $user = User::factory()->create();
        foreach ($permissions as $p) {
            $user->givePermissionTo(Permission::findOrCreate($p, 'web'));
        }

        return $user;
    }

    private function report(User $user, array $query = [])
    {
        return $this->actingAs($user)->get(route('finance.report', $query))->assertOk();
    }

    public function test_a_user_with_both_permissions_sees_the_card_and_the_label(): void
    {
        $this->report($this->user(['view finance', 'view funeral']), ['year' => 2026])
            ->assertSee('Funeral Board')
            ->assertSee('Funeral Board: per imported records, to 5 Sep 2026. Not part of the Finance totals.')
            ->assertSee('entry dates');
    }

    public function test_it_is_hidden_with_only_one_of_the_two_permissions(): void
    {
        $this->report($this->user(['view finance']), ['year' => 2026])->assertDontSee('per imported records')->assertViewHas('funeral', null);
        $this->actingAs($this->user(['view funeral']))->get(route('finance.report'))->assertForbidden();
    }

    public function test_the_totals_match_the_fixture_for_the_year(): void
    {
        $funeral = $this->report($this->user(['view finance', 'view funeral']), ['year' => 2026])->viewData('funeral');

        $this->assertSame(3, $funeral['dues_count']);
        $this->assertSame('30.00', $funeral['dues_total']);
        $this->assertSame(2, $funeral['levy_count']);
        $this->assertSame('20.00', $funeral['levy_total']);
        $this->assertSame(2, $funeral['members_paid']);   // the voided payer is not counted
        $this->assertSame([['year' => 2026, 'count' => 3, 'total' => '30.00']], $funeral['per_year']);
        $this->assertSame('2026-09-05', $funeral['records_to']);
    }

    public function test_the_month_filter_applies_to_the_payment_date(): void
    {
        $funeral = $this->report($this->user(['view finance', 'view funeral']), ['year' => 2026, 'month' => 8])->viewData('funeral');

        $this->assertSame(2, $funeral['dues_count']);
        $this->assertSame('20.00', $funeral['dues_total']);
        $this->assertSame(1, $funeral['levy_count']);
        $this->assertSame(1, $funeral['members_paid']);
    }

    public function test_a_date_range_overrides_year_and_month_and_includes_both_ends(): void
    {
        $user = $this->user(['view finance', 'view funeral']);

        $r = $this->report($user, ['year' => 2026, 'month' => 1, 'date_from' => '2026-08-20', 'date_to' => '2026-09-01'])->viewData('funeral');
        $this->assertSame(1, $r['dues_count']);      // the 20 Aug payment; 2 Aug and 5 Sep fall outside
        $this->assertSame('10.00', $r['dues_total']);
        $this->assertSame(1, $r['levy_count']);      // the 1 Sep levy, last day included
        $this->assertSame(2, $r['members_paid']);

        $open = $this->report($user, ['date_from' => '2025-01-01'])->viewData('funeral');
        $this->assertSame(4, $open['dues_count']);
        $this->assertSame([2025, 2026], array_column($open['per_year'], 'year'));
    }

    public function test_a_period_with_no_payments_shows_zeros_not_an_error(): void
    {
        $funeral = $this->report($this->user(['view finance', 'view funeral']), ['year' => 2019])->viewData('funeral');

        $this->assertSame(0, $funeral['dues_count']);
        $this->assertSame('0.00', $funeral['dues_total']);
        $this->assertSame(0, $funeral['members_paid']);
        $this->assertSame([], $funeral['per_year']);
    }

    public function test_the_card_is_absent_before_anything_is_imported(): void
    {
        FuneralLevyPayment::query()->delete();
        FuneralDuesPayment::query()->delete();

        $this->report($this->user(['view finance', 'view funeral']), ['year' => 2026])->assertDontSee('per imported records');
    }

    public function test_a_bad_date_range_still_shows_the_error_and_no_card(): void
    {
        $this->report($this->user(['view finance', 'view funeral']), ['date_from' => '2026-09-10', 'date_to' => '2026-08-01'])
            ->assertSee('must not be later')->assertDontSee('per imported records');
    }

    public function test_the_exports_and_the_api_do_not_carry_the_card(): void
    {
        $user = $this->user(['view finance', 'view funeral']);

        foreach (['finance.export', 'finance.pdf'] as $name) {
            $body = (string) $this->actingAs($user)->get(route($name, ['year' => 2026]))->getContent();
            $this->assertStringNotContainsString('per imported records', $body, $name);
        }
        foreach (Route::getRoutes() as $route) {
            if (str_starts_with($route->uri(), 'api/')) {
                $this->assertStringNotContainsString('FuneralFinanceSummary', (string) $route->getActionName());
            }
        }
        $this->assertStringNotContainsString('FuneralFinanceSummary', file_get_contents(app_path('Http/Controllers/WeeklyReportController.php')));
        $this->assertStringNotContainsString('funeral', strtolower(file_get_contents(resource_path('views/finance/pdf.blade.php'))));
    }
}
