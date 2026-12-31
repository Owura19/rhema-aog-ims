<?php

namespace Tests\Feature\Funeral;

use App\Models\FuneralMembership;
use App\Services\Funeral\FuneralStanding;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

/**
 * FuneralStanding::for(): dues owed from dues_start at the dated rate schedule, a month falling due
 * once it has ended, the split at the cut-over, levies from funeral_levy_liabilities, advance months,
 * and the "per records to" caption. Read-only; money in whole pesewas.
 */
class FuneralStandingTest extends TestCase
{
    use FuneralFixtures;
    use RefreshDatabase;

    private function standing(FuneralMembership $m, string $asOf = '2027-01-15'): array
    {
        return app(FuneralStanding::class)->for($m, Carbon::parse($asOf));
    }

    // ── dues owed and when a month falls due ────────────────────────────────

    public function test_months_fall_due_once_they_have_ended_so_the_current_month_is_not_arrears(): void
    {
        $m = $this->membership(['dues_start' => '2026-11']);

        $s = $this->standing($m, '2027-01-15');

        $this->assertSame(['2026-11', '2026-12'], array_column($s['dues']['unpaid'], 'period'));
        $this->assertSame(2, $s['dues']['months_unpaid']);
        $this->assertSame(['months' => 2, 'amount' => '20.00', 'cents' => 2000], $s['dues']['arrears_before']);
        $this->assertSame(['months' => 0, 'amount' => '0.00', 'cents' => 0], $s['dues']['arrears_from']);
        $this->assertSame('2026-11', $s['dues']['oldest_unpaid']);
        $this->assertSame(['period' => '2027-01', 'owed' => '10.00', 'paid' => '0.00', 'paid_in_full' => false, 'due_after' => '2027-01-31'], $s['dues']['current_month']);
        $this->assertSame('arrears', $s['verdict']);
    }

    public function test_the_first_of_the_month_does_not_yet_owe_that_month_and_the_second_month_does(): void
    {
        $m = $this->membership(['dues_start' => '2026-12']);

        $this->assertSame(['2026-12'], array_column($this->standing($m, '2027-01-01')['dues']['unpaid'], 'period'));
        $this->assertSame(['2026-12', '2027-01'], array_column($this->standing($m, '2027-02-01')['dues']['unpaid'], 'period'));
    }

    public function test_the_rate_schedule_changes_on_the_first_month_of_2024(): void
    {
        $m = $this->membership(['dues_start' => '2023-11']);

        $s = $this->standing($m, '2024-02-10');

        $this->assertSame([['2023-11', '5.00'], ['2023-12', '5.00'], ['2024-01', '10.00']], array_map(fn ($r) => [$r['period'], $r['owed']], $s['dues']['unpaid']));
        $this->assertSame('20.00', $s['dues']['arrears_total']['amount']);
    }

    public function test_months_before_the_first_rate_use_the_earliest_rate(): void
    {
        $m = $this->membership(['dues_start' => '1999-12']);

        $first = $this->standing($m, '2000-02-10')['dues']['unpaid'][0];

        $this->assertSame(['1999-12', '5.00'], [$first['period'], $first['owed']]);
    }

    public function test_it_stops_loudly_when_no_rate_is_configured(): void
    {
        DB::table('funeral_dues_rates')->delete();
        $m = $this->membership();

        $this->expectException(RuntimeException::class);
        $this->standing($m);
    }

    // ── what counts as paid ─────────────────────────────────────────────────

    public function test_a_member_paid_up_to_the_last_ended_month_is_in_good_standing(): void
    {
        $m = $this->membership(['dues_start' => '2026-01']);
        $this->paidDuesRange($m, '2026-01', '2026-12');

        $s = $this->standing($m);

        $this->assertSame('good', $s['verdict']);
        $this->assertSame(0, $s['dues']['months_unpaid']);
        $this->assertSame(12, $s['dues']['months_due']);
        $this->assertNull($s['dues']['oldest_unpaid']);
        $this->assertSame(0, $s['total_owed']['cents']);
    }

    public function test_a_part_paid_month_is_unpaid_with_its_shortfall_and_an_overpayment_does_not_carry_over(): void
    {
        $m = $this->membership(['dues_start' => '2026-10']);
        $this->paidDues($m, '2026-10', '5.00');    // part
        $this->paidDues($m, '2026-11', '25.00');   // over: Dec is not covered by it

        $s = $this->standing($m);

        $this->assertSame([['2026-10', '10.00', '5.00', '5.00'], ['2026-12', '10.00', '0.00', '10.00']],
            array_map(fn ($r) => [$r['period'], $r['owed'], $r['paid'], $r['short']], $s['dues']['unpaid']));
        $this->assertSame('15.00', $s['dues']['arrears_total']['amount']);
    }

    public function test_two_payments_for_one_month_add_up(): void
    {
        $m = $this->membership(['dues_start' => '2026-12']);
        $this->paidDues($m, '2026-12', '4.00');
        $this->paidDues($m, '2026-12', '6.00');

        $this->assertSame('good', $this->standing($m)['verdict']);
    }

    public function test_money_is_summed_in_whole_pesewas_not_floats(): void
    {
        $m = $this->membership(['dues_start' => '2026-12']);
        foreach (['3.33', '3.33', '3.34'] as $amount) {
            $this->paidDues($m, '2026-12', $amount);
        }

        $s = $this->standing($m);

        $this->assertSame(0, $s['dues']['months_unpaid']);
        $this->assertIsInt($s['total_owed']['cents']);
    }

    public function test_voided_dues_are_ignored_whatever_their_origin(): void
    {
        $m = $this->membership(['dues_start' => '2026-12']);
        $this->paidDues($m, '2026-12', null, 'VOID');
        $this->paidDues($m, '2026-12', null, 'VOID', 'recorded');

        $this->assertSame(['2026-12'], array_column($this->standing($m)['dues']['unpaid'], 'period'));
    }

    public function test_imported_and_recorded_payments_both_count(): void
    {
        $m = $this->membership(['dues_start' => '2026-11']);
        $this->paidDues($m, '2026-11', null, 'COMPLETED', 'imported');
        $this->paidDues($m, '2026-12', null, 'COMPLETED', 'recorded');

        $this->assertSame('good', $this->standing($m)['verdict']);
    }

    public function test_a_payment_for_a_month_before_dues_start_is_not_an_error_and_pays_nothing_owed(): void
    {
        $m = $this->membership(['dues_start' => '2026-12']);
        $this->paidDues($m, '2026-01');

        $s = $this->standing($m);

        $this->assertSame(['2026-12'], array_column($s['dues']['unpaid'], 'period'));
    }

    // ── the cut-over split ──────────────────────────────────────────────────

    public function test_arrears_are_split_into_before_2027_and_from_2027(): void
    {
        $m = $this->membership(['dues_start' => '2026-11']);
        $this->paidDues($m, '2026-11');

        $s = $this->standing($m, '2027-03-05');   // unpaid: 2026-12, 2027-01, 2027-02

        $this->assertSame(['months' => 1, 'amount' => '10.00', 'cents' => 1000], $s['dues']['arrears_before']);
        $this->assertSame(['months' => 2, 'amount' => '20.00', 'cents' => 2000], $s['dues']['arrears_from']);
        $this->assertSame(['months' => 3, 'amount' => '30.00', 'cents' => 3000], $s['dues']['arrears_total']);
        $this->assertSame('2027-01', $s['dues']['cutover_month']);
    }

    public function test_the_split_follows_the_configured_cutover_date(): void
    {
        config(['funeral.cutover_date' => '2026-12-01']);
        $m = $this->membership(['dues_start' => '2026-11']);

        $s = $this->standing($m, '2027-01-15');   // unpaid: 2026-11, 2026-12

        $this->assertSame(1, $s['dues']['arrears_before']['months']);
        $this->assertSame(1, $s['dues']['arrears_from']['months']);
    }

    // ── start month, withdrawal ─────────────────────────────────────────────

    public function test_no_dues_start_means_start_month_needed_and_no_arrears(): void
    {
        $m = $this->membership(['dues_start' => null]);

        $s = $this->standing($m);

        $this->assertSame('start_needed', $s['verdict']);
        $this->assertSame(0, $s['dues']['months_due']);
        $this->assertSame([], $s['dues']['unpaid']);
        $this->assertSame(0, $s['total_owed']['cents']);
        $this->assertNull($s['dues_start']);
    }

    public function test_a_withdrawn_member_keeps_arrears_up_to_the_withdrawal_month_and_no_more(): void
    {
        $m = $this->membership(['dues_start' => '2026-01', 'is_active' => false, 'withdrawal_date' => '2026-04-10']);
        $this->paidDues($m, '2026-01');
        $this->paidDues($m, '2026-02');

        $s = $this->standing($m);

        $this->assertSame(['2026-03', '2026-04'], array_column($s['dues']['unpaid'], 'period'));
        $this->assertSame(4, $s['dues']['months_due']);
        $this->assertTrue($s['withdrawn']);
        $this->assertSame('2026-04', $s['withdrawal_month']);
        $this->assertSame('arrears', $s['verdict']);
    }

    public function test_a_withdrawn_member_who_paid_everything_owed_is_good_but_still_flagged_withdrawn(): void
    {
        $m = $this->membership(['dues_start' => '2026-01', 'is_active' => false, 'withdrawal_date' => '2026-02-20']);
        $this->paidDuesRange($m, '2026-01', '2026-02');

        $s = $this->standing($m);

        $this->assertSame('good', $s['verdict']);
        $this->assertTrue($s['withdrawn']);
    }

    public function test_a_withdrawal_in_the_current_month_owes_nothing_for_it_until_it_has_ended(): void
    {
        $m = $this->membership(['dues_start' => '2026-12', 'is_active' => false, 'withdrawal_date' => '2027-01-05']);

        $this->assertSame(['2026-12'], array_column($this->standing($m, '2027-01-15')['dues']['unpaid'], 'period'));
        $this->assertSame(['2026-12', '2027-01'], array_column($this->standing($m, '2027-02-15')['dues']['unpaid'], 'period'));
    }

    public function test_an_inactive_member_with_no_withdrawal_date_needs_review_and_no_dues_accrue(): void
    {
        $m = $this->membership(['dues_start' => '2020-01', 'is_active' => false, 'withdrawal_date' => null]);
        $this->paidDues($m, '2020-01');

        $s = $this->standing($m);

        $this->assertSame('needs_review', $s['verdict']);
        $this->assertSame('inactive_undated', $s['needs_review']);
        $this->assertTrue($s['inactive']);
        $this->assertSame(0, $s['dues']['months_due']);
        $this->assertSame([], $s['dues']['unpaid']);
        $this->assertSame(0, $s['dues']['arrears_total']['cents']);
        $this->assertNull($s['dues']['current_month']);
        $this->assertSame(0, $s['total_owed']['cents']);
        $this->assertSame('2020-01', $s['dues_start'], 'the start month is still shown');
    }

    public function test_needs_review_comes_before_start_needed_and_goes_away_once_a_withdrawal_date_is_set(): void
    {
        $m = $this->membership(['dues_start' => null, 'is_active' => false]);
        $this->assertSame('needs_review', $this->standing($m)['verdict']);

        $m->update(['withdrawal_date' => '2026-03-31', 'dues_start' => '2026-01']);

        $s = $this->standing($m->fresh());
        $this->assertNull($s['needs_review']);
        $this->assertSame('arrears', $s['verdict']);
        $this->assertSame(['2026-01', '2026-02', '2026-03'], array_column($s['dues']['unpaid'], 'period'));
    }

    public function test_an_active_member_is_never_flagged_for_review(): void
    {
        $this->assertNull($this->standing($this->membership(['dues_start' => '2026-06']))['needs_review']);
    }

    // ── advance months ──────────────────────────────────────────────────────

    public function test_advance_dues_are_paid_through_the_end_of_the_unbroken_run(): void
    {
        $m = $this->membership(['dues_start' => '2026-01']);
        $this->paidDuesRange($m, '2026-01', '2027-03');

        $s = $this->standing($m, '2027-01-15');

        $this->assertSame('2027-03', $s['dues']['paid_through']);
        $this->assertSame(['2027-02', '2027-03'], $s['dues']['advance']);
        $this->assertSame(2, $s['dues']['advance_months']);
        $this->assertTrue($s['dues']['current_month']['paid_in_full']);
        $this->assertSame('good', $s['verdict']);
    }

    public function test_paid_through_is_the_current_month_when_nothing_is_paid_ahead_and_null_when_it_is_unpaid(): void
    {
        $m = $this->membership(['dues_start' => '2026-12']);
        $this->paidDuesRange($m, '2026-12', '2027-01');
        $this->assertSame('2027-01', $this->standing($m)['dues']['paid_through']);
        $this->assertSame(0, $this->standing($m)['dues']['advance_months']);

        $other = $this->membership(['dues_start' => '2026-12']);
        $this->paidDues($other, '2026-12');
        $this->paidDues($other, '2027-03');   // a gap: January and February unpaid
        $s = $this->standing($other);
        $this->assertNull($s['dues']['paid_through']);
        $this->assertSame(['2027-03'], $s['dues']['advance']);
    }

    // ── levies ──────────────────────────────────────────────────────────────

    public function test_levies_owed_come_from_the_liability_rows_and_are_paid_in_full_or_not_at_all(): void
    {
        $m = $this->membership(['dues_start' => '2026-01']);
        $this->paidDuesRange($m, '2026-01', '2026-12');
        $paid = $this->event(['deceased_name' => 'Zz Paid One']);
        $part = $this->event(['deceased_name' => 'Zz Part One']);
        $none = $this->event(['deceased_name' => 'Zz Unpaid One', 'date_recorded' => '2026-04-02']);
        foreach ([$paid, $part, $none] as $e) {
            $this->owes($m, $e);
        }
        $this->paidLevy($m, $paid);
        $this->paidLevy($m, $part, '4.00');

        $s = $this->standing($m);

        $this->assertSame(3, $s['levies']['owed_count']);
        $this->assertSame(1, $s['levies']['paid_count']);
        $this->assertSame(2, $s['levies']['unpaid_count']);
        $this->assertSame('16.00', $s['levies']['unpaid_amount'], 'what is still owed: 6.00 left of the part-paid levy and the whole of the other');
        $this->assertSame([['Zz Part One', '10.00', '4.00', '6.00'], ['Zz Unpaid One', '10.00', '0.00', '10.00']],
            array_map(fn ($r) => [$r['name'], $r['due'], $r['paid'], $r['short']], $s['levies']['unpaid']));
        $this->assertSame('arrears', $s['verdict'], 'unpaid levies alone put a member in arrears');
        $this->assertSame(1600, $s['total_owed']['cents']);
    }

    public function test_a_voided_levy_payment_does_not_pay_the_levy(): void
    {
        $m = $this->membership();
        $this->paidDuesRange($m, '2026-01', '2026-12');
        $e = $this->event();
        $this->owes($m, $e);
        $this->paidLevy($m, $e, null, 'VOID');

        $this->assertSame(1, $this->standing($m)['levies']['unpaid_count']);
    }

    public function test_the_amount_due_is_the_liability_amount_not_the_current_event_amount(): void
    {
        $m = $this->membership();
        $this->paidDuesRange($m, '2026-01', '2026-12');
        $e = $this->event(['levy_amount' => '10.00']);
        $this->owes($m, $e, '10.00');
        $e->update(['levy_amount' => '15.00']);
        $this->paidLevy($m, $e, '10.00');

        $this->assertSame('good', $this->standing($m)['verdict']);
    }

    public function test_a_levy_for_a_voided_event_is_not_owed(): void
    {
        $m = $this->membership();
        $this->paidDuesRange($m, '2026-01', '2026-12');
        $e = $this->event();
        $this->owes($m, $e);
        $e->forceFill(['status' => 'VOID'])->save();

        $s = $this->standing($m);

        $this->assertSame(0, $s['levies']['owed_count']);
        $this->assertSame('good', $s['verdict']);
    }

    public function test_a_missing_liability_row_says_levies_not_calculated_instead_of_good(): void
    {
        $m = $this->membership(['dues_start' => '2026-01']);
        $this->paidDuesRange($m, '2026-01', '2026-12');
        $this->event();   // dated 29 Mar 2026: the member qualifies by the rule, but no liability row exists

        $s = $this->standing($m);

        $this->assertFalse($s['levies']['calculated']);
        $this->assertSame(1, $s['levies']['missing']);
        $this->assertSame('levies_not_calculated', $s['verdict']);
    }

    public function test_arrears_still_show_as_arrears_when_levies_are_also_not_calculated(): void
    {
        $m = $this->membership(['dues_start' => '2026-01']);
        $this->event();

        $s = $this->standing($m);

        $this->assertSame('arrears', $s['verdict']);
        $this->assertFalse($s['levies']['calculated']);
    }

    public function test_an_event_the_member_does_not_qualify_for_by_the_rule_is_not_missing(): void
    {
        $m = $this->membership(['dues_start' => '2026-06']);
        $this->paidDuesRange($m, '2026-06', '2026-12');
        $this->event(['date_recorded' => '2026-03-29']);   // before the member's dues_start month
        $this->event(['date_recorded' => null]);           // no date: nobody owes it

        $s = $this->standing($m);

        $this->assertTrue($s['levies']['calculated']);
        $this->assertSame('good', $s['verdict']);
    }

    public function test_events_raised_in_the_app_are_not_expected_from_the_backfill(): void
    {
        $m = $this->membership();
        $this->paidDuesRange($m, '2026-01', '2026-12');
        $this->event(['origin' => 'recorded']);

        $this->assertTrue($this->standing($m)['levies']['calculated']);
    }

    // ── "per records to" ────────────────────────────────────────────────────

    public function test_every_result_says_what_the_records_run_to(): void
    {
        $m = $this->membership();
        $this->paidDues($m, '2026-10', null, 'COMPLETED', 'imported', '2026-10-11');
        $this->paidDues($m, '2026-11', null, 'VOID', 'imported', '2026-12-30');   // a voided row is not "records"

        $s = $this->standing($m);

        $this->assertSame('2026-10-11', $s['records_to']);
        $this->assertSame('per records to 11 Oct 2026', $s['per_records_to']);
        $this->assertSame('2027-01-15', $s['as_of']);
    }

    public function test_with_nothing_imported_the_caption_says_so_and_the_verdict_is_not_good(): void
    {
        $m = $this->membership();

        $s = $this->standing($m);

        $this->assertNull($s['records_to']);
        $this->assertSame('no funeral records imported', $s['per_records_to']);
        $this->assertNotSame('good', $s['verdict']);
    }

    public function test_the_start_needed_result_also_carries_the_caption(): void
    {
        $m = $this->membership(['dues_start' => null]);
        $this->paidDues($this->membership(), '2026-10');

        $this->assertSame('per records to 11 Oct 2026', $this->standing($m)['per_records_to']);
    }

    // ── it only reads ───────────────────────────────────────────────────────

    public function test_standing_never_writes(): void
    {
        $m = $this->membership();
        $e = $this->event();
        $this->owes($m, $e);
        $this->paidDues($m, '2026-10');
        $noStart = $this->membership(['dues_start' => null]);
        DB::enableQueryLog();

        $this->standing($m);
        $this->standing($noStart);

        $writes = array_filter(array_column(DB::getQueryLog(), 'query'), fn ($q) => ! str_starts_with(strtolower(ltrim($q)), 'select'));
        $this->assertSame([], array_values($writes));
    }
}
