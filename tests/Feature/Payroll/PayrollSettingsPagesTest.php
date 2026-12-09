<?php

namespace Tests\Feature\Payroll;

use App\Models\PayrollRateSet;
use App\Models\PayrollRun;
use App\Models\PayrollSetting;
use App\Models\PayrollTaxBandSet;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Payroll settings: start month, SSNIT rates and PAYE bands with effective dates (placeholder figures only). */
class PayrollSettingsPagesTest extends TestCase
{
    use PayrollConfigTrait;
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        // The migration made the permissions; give this user the payroll one directly, like payroll:grant does.
        $this->user = User::factory()->create();
        $this->user->givePermissionTo('manage payroll');
    }

    private function ratesPayload(array $o = []): array
    {
        return $o + ['effective_from' => '2027-01-01', 'ssnit_employee_pct' => '5.5', 'ssnit_employer_pct' => '13', 'tier1_pct' => '13.5', 'tier2_pct' => '5'];
    }

    private function bandsPayload(array $o = []): array
    {
        return $o + ['effective_from' => '2027-01-01', 'bands' => [
            ['width' => '588', 'rate' => '0'], ['width' => '110', 'rate' => '5'], ['width' => '', 'rate' => '17.5'], ['width' => '', 'rate' => ''],
        ]];
    }

    public function test_the_page_opens_empty_and_warns_nothing_is_built_in(): void
    {
        $this->actingAs($this->user)->get(route('payroll.settings'))
            ->assertOk()
            ->assertSee('No SSNIT rates yet')
            ->assertSee('No PAYE bands yet')
            ->assertSee('January 2027');
    }

    public function test_the_pages_are_never_cached(): void
    {
        $header = $this->actingAs($this->user)->get(route('payroll.settings'))->headers->get('Cache-Control');
        $this->assertStringContainsString('no-store', $header);
    }

    public function test_add_a_rate_set_with_an_optional_cap(): void
    {
        $this->actingAs($this->user)->post(route('payroll.settings.rates.store'), $this->ratesPayload(['ssnit_max_insurable' => '69000']))
            ->assertSessionHasNoErrors();

        $set = PayrollRateSet::first();
        $this->assertSame('5.5000', $set->ssnit_employee_pct);
        $this->assertSame('69000.00', $set->ssnit_max_insurable);
        $this->assertNull($set->ssnit_min_insurable);
        $this->assertSame($this->user->id, $set->created_by);
    }

    public function test_tier_one_plus_tier_two_must_equal_employee_plus_employer(): void
    {
        $this->actingAs($this->user)->post(route('payroll.settings.rates.store'), $this->ratesPayload(['tier1_pct' => '14']))
            ->assertSessionHasErrors('tier1_pct');

        $this->assertSame(0, PayrollRateSet::count());
    }

    public function test_rates_reject_a_duplicate_date_a_bad_percentage_and_max_below_min(): void
    {
        PayrollRateSet::create($this->ratesPayload());

        $this->actingAs($this->user)->post(route('payroll.settings.rates.store'), $this->ratesPayload())->assertSessionHasErrors('effective_from');
        $this->actingAs($this->user)->post(route('payroll.settings.rates.store'), $this->ratesPayload(['effective_from' => '2027-06-01', 'ssnit_employee_pct' => '120']))->assertSessionHasErrors('ssnit_employee_pct');
        $this->actingAs($this->user)->post(route('payroll.settings.rates.store'), $this->ratesPayload(['effective_from' => '2027-06-01', 'ssnit_min_insurable' => '500', 'ssnit_max_insurable' => '400']))->assertSessionHasErrors('ssnit_max_insurable');
        $this->assertSame(1, PayrollRateSet::count());
    }

    public function test_add_a_band_set_ignoring_blank_rows(): void
    {
        $this->actingAs($this->user)->post(route('payroll.settings.bands.store'), $this->bandsPayload())->assertSessionHasNoErrors();

        $bands = PayrollTaxBandSet::first()->bands;
        $this->assertCount(3, $bands);
        $this->assertSame(['588.00', '110.00', null], $bands->pluck('band_width')->all());
        $this->assertSame(['0.0000', '5.0000', '17.5000'], $bands->pluck('rate_pct')->all());
        $this->assertSame([1, 2, 3], $bands->pluck('position')->all());
    }

    public function test_the_last_band_must_have_no_width_and_the_others_must_have_one(): void
    {
        $withWidthOnLast = $this->bandsPayload(['bands' => [['width' => '588', 'rate' => '0'], ['width' => '110', 'rate' => '5']]]);
        $this->actingAs($this->user)->post(route('payroll.settings.bands.store'), $withWidthOnLast)->assertSessionHasErrors('bands');

        $missingWidth = $this->bandsPayload(['bands' => [['width' => '', 'rate' => '0'], ['width' => '', 'rate' => '5']]]);
        $this->actingAs($this->user)->post(route('payroll.settings.bands.store'), $missingWidth)->assertSessionHasErrors('bands');

        $none = $this->bandsPayload(['bands' => [['width' => '', 'rate' => '']]]);
        $this->actingAs($this->user)->post(route('payroll.settings.bands.store'), $none)->assertSessionHasErrors('bands');

        $this->assertSame(0, PayrollTaxBandSet::count());
    }

    public function test_the_start_month_can_change_but_not_past_an_existing_run(): void
    {
        $this->actingAs($this->user)->put(route('payroll.settings.start-month'), ['start_month' => '2027-03'])->assertSessionHasNoErrors();
        $this->assertSame('2027-03', PayrollSetting::startMonth());

        PayrollRun::create(['period' => '2027-03']);
        $this->actingAs($this->user)->put(route('payroll.settings.start-month'), ['start_month' => '2027-05'])->assertSessionHasErrors('start_month');
        $this->actingAs($this->user)->put(route('payroll.settings.start-month'), ['start_month' => 'nonsense'])->assertSessionHasErrors('start_month');
        $this->assertSame('2027-03', PayrollSetting::startMonth());
    }

    public function test_an_unused_set_can_be_deleted_but_one_a_finalised_run_used_cannot(): void
    {
        $this->seedRates('2027-01-01');
        $this->seedRates('2027-06-01');
        [$old, $new] = [PayrollRateSet::orderBy('effective_from')->first(), PayrollRateSet::orderByDesc('effective_from')->first()];
        [$oldBands, $newBands] = [PayrollTaxBandSet::orderBy('effective_from')->first(), PayrollTaxBandSet::orderByDesc('effective_from')->first()];

        PayrollRun::create(['period' => '2027-02', 'status' => 'finalised', 'rates_snapshot' => ['rate_set_id' => $old->id, 'band_set_id' => $oldBands->id]]);

        $this->actingAs($this->user)->delete(route('payroll.settings.rates.destroy', $old))->assertSessionHas('error');
        $this->actingAs($this->user)->delete(route('payroll.settings.bands.destroy', $oldBands))->assertSessionHas('error');
        $this->assertSame(2, PayrollRateSet::count());

        $this->actingAs($this->user)->delete(route('payroll.settings.rates.destroy', $new))->assertSessionHas('success');
        $this->actingAs($this->user)->delete(route('payroll.settings.bands.destroy', $newBands))->assertSessionHas('success');
        $this->assertSame(1, PayrollRateSet::count());
        $this->assertSame(1, PayrollTaxBandSet::count());
        $this->assertDatabaseCount('payroll_tax_bands', 5);   // the deleted set's bands went with it
    }
}
