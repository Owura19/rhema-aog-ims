<?php

namespace Tests\Feature\Funeral;

use App\Models\FuneralImportRun;
use App\Models\Member;
use App\Services\Funeral\FuneralImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Importer tests use small synthetic CSVs in a temp folder, never the real exports. */
class FuneralImportTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    /** @var array<int, Member> */
    private array $rhema = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'funeral_test_'.uniqid();
        mkdir($this->dir);
        $this->rhema = [1 => Member::create(['first_name' => 'Zzyzx', 'last_name' => 'One']), 2 => Member::create(['first_name' => 'Zzyzx', 'last_name' => 'Two'])];
        $this->writeFixture();
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.DIRECTORY_SEPARATOR.'*') as $f) {
            unlink($f);
        }
        rmdir($this->dir);
        parent::tearDown();
    }

    private function csv(string $file, array $header, array $rows): void
    {
        $h = fopen($this->dir.DIRECTORY_SEPARATOR.$file, 'wb');
        fputcsv($h, $header);
        foreach ($rows as $r) {
            fputcsv($h, $r);
        }
        fclose($h);
    }

    private function writeFixture(array $over = []): void
    {
        $today = now()->toDateString();
        $members = [['m1', 1, 'Zzyzx', 'Fone', '0240000001', 'null', ''], ['m2', 2, 'Zzyzx', 'Ftwo', '', '', ''], ['m3', 3, 'Zzyzx', 'Fthree', '', '', ''], ['m4', 4, 'Zzyzx', 'Ffour', '', '', '']];
        $fm = [];
        foreach ([1, 2, 3, 4] as $i) {
            $fm[] = ['f'.$i, 'm'.$i, '2026-02-14', '10.00', 'MONTHLY', 'true', 'ACTIVE', 'null', 'null', '', '', '', '', '', 1, 2016];
        }
        $d = fn ($id, $m, $date, $amt, $month, $year, $receipt = 'null') => [$id, 'FUN-'.$id, $m, $date, $amt, 'CASH', 'null', $month, $year, $receipt, 'null', 't', 'COMPLETED', 'null', 'null', 'null', 'null', '', ''];
        $dues = [
            $d('d1', 'm1', '2026-03-01', '5.00', 1, 2016), $d('d2', 'm1', $today, '10.00', 1, 2026, 'BLK-1'),
            $d('d3', 'm2', '2026-03-01', '10.00', 2, 2026), $d('d4', 'm3', '2026-03-01', '10.00', 1, 2026), $d('d5', 'm3', '2026-03-01', '10.00', 2, 2026),
        ];
        $l = fn ($id, $e, $m) => [$id, $e, $m, '10.00', '2026-04-19', 'CASH', 'null', 'null', 'COMPLETED', ''];
        $levies = [$l('l1', 'e1', 'm1'), $l('l2', 'e1', 'm2'), $l('l3', 'e2', 'm2'), $l('l4', 'e1', 'm3')];
        $events = [['e1', 'Zzyzx Dead One', 'null', '2026-03-29', '10.00', 'a note', ''], ['e2', 'Zzyzx Dead Two', 'null', '2026-04-02', '10.00', 'a note', '']];

        $this->csv('db members.csv', ['id', 'member_number', 'first_name', 'last_name', 'personal_phone', 'personal_email', 'household_id'], $over['members'] ?? $members);
        $this->csv('db funeral members.csv', ['id', 'member_id', 'enrolled_date', 'monthly_dues_amount', 'payment_frequency', 'is_active', 'enrollment_status', 'withdrawal_date', 'withdrawal_reason', 'notes', 'created_at', 'updated_at', 'created_by', 'updated_by', 'dues_start_month', 'dues_start_year'], $over['fm'] ?? $fm);
        $this->csv('db funeral dues payment.csv', ['id', 'payment_number', 'member_id', 'payment_date', 'amount', 'payment_method', 'payment_reference', 'period_month', 'period_year', 'receipt_number', 'notes', 'transaction_id', 'status', 'void_reason', 'voided_at', 'voided_by', 'created_by', 'created_at', 'updated_at'], $over['dues'] ?? $dues);
        $this->csv('db funeral levy payment.csv', ['id', 'funeral_event_id', 'member_id', 'amount_paid', 'payment_date', 'payment_method', 'receipt_number', 'notes', 'status', 'created_at'], $over['levies'] ?? $levies);
        $this->csv('db funeral events.csv', ['id', 'deceased_name', 'date_of_death', 'date_recorded', 'levy_amount', 'notes', 'created_at'], $over['events'] ?? $events);

        $bh = ['funeral_member_no', 'rhema_id', 'rhema_member_id', 'funeral_first', 'funeral_last', 'rhema_name', 'confidence', 'reason', 'note'];
        $this->csv('funeral_batch1_matched.csv', $bh, $over['b1'] ?? [
            [1, $this->rhema[1]->id, $this->rhema[1]->member_id, 'x', 'x', 'x', 'high', '', ''],
            [2, $this->rhema[2]->id, $this->rhema[2]->member_id, 'x', 'x', 'x', 'high', '', ''],
        ]);
        $this->csv('funeral_batch2_not_matched.csv', $bh, $over['b2'] ?? [[3, '', '', 'x', 'x', '', '', '', ''], [4, '', '', 'x', 'x', '', '', '', '']]);
    }

    private function batch1Manifest(): array
    {
        return ['events' => 2, 'batches' => ['1' => ['memberships' => 2, 'dues_count' => 3, 'dues_total' => '25.00', 'levy_count' => 3, 'levy_total' => '30.00']]];
    }

    private function import(array $batches, bool $dry = false, ?array $manifest = null, ?callable $linker = null): array
    {
        return (new FuneralImporter($linker))->run($this->dir, $batches, $dry, $manifest);
    }

    private function funeralRows(): int
    {
        return DB::table('funeral_memberships')->count() + DB::table('funeral_dues_payments')->count()
            + DB::table('funeral_levy_payments')->count() + DB::table('funeral_events')->count() + DB::table('funeral_import_map')->count();
    }

    public function test_a_dry_run_reconciles_but_writes_nothing(): void
    {
        $r = $this->import([1], true, $this->batch1Manifest());

        $this->assertTrue($r['ok'], implode('; ', $r['errors']));
        $this->assertSame(0, $this->funeralRows());
        $this->assertSame('25.00', $r['totals']['database']['batches'][1]['dues_total']);
        $run = FuneralImportRun::first();
        $this->assertTrue($run->dry_run);
        $this->assertSame('ok', $run->status);
    }

    public function test_batch_1_imports_its_members_payments_and_all_events(): void
    {
        $r = $this->import([1], false, $this->batch1Manifest());

        $this->assertTrue($r['ok'], implode('; ', $r['errors']));
        $this->assertSame(2, DB::table('funeral_memberships')->count());
        $this->assertSame(3, DB::table('funeral_dues_payments')->count());
        $this->assertSame('25.00', number_format((float) DB::table('funeral_dues_payments')->sum('amount'), 2, '.', ''));
        $this->assertSame(3, DB::table('funeral_levy_payments')->count());
        $this->assertSame(2, DB::table('funeral_events')->count());
        $this->assertSame([1], DB::table('funeral_memberships')->pluck('import_batch')->unique()->values()->map(fn ($v) => (int) $v)->all());
        $this->assertSame(0, DB::table('funeral_memberships')->whereIn('funeral_member_no', [3, 4])->count());
    }

    public function test_the_text_null_and_empty_become_real_nulls_and_periods_are_formatted(): void
    {
        $this->import([1]);

        $payment = DB::table('funeral_dues_payments')->where('payment_number', 'FUN-d1')->first();
        $this->assertNull($payment->receipt_number);
        $this->assertNull($payment->notes);
        $this->assertNull($payment->void_reason);
        $this->assertSame('2016-01', $payment->period);
        $this->assertSame('2016-01', DB::table('funeral_memberships')->where('funeral_member_no', 1)->value('dues_start'));
        $this->assertNull(DB::table('funeral_memberships')->where('funeral_member_no', 1)->value('withdrawal_date'));
        $this->assertNull(DB::table('funeral_events')->value('date_of_death'));
    }

    public function test_running_it_again_adds_nothing(): void
    {
        $this->import([1]);
        $before = $this->funeralRows();

        $r = $this->import([1], false, $this->batch1Manifest());

        $this->assertTrue($r['ok'], implode('; ', $r['errors']));
        $this->assertSame($before, $this->funeralRows());
        $this->assertSame(0, array_sum($r['totals']['added']));
        $this->assertSame(0, $r['totals']['changed_in_source']);
    }

    public function test_a_source_row_that_changed_is_reported_and_not_overwritten(): void
    {
        $this->import([1]);
        $this->writeFixture(['dues' => [['d1', 'FUN-d1', 'm1', '2026-03-01', '7.00', 'CASH', 'null', 1, 2016, 'null', 'null', 't', 'COMPLETED', 'null', 'null', 'null', 'null', '', '']]]);

        $r = $this->import([1]);

        $this->assertSame(1, $r['totals']['changed_in_source']);
        $this->assertSame('5.00', DB::table('funeral_dues_payments')->where('payment_number', 'FUN-d1')->value('amount'));
    }

    public function test_batch_2_comes_later_as_unlinked_holding_rows_without_duplicating_events(): void
    {
        $this->import([1]);

        $r = $this->import([2]);

        $this->assertTrue($r['ok'], implode('; ', $r['errors']));
        $this->assertSame(4, DB::table('funeral_memberships')->count());
        $this->assertSame(2, DB::table('funeral_events')->count());
        $this->assertSame(2, DB::table('funeral_memberships')->where('import_batch', 2)->whereNull('member_id')->count());
        $this->assertSame(5, DB::table('funeral_dues_payments')->count());
        $this->assertSame(4, DB::table('funeral_levy_payments')->count());
    }

    public function test_a_manifest_mismatch_rolls_everything_back(): void
    {
        $manifest = $this->batch1Manifest();
        $manifest['batches']['1']['dues_total'] = '26.00';

        $r = $this->import([1], false, $manifest);

        $this->assertFalse($r['ok']);
        $this->assertSame(0, $this->funeralRows());
        $this->assertSame('failed', FuneralImportRun::first()->status);
    }

    public function test_an_orphan_dues_payment_stops_the_import(): void
    {
        $this->writeFixture(['dues' => [['d1', 'FUN-d1', 'nobody', '2026-03-01', '5.00', 'CASH', 'null', 1, 2016, 'null', 'null', 't', 'COMPLETED', 'null', 'null', 'null', 'null', '', '']]]);

        $r = $this->import([1]);

        $this->assertFalse($r['ok']);
        $this->assertSame(0, $this->funeralRows());
    }

    public function test_a_wrong_rhema_member_id_text_stops_the_import_whatever_its_prefix(): void
    {
        $this->writeFixture(['b1' => [
            [1, $this->rhema[1]->id, 'RIMS-9999', 'x', 'x', 'x', '', '', ''],
            [2, $this->rhema[2]->id, $this->rhema[2]->member_id, 'x', 'x', 'x', '', '', ''],
        ]]);

        $r = $this->import([1]);

        $this->assertFalse($r['ok']);
        $this->assertSame(0, $this->funeralRows());
    }

    public function test_a_member_id_with_any_prefix_is_accepted_when_it_matches(): void
    {
        $this->rhema[1]->forceFill(['member_id' => 'RIMS-0356'])->save();
        $this->writeFixture(['b1' => [
            [1, $this->rhema[1]->id, 'RIMS-0356', 'x', 'x', 'x', '', '', ''],
            [2, $this->rhema[2]->id, $this->rhema[2]->member_id, 'x', 'x', 'x', '', '', ''],
        ]]);

        $this->assertTrue($this->import([1])['ok']);
    }

    public function test_a_deleted_rhema_member_or_a_shared_target_stops_the_import(): void
    {
        $this->rhema[2]->delete();
        $this->assertFalse($this->import([1])['ok']);

        $this->rhema[2]->restore();
        $this->writeFixture(['b1' => [
            [1, $this->rhema[1]->id, $this->rhema[1]->member_id, 'x', 'x', 'x', '', '', ''],
            [2, $this->rhema[1]->id, $this->rhema[1]->member_id, 'x', 'x', 'x', '', '', ''],
        ]]);
        $this->assertFalse($this->import([1])['ok']);
        $this->assertSame(0, $this->funeralRows());
    }

    public function test_batch_files_that_do_not_cover_every_funeral_member_stop_the_import(): void
    {
        $this->writeFixture(['b2' => [[3, '', '', 'x', 'x', '', '', '', '']]]);

        $this->assertFalse($this->import([1])['ok']);
    }

    public function test_the_linker_is_called_for_batch_1_only_and_reconciles(): void
    {
        $calls = [];
        $linker = function ($membership, int $memberId) use (&$calls) {
            $calls[] = [(int) $membership->funeral_member_no, $memberId];
            DB::table('funeral_memberships')->where('id', $membership->id)->update(['member_id' => $memberId]);
        };

        $r = $this->import([1, 2], false, null, $linker);

        $this->assertTrue($r['ok'], implode('; ', $r['errors']));
        $this->assertEqualsCanonicalizing([[1, $this->rhema[1]->id], [2, $this->rhema[2]->id]], $calls);
        $this->assertSame(2, DB::table('funeral_memberships')->whereNotNull('member_id')->count());
    }

    public function test_a_linker_that_does_nothing_fails_reconciliation(): void
    {
        $r = $this->import([1], false, null, fn () => null);

        $this->assertFalse($r['ok']);
        $this->assertSame(0, $this->funeralRows());
    }

    public function test_nothing_outside_the_funeral_tables_changes_and_no_sms_is_queued(): void
    {
        $snapshot = fn () => collect(Schema::getTables())
            ->filter(fn ($t) => ($t['schema'] ?? null) === null || $t['schema'] === DB::getDatabaseName())
            ->pluck('name')
            ->reject(fn ($n) => str_starts_with($n, 'funeral_'))
            ->mapWithKeys(fn ($n) => [$n => DB::table($n)->count()])
            ->all();
        $before = $snapshot();

        $this->import([1, 2]);   // includes a dues payment dated today

        $this->assertSame($before, $snapshot());
        $this->assertSame(0, DB::table('jobs')->count());
    }

    public function test_the_command_links_batch_1_through_the_linker_with_audit_rows(): void
    {
        $this->artisan('funeral:import', ['directory' => $this->dir, '--batch' => '1'])->assertSuccessful();

        $this->assertSame(2, DB::table('funeral_memberships')->whereNotNull('member_id')->count());
        $this->assertSame(2, DB::table('member_changes')->where('field', 'funeral_membership')->count());
        $this->assertSame(2, DB::table('funeral_changes')->where('source', 'import')->where('field', 'member_link')->count());
        $this->assertSame(0, DB::table('funeral_memberships')->whereIn('funeral_member_no', [3, 4])->count());
    }

    public function test_the_command_prints_counts_and_no_names_and_needs_a_batch(): void
    {
        $this->artisan('funeral:import', ['directory' => $this->dir])->assertFailed();

        $this->artisan('funeral:import', ['directory' => $this->dir, '--batch' => '1', '--dry-run' => true])
            ->expectsOutputToContain('Dry run: everything reconciles')
            ->doesntExpectOutputToContain('Zzyzx')
            ->assertSuccessful();
        $this->assertSame(0, $this->funeralRows());
    }
}
