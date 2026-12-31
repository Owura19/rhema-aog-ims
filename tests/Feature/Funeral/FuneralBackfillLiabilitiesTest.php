<?php

namespace Tests\Feature\Funeral;

use App\Models\FuneralImportRun;
use App\Services\Funeral\FuneralStanding;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * funeral:backfill-liabilities writes funeral_levy_liabilities for IMPORTED funeral events: one row for
 * every membership the FuneralLevyRule says owes the event. Inserts only; safe to run again.
 */
class FuneralBackfillLiabilitiesTest extends TestCase
{
    use FuneralFixtures;
    use RefreshDatabase;

    /** Runs the command and returns [exit code, output]. */
    private function backfill(bool $dry = false): array
    {
        $code = Artisan::call('funeral:backfill-liabilities', $dry ? ['--dry-run' => true] : []);

        return [$code, Artisan::output()];
    }

    private function rows(): array
    {
        return DB::table('funeral_levy_liabilities')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
    }

    // ── who gets a row ──────────────────────────────────────────────────────

    public function test_it_writes_a_row_only_for_memberships_the_rule_says_owe_the_event(): void
    {
        $event = $this->event(['date_recorded' => '2026-03-29', 'levy_amount' => '12.50']);
        $long = $this->membership(['dues_start' => '2016-01']);
        $later = $this->membership(['dues_start' => '2026-04']);                                                     // starts after the event month
        $gone = $this->membership(['dues_start' => '2020-01', 'is_active' => false, 'withdrawal_date' => '2026-03-28']);   // left before it
        $stayed = $this->membership(['dues_start' => '2020-01', 'is_active' => false, 'withdrawal_date' => '2026-03-29']); // left on the day
        $noStart = $this->membership(['dues_start' => null]);
        $review = $this->membership(['dues_start' => '2020-01', 'is_active' => false, 'withdrawal_date' => null]);

        [$code] = $this->backfill();

        $this->assertSame(0, $code);
        $rows = $this->rows();
        $this->assertSame([$long->id, $stayed->id], array_column($rows, 'funeral_membership_id'));
        foreach ($rows as $row) {
            $this->assertSame($event->id, (int) $row['funeral_event_id']);
            $this->assertSame('12.50', $row['amount_due']);
            $this->assertSame('backfill', $row['source']);
            $this->assertNull($row['created_by']);
            $this->assertNotNull($row['created_at']);
        }
        $this->assertNotContains($later->id, array_column($rows, 'funeral_membership_id'));
        $this->assertNotContains($gone->id, array_column($rows, 'funeral_membership_id'));
        $this->assertNotContains($noStart->id, array_column($rows, 'funeral_membership_id'));
        $this->assertNotContains($review->id, array_column($rows, 'funeral_membership_id'));
    }

    public function test_linked_and_holding_area_memberships_are_both_included(): void
    {
        $this->event();
        $linked = $this->membership(['member_id' => 99]);
        $holding = $this->membership(['member_id' => null]);

        $this->backfill();

        $this->assertEqualsCanonicalizing([$linked->id, $holding->id], array_column($this->rows(), 'funeral_membership_id'));
    }

    public function test_only_imported_active_dated_events_with_a_levy_are_used(): void
    {
        $m = $this->membership();
        $good = $this->event();
        $this->event(['origin' => 'recorded']);                   // raised in the app: writes its own rows
        $this->event(['status' => 'VOID']);
        $this->event(['date_recorded' => null]);
        $this->event(['levy_amount' => '0.00']);

        [, $out] = $this->backfill();

        $this->assertSame([$good->id], array_map('intval', array_column($this->rows(), 'funeral_event_id')));
        $this->assertStringContainsString('Events considered: 1', $out);
        $this->assertStringContainsString('Events left out: 1 without a date, 1 with no levy amount', $out);
        $this->assertSame($m->id, (int) $this->rows()[0]['funeral_membership_id']);
    }

    // ── dry run, re-run, never change ───────────────────────────────────────

    public function test_a_dry_run_writes_nothing_and_reports_the_same_counts_as_the_real_run(): void
    {
        $this->event();
        $this->event(['date_recorded' => '2026-04-02']);
        $this->membership();
        $this->membership();

        [$code, $dry] = $this->backfill(true);

        $this->assertSame(0, $code);
        $this->assertSame([], $this->rows());
        $this->assertSame(0, FuneralImportRun::count(), 'a dry run leaves no run record');
        $this->assertStringContainsString('DRY RUN', $dry);
        $this->assertStringContainsString('Owed by the rule: 4', $dry);
        $this->assertStringContainsString('Rows to create: 4', $dry);

        [, $live] = $this->backfill();
        $this->assertStringContainsString('Owed by the rule: 4', $live);
        $this->assertStringContainsString('Rows created: 4', $live);
        $this->assertCount(4, $this->rows());
    }

    public function test_running_it_again_creates_nothing_and_leaves_every_row_as_it_was(): void
    {
        $this->event();
        $this->membership();
        $this->membership();
        $this->backfill();
        $before = $this->rows();

        [$code, $out] = $this->backfill();

        $this->assertSame(0, $code);
        $this->assertSame($before, $this->rows());
        $this->assertStringContainsString('Already have a row: 2', $out);
        $this->assertStringContainsString('Rows created: 0', $out);
    }

    public function test_it_never_updates_or_removes_a_row_and_reports_what_it_left_alone(): void
    {
        $event = $this->event(['levy_amount' => '10.00']);
        $m = $this->membership(['dues_start' => '2020-01']);
        $this->backfill();
        $before = $this->rows();
        $event->update(['levy_amount' => '15.00']);                                      // the amount changed afterwards
        $m->update(['is_active' => false, 'withdrawal_date' => '2026-01-01']);          // and they left before the event

        [, $out] = $this->backfill();

        $this->assertSame($before, $this->rows(), 'no row was changed or removed');
        $this->assertSame('10.00', $this->rows()[0]['amount_due']);
        $this->assertStringContainsString('Existing rows whose amount differs from the event levy (left unchanged): 1', $out);
        $this->assertStringContainsString('Existing rows the rule no longer produces (left in place): 1', $out);
    }

    public function test_it_only_inserts(): void
    {
        $this->event();
        $this->membership();
        DB::enableQueryLog();

        $this->backfill();

        $writes = array_values(array_filter(array_column(DB::getQueryLog(), 'query'), fn ($q) => ! str_starts_with(strtolower(ltrim($q)), 'select')));
        foreach ($writes as $query) {
            $this->assertMatchesRegularExpression('/^insert (ignore )?into `(funeral_levy_liabilities|funeral_import_runs)`/i', $query);
        }
        $this->assertNotEmpty($writes);
    }

    public function test_nothing_else_in_the_funeral_tables_is_touched(): void
    {
        $m = $this->membership();
        $e = $this->event();
        $this->paidDues($m, '2026-10');
        $this->paidLevy($m, $e);
        $tables = ['funeral_memberships', 'funeral_events', 'funeral_dues_payments', 'funeral_levy_payments', 'funeral_changes', 'funeral_dues_rates', 'funeral_receipts'];
        $snap = fn () => array_map(fn ($t) => DB::table($t)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(), $tables);
        $before = $snap();

        $this->backfill();

        $this->assertSame($before, $snap());
    }

    // ── later imports ───────────────────────────────────────────────────────

    public function test_memberships_imported_later_are_picked_up_by_a_later_run_and_the_old_rows_stay(): void
    {
        $this->event();
        $this->event(['date_recorded' => '2026-04-02']);
        $this->membership();
        $this->membership();
        $this->backfill();
        $first = $this->rows();

        $late = [$this->membership(), $this->membership(), $this->membership()];   // "Batch 2" arrives
        [, $out] = $this->backfill();

        $this->assertCount(4 + 6, $this->rows());
        $this->assertSame($first, array_slice($this->rows(), 0, 4), 'the first rows are untouched');
        $this->assertStringContainsString('Already have a row: 4', $out);
        $this->assertStringContainsString('Rows created: 6', $out);
        $this->assertEqualsCanonicalizing(array_map(fn ($m) => $m->id, $late), array_unique(array_slice(array_column($this->rows(), 'funeral_membership_id'), 4)));
    }

    public function test_it_copes_with_no_memberships_and_with_no_events(): void
    {
        [$code, $out] = $this->backfill();
        $this->assertSame(0, $code);
        $this->assertStringContainsString('Rows created: 0', $out);

        $this->membership();
        [$code2] = $this->backfill();
        $this->assertSame(0, $code2);

        $this->assertSame([], $this->rows());
    }

    // ── the run record and the output ───────────────────────────────────────

    public function test_each_real_run_leaves_one_run_record_with_the_counts(): void
    {
        $this->event();
        $this->membership();
        $this->membership();

        $this->backfill();
        $this->backfill();

        $runs = FuneralImportRun::orderBy('id')->get();
        $this->assertCount(2, $runs);
        $first = $runs[0];
        $this->assertSame('backfill', $first->batch);
        $this->assertFalse($first->dry_run);
        $this->assertSame('ok', $first->status);
        $this->assertNotNull($first->started_at);
        $this->assertNotNull($first->finished_at);
        $this->assertSame(2, $first->totals['created']);
        $this->assertSame(0, $runs[1]->totals['created']);
        $this->assertSame(2, $runs[1]->totals['existing']);
    }

    public function test_a_run_that_fails_writes_no_rows_and_leaves_a_failed_record_without_details(): void
    {
        $this->event();
        $this->membership(['full_name' => 'Zz Secretperson']);
        $this->app->bind(\App\Services\Funeral\FuneralLevyRule::class, fn () => new class extends \App\Services\Funeral\FuneralLevyRule
        {
            public function decide(?string $duesStart, \Carbon\CarbonInterface|string|null $withdrawalDate, bool $isActive, \Carbon\CarbonInterface|string|null $eventDate): string
            {
                throw new \RuntimeException('Zz Secretperson broke it');
            }
        });

        try {
            $this->backfill();
            $this->fail('the run should have failed');
        } catch (\RuntimeException) {
        }

        $this->assertSame([], $this->rows());
        $run = FuneralImportRun::sole();
        $this->assertSame('failed', $run->status);
        $this->assertSame(['error' => 'RuntimeException'], $run->totals, 'only the kind of error is kept, never its message');
    }

    public function test_the_output_has_counts_only_never_a_name(): void
    {
        $this->event(['deceased_name' => 'Zz Secretdeceased']);
        $this->membership(['full_name' => 'Zz Secretperson', 'phone' => '0241234567']);

        [, $out] = $this->backfill();
        [, $dry] = $this->backfill(true);

        foreach ([$out, $dry] as $text) {
            $this->assertStringNotContainsString('Secret', $text);
            $this->assertStringNotContainsString('0241234567', $text);
        }
        $this->assertSame(0, FuneralImportRun::whereRaw("totals like '%Secret%'")->count());
    }

    public function test_the_output_counts_the_memberships_that_need_attention_without_naming_them(): void
    {
        $this->event();
        $this->membership(['dues_start' => null]);
        $this->membership(['dues_start' => '2020-01', 'is_active' => false, 'withdrawal_date' => null]);
        $this->membership(['dues_start' => '2026-06']);
        $this->membership(['dues_start' => '2020-01', 'is_active' => false, 'withdrawal_date' => '2026-01-01']);
        $this->membership();

        [, $out] = $this->backfill(true);

        $this->assertStringContainsString('Memberships considered: 5', $out);
        $this->assertStringContainsString('Owed by the rule: 1', $out);
        $this->assertStringContainsString('Not owed: 4 (starts after the event month: 1, withdrawn before the event: 1)', $out);
        $this->assertStringContainsString('Memberships with no valid start month: 1', $out);
        $this->assertStringContainsString('Memberships inactive with no withdrawal date (need review): 1', $out);
    }

    // ── with FuneralStanding, and the live shape ────────────────────────────

    public function test_standing_says_levies_not_calculated_before_the_backfill_and_is_satisfied_after(): void
    {
        $m = $this->membership(['dues_start' => '2026-01']);
        $this->paidDuesRange($m, '2026-01', '2026-12');
        $this->event();
        $standing = fn () => app(FuneralStanding::class)->for($m, Carbon::parse('2027-01-15'));

        $this->assertSame('levies_not_calculated', $standing()['verdict']);

        $this->backfill();

        $this->assertTrue($standing()['levies']['calculated']);
        $this->assertSame('arrears', $standing()['verdict'], 'now owed and unpaid');
    }

    public function test_the_live_shape_gives_3240_rows_after_batch_1_then_4905_more_after_batch_2_and_none_on_a_re_run(): void
    {
        for ($i = 0; $i < 45; $i++) {
            $this->event(['date_recorded' => Carbon::parse('2026-03-29')->addDays($i % 29)->toDateString()]);
        }
        $starts = array_merge(array_fill(0, 121, '2016-01'), array_fill(0, 13, '2019-01'), array_fill(0, 8, '2023-01'), array_fill(0, 7, '2018-01'), array_fill(0, 5, '2026-01'), array_fill(0, 27, '2017-01'));
        for ($i = 0; $i < 72; $i++) {
            $this->membership(['dues_start' => $starts[$i]]);
        }

        [, $dry] = $this->backfill(true);
        $this->assertStringContainsString('Events considered: 45', $dry);
        $this->assertStringContainsString('Memberships considered: 72', $dry);
        $this->assertStringContainsString('Pairs checked: 3,240', $dry);
        $this->assertStringContainsString('Rows to create: 3,240', $dry);
        $this->assertSame(0, DB::table('funeral_levy_liabilities')->count());

        [, $first] = $this->backfill();
        $this->assertStringContainsString('Rows created: 3,240', $first);
        $this->assertSame(3240, DB::table('funeral_levy_liabilities')->count());

        [, $again] = $this->backfill();
        $this->assertStringContainsString('Rows created: 0', $again);
        $this->assertStringContainsString('Already have a row: 3,240', $again);

        for ($i = 72; $i < 181; $i++) {
            $this->membership(['dues_start' => $starts[$i]]);
        }
        [, $second] = $this->backfill();
        $this->assertStringContainsString('Already have a row: 3,240', $second);
        $this->assertStringContainsString('Rows created: 4,905', $second);
        $this->assertSame(8145, DB::table('funeral_levy_liabilities')->count());
        $this->assertSame(8145, DB::table('funeral_levy_liabilities')->distinct()->count(DB::raw("concat(funeral_event_id, '-', funeral_membership_id)")));
    }
}
