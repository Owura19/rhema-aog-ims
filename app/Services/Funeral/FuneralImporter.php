<?php

namespace App\Services\Funeral;

use App\Models\FuneralImportRun;
use App\Models\Member;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Brings the funeral board's exported history into the standalone funeral_* tables.
 *
 * - Reads the CSV exports and the two batch files from a directory; copies nothing, prints no names.
 * - Plain query-builder inserts only: no Eloquent observers, no ledger, no pledge/transaction rows, no SMS.
 * - One DB transaction. Every source id goes into funeral_import_map, so a re-run adds nothing; a source
 *   row that changed since it was imported is counted and reported, never overwritten.
 * - Reconciles source totals, database totals and the manifest; any mismatch (or a failed pre-check) rolls back.
 * - Money is summed in whole pesewas.
 *
 * Batch 1 = matched to a Rhema member (linked through $linker when given). Batch 2 = holding area (unlinked).
 */
class FuneralImporter
{
    private const FILES = [
        'members' => 'db members.csv',
        'funeral_members' => 'db funeral members.csv',
        'dues' => 'db funeral dues payment.csv',
        'levies' => 'db funeral levy payment.csv',
        'events' => 'db funeral events.csv',
    ];

    private const BATCH_FILES = [1 => 'funeral_batch1_matched.csv', 2 => 'funeral_batch2_not_matched.csv'];

    /** @var null|callable(object $membership, int $memberId): void */
    private $linker;

    /** @param null|callable $linker called inside the transaction for each batch-1 membership still unlinked */
    public function __construct(?callable $linker = null)
    {
        $this->linker = $linker;
    }

    /**
     * @param  list<int>  $batches  1 and/or 2
     * @param  ?array  $manifest  decoded manifest: {"events": n, "batches": {"1": {memberships, dues_count, dues_total, levy_count, levy_total}}}
     * @return array{ok: bool, errors: list<string>, notes: list<string>, totals: array}
     */
    public function run(string $directory, array $batches, bool $dryRun, ?array $manifest = null, ?string $batchDirectory = null): array
    {
        $started = now();
        $errors = [];
        $notes = [];
        $totals = [];

        try {
            $data = $this->load($directory, $batchDirectory ?? $directory);
            $errors = $this->preChecks($data, $batches);
            if ($errors === []) {
                $totals['source'] = $this->sourceTotals($data, $batches);

                DB::beginTransaction();
                try {
                    $this->write($data, $batches, $totals, $notes);
                    $totals['database'] = $this->databaseTotals($data, $batches);
                    $errors = $this->reconcile($totals, $batches, $manifest, $data);
                } catch (\Throwable $e) {
                    DB::rollBack();
                    throw $e;
                }

                if ($errors !== [] || $dryRun) {
                    DB::rollBack();
                } else {
                    DB::commit();
                }
            }
        } catch (RuntimeException $e) {
            $errors[] = $e->getMessage();
        }

        $ok = $errors === [];
        FuneralImportRun::create([
            'batch' => implode(',', $batches),
            'dry_run' => $dryRun,
            'status' => $ok ? 'ok' : 'failed',
            'totals' => $totals + ['errors' => $errors],
            'started_at' => $started,
            'finished_at' => now(),
        ]);

        return ['ok' => $ok, 'errors' => $errors, 'notes' => $notes, 'totals' => $totals];
    }

    // ── reading ────────────────────────────────────────────────────────────

    /** @return array<string, list<array<string, ?string>>> */
    private function load(string $directory, string $batchDirectory): array
    {
        $data = [];
        foreach (self::FILES as $key => $file) {
            $data[$key] = $this->readCsv(rtrim($directory, '\\/').DIRECTORY_SEPARATOR.$file);
        }
        foreach (self::BATCH_FILES as $n => $file) {
            $data['batch'.$n] = $this->readCsv(rtrim($batchDirectory, '\\/').DIRECTORY_SEPARATOR.$file);
        }

        return $data;
    }

    /** @return list<array<string, ?string>> */
    private function readCsv(string $path): array
    {
        if (! is_file($path)) {
            throw new RuntimeException('Missing file: '.basename($path));
        }
        $handle = fopen($path, 'rb');
        $header = fgetcsv($handle);
        if ($header === false || $header === [null]) {
            fclose($handle);
            throw new RuntimeException('Empty file: '.basename($path));
        }
        $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $header[0]);
        $header = array_map('trim', $header);

        $rows = [];
        while (($line = fgetcsv($handle)) !== false) {
            if ($line === [null]) {
                continue;
            }
            $row = [];
            foreach ($header as $i => $name) {
                $v = isset($line[$i]) ? trim($line[$i]) : '';
                $row[$name] = ($v === '' || strtolower($v) === 'null') ? null : $v;
            }
            $rows[] = $row;
        }
        fclose($handle);

        return $rows;
    }

    // ── checks ─────────────────────────────────────────────────────────────

    /** @return list<string> */
    private function preChecks(array $data, array $batches): array
    {
        $e = [];
        $people = [];   // members.csv id => member_number
        foreach ($data['members'] as $i => $r) {
            if (! isset($r['id'], $r['member_number'])) {
                $e[] = 'members.csv row '.($i + 2).': missing id or member_number';

                continue;
            }
            if (in_array($r['member_number'], $people, true)) {
                $e[] = 'members.csv: duplicate member_number '.$r['member_number'];
            }
            $people[$r['id']] = $r['member_number'];
        }

        $fm = [];
        foreach ($data['funeral_members'] as $r) {
            if (! isset($people[$r['member_id'] ?? ''])) {
                $e[] = 'funeral members: a row has no matching member (id '.($r['id'] ?? '?').')';
            }
            $fm[$r['member_id'] ?? ''] = true;
        }
        foreach ($data['dues'] as $r) {
            if (! isset($fm[$r['member_id'] ?? ''])) {
                $e[] = 'dues payment '.($r['id'] ?? '?').': no funeral member';
            }
            if (! preg_match('/^\d{1,2}$/', (string) ($r['period_month'] ?? '')) || ! preg_match('/^\d{4}$/', (string) ($r['period_year'] ?? ''))) {
                $e[] = 'dues payment '.($r['id'] ?? '?').': bad period';
            }
        }
        $eventIds = array_flip(array_column($data['events'], 'id'));
        foreach ($data['levies'] as $r) {
            if (! isset($fm[$r['member_id'] ?? ''])) {
                $e[] = 'levy payment '.($r['id'] ?? '?').': no funeral member';
            }
            if (! isset($eventIds[$r['funeral_event_id'] ?? ''])) {
                $e[] = 'levy payment '.($r['id'] ?? '?').': no event';
            }
        }

        // Batch files must partition the funeral members exactly.
        $numbers = [];
        foreach ($data['funeral_members'] as $r) {
            $numbers[(string) ($people[$r['member_id'] ?? ''] ?? '')] = true;
        }
        $seen = [];
        foreach ([1, 2] as $n) {
            foreach ($data['batch'.$n] as $r) {
                $no = (string) ($r['funeral_member_no'] ?? '');
                if (! isset($numbers[$no])) {
                    $e[] = "batch $n: funeral_member_no $no is not a funeral member";
                }
                if (isset($seen[$no])) {
                    $e[] = "funeral_member_no $no appears twice across the batch files";
                }
                $seen[$no] = $n;
            }
        }
        foreach (array_keys($numbers) as $no) {
            if (! isset($seen[$no])) {
                $e[] = "funeral_member_no $no is in neither batch file";
            }
        }

        // Batch 1 targets must be live Rhema members, matching by member_id text, one-to-one.
        if (in_array(1, $batches, true)) {
            $targets = [];
            foreach ($data['batch1'] as $r) {
                $no = (string) ($r['funeral_member_no'] ?? '');
                $rid = (int) ($r['rhema_id'] ?? 0);
                if ($rid < 1) {
                    $e[] = "batch 1: funeral_member_no $no has no rhema_id";

                    continue;
                }
                if (isset($targets[$rid])) {
                    $e[] = "batch 1: rhema_id $rid is used by more than one funeral member";
                }
                $targets[$rid] = $r['rhema_member_id'] ?? null;
            }
            $found = Member::whereIn('id', array_keys($targets))->pluck('member_id', 'id');
            foreach ($targets as $rid => $text) {
                if (! isset($found[$rid])) {
                    $e[] = "batch 1: rhema_id $rid does not exist or was deleted";
                } elseif ($text === null || (string) $found[$rid] !== $text) {
                    $e[] = "batch 1: rhema_id $rid: rhema_member_id does not match the member's member_id";
                }
            }
        }

        return array_slice($e, 0, 50);
    }

    // ── totals ─────────────────────────────────────────────────────────────

    /** @return array<int, array<string, int>> funeral_member_no sets per batch */
    private function numbersByBatch(array $data, array $batches): array
    {
        $out = [];
        foreach ($batches as $n) {
            $out[$n] = array_map(fn ($r) => (string) $r['funeral_member_no'], $data['batch'.$n]);
        }

        return $out;
    }

    /** members.csv id => funeral_member_no, for the selected batch */
    private function selectedPeople(array $data, int $batch): array
    {
        $wanted = array_flip($this->numbersByBatch($data, [$batch])[$batch]);
        $byNumber = [];
        foreach ($data['members'] as $r) {
            $byNumber[$r['member_number']] = $r['id'];
        }
        $out = [];
        foreach ($wanted as $no => $_) {
            $out[$byNumber[(string) $no]] = (string) $no;
        }

        return $out;
    }

    private function sourceTotals(array $data, array $batches): array
    {
        $totals = ['events' => count($data['events'])];
        foreach ($batches as $n) {
            $people = $this->selectedPeople($data, $n);
            $dues = array_filter($data['dues'], fn ($r) => isset($people[$r['member_id']]));
            $levies = array_filter($data['levies'], fn ($r) => isset($people[$r['member_id']]));
            $totals['batches'][$n] = [
                'memberships' => count($people),
                'dues_count' => count($dues),
                'dues_total' => $this->sum(array_column($dues, 'amount')),
                'levy_count' => count($levies),
                'levy_total' => $this->sum(array_column($levies, 'amount_paid')),
            ];
        }

        return $totals;
    }

    private function databaseTotals(array $data, array $batches): array
    {
        $totals = ['events' => DB::table('funeral_events')->count()];
        foreach ($batches as $n) {
            $nos = array_values($this->selectedPeople($data, $n));
            $ids = DB::table('funeral_memberships')->whereIn('funeral_member_no', $nos)->pluck('id')->all();
            $dues = DB::table('funeral_dues_payments')->whereIn('funeral_membership_id', $ids);
            $levy = DB::table('funeral_levy_payments')->whereIn('funeral_membership_id', $ids);
            $totals['batches'][$n] = [
                'memberships' => count($ids),
                'dues_count' => (clone $dues)->count(),
                'dues_total' => $this->sum((clone $dues)->pluck('amount')->all()),
                'levy_count' => (clone $levy)->count(),
                'levy_total' => $this->sum((clone $levy)->pluck('amount')->all()),
                'linked' => DB::table('funeral_memberships')->whereIn('id', $ids)->whereNotNull('member_id')->count(),
            ];
        }

        return $totals;
    }

    /** @return list<string> */
    private function reconcile(array $totals, array $batches, ?array $manifest, array $data): array
    {
        $e = [];
        if ($totals['source']['events'] !== $totals['database']['events']) {
            $e[] = 'events: source '.$totals['source']['events'].' vs database '.$totals['database']['events'];
        }
        foreach ($batches as $n) {
            $s = $totals['source']['batches'][$n];
            $d = $totals['database']['batches'][$n];
            foreach ($s as $k => $v) {
                if ($v !== $d[$k]) {
                    $e[] = "batch $n $k: source $v vs database {$d[$k]}";
                }
            }
            if ($n === 1 && $this->linker !== null && $d['linked'] !== $s['memberships']) {
                $e[] = "batch 1 linked: expected {$s['memberships']} vs database {$d['linked']}";
            }
            if ($n === 2 && $d['linked'] !== 0) {
                $e[] = 'batch 2: some memberships are linked, but batch 2 stays in the holding area';
            }
            if ($manifest !== null) {
                $m = $manifest['batches'][(string) $n] ?? null;
                if ($m === null) {
                    $e[] = "manifest has no figures for batch $n";
                } else {
                    foreach ($m as $k => $v) {
                        if ((string) $v !== (string) $s[$k]) {
                            $e[] = "batch $n $k: manifest $v vs source {$s[$k]}";
                        }
                    }
                }
            }
        }
        if ($manifest !== null && isset($manifest['events']) && (int) $manifest['events'] !== $totals['source']['events']) {
            $e[] = 'events: manifest '.$manifest['events'].' vs source '.$totals['source']['events'];
        }

        return $e;
    }

    // ── writing ────────────────────────────────────────────────────────────

    private function write(array $data, array $batches, array &$totals, array &$notes): void
    {
        $now = now();
        $map = [];
        foreach (DB::table('funeral_import_map')->get(['source_table', 'source_id', 'local_id', 'source_hash']) as $m) {
            $map[$m->source_table][$m->source_id] = $m;
        }
        $changed = 0;
        $skipped = 0;
        $added = ['memberships' => 0, 'events' => 0, 'dues' => 0, 'levies' => 0];

        $remember = function (string $table, string $sourceId, string $local, int $id, string $hash) use (&$map, $now) {
            DB::table('funeral_import_map')->insert([
                'source_table' => $table, 'source_id' => $sourceId, 'local_table' => $local, 'local_id' => $id,
                'source_hash' => $hash, 'created_at' => $now, 'updated_at' => $now,
            ]);
            $map[$table][$sourceId] = (object) ['local_id' => $id, 'source_hash' => $hash];
        };
        $seen = function (string $table, array $row, string $sourceId) use (&$map, &$changed, &$skipped) {
            if (! isset($map[$table][$sourceId])) {
                return false;
            }
            sha1(json_encode($row)) === $map[$table][$sourceId]->source_hash ? $skipped++ : $changed++;

            return true;
        };

        // events (all of them, whichever batch)
        foreach ($data['events'] as $r) {
            if ($seen('events', $r, $r['id'])) {
                continue;
            }
            $id = DB::table('funeral_events')->insertGetId([
                'deceased_name' => $r['deceased_name'] ?? '', 'date_of_death' => $r['date_of_death'],
                'date_recorded' => $r['date_recorded'], 'levy_amount' => $r['levy_amount'] ?? '0',
                'notes' => $r['notes'], 'created_at' => $now, 'updated_at' => $now,
            ]);
            $remember('events', $r['id'], 'funeral_events', $id, sha1(json_encode($r)));
            $added['events']++;
        }

        $people = array_column($data['members'], null, 'id');
        $funeralByPerson = array_column($data['funeral_members'], null, 'member_id');
        $batchRows = [];
        foreach ([1, 2] as $n) {
            foreach ($data['batch'.$n] as $r) {
                $batchRows[(string) $r['funeral_member_no']] = $r;
            }
        }

        foreach ($batches as $n) {
            $selected = $this->selectedPeople($data, $n);   // members.csv id => funeral_member_no
            $localByPerson = [];

            foreach ($selected as $personId => $no) {
                $fm = $funeralByPerson[$personId];
                $p = $people[$personId];
                $hashRow = $fm + ['_phone' => $p['personal_phone'], '_first' => $p['first_name'], '_last' => $p['last_name']];
                if ($seen('funeral_members', $hashRow, $fm['id'])) {
                    $localByPerson[$personId] = $map['funeral_members'][$fm['id']]->local_id;
                } else {
                    $id = DB::table('funeral_memberships')->insertGetId([
                        'funeral_member_no' => (int) $no,
                        'full_name' => trim(($p['first_name'] ?? '').' '.($p['last_name'] ?? '')),
                        'phone' => $p['personal_phone'],
                        'enrolled_date' => $fm['enrolled_date'],
                        'monthly_dues_amount' => $fm['monthly_dues_amount'] ?? '0',
                        'enrollment_status' => $fm['enrollment_status'],
                        'is_active' => strtolower((string) $fm['is_active']) === 'true' ? 1 : 0,
                        'dues_start' => ($fm['dues_start_year'] && $fm['dues_start_month'])
                            ? sprintf('%04d-%02d', $fm['dues_start_year'], $fm['dues_start_month']) : null,
                        'withdrawal_date' => $fm['withdrawal_date'], 'withdrawal_reason' => $fm['withdrawal_reason'],
                        'notes' => $fm['notes'], 'import_batch' => $n, 'created_at' => $now, 'updated_at' => $now,
                    ]);
                    $remember('funeral_members', $fm['id'], 'funeral_memberships', $id, sha1(json_encode($hashRow)));
                    DB::table('funeral_changes')->insert([
                        'funeral_membership_id' => $id, 'member_id' => null, 'user_id' => null, 'user_name' => null,
                        'source' => 'import', 'field' => 'membership', 'old_value' => null,
                        'new_value' => 'Imported from the funeral board records, batch '.$n, 'created_at' => $now,
                    ]);
                    $localByPerson[$personId] = $id;
                    $added['memberships']++;
                }

                if ($n === 1 && $this->linker !== null) {
                    $local = DB::table('funeral_memberships')->where('id', $localByPerson[$personId])->first();
                    if ($local->member_id === null) {
                        ($this->linker)($local, (int) $batchRows[(string) $no]['rhema_id']);
                    }
                }
            }

            foreach ($data['dues'] as $r) {
                if (! isset($localByPerson[$r['member_id']]) || $seen('dues', $r, $r['id'])) {
                    continue;
                }
                $id = DB::table('funeral_dues_payments')->insertGetId([
                    'funeral_membership_id' => $localByPerson[$r['member_id']],
                    'period' => sprintf('%04d-%02d', $r['period_year'], $r['period_month']),
                    'amount' => $r['amount'], 'payment_date' => $r['payment_date'],
                    'payment_method' => $r['payment_method'] ?? 'CASH', 'payment_number' => $r['payment_number'],
                    'receipt_number' => $r['receipt_number'], 'status' => $r['status'] ?? 'COMPLETED',
                    'void_reason' => $r['void_reason'],
                    'voided_at' => $r['voided_at'] ? substr($r['voided_at'], 0, 19) : null,
                    'notes' => $r['notes'], 'created_at' => $now, 'updated_at' => $now,
                ]);
                $remember('dues', $r['id'], 'funeral_dues_payments', $id, sha1(json_encode($r)));
                $added['dues']++;
            }

            foreach ($data['levies'] as $r) {
                if (! isset($localByPerson[$r['member_id']]) || $seen('levies', $r, $r['id'])) {
                    continue;
                }
                $id = DB::table('funeral_levy_payments')->insertGetId([
                    'funeral_membership_id' => $localByPerson[$r['member_id']],
                    'funeral_event_id' => $map['events'][$r['funeral_event_id']]->local_id,
                    'amount' => $r['amount_paid'], 'payment_date' => $r['payment_date'],
                    'payment_method' => $r['payment_method'] ?? 'CASH', 'receipt_number' => $r['receipt_number'],
                    'status' => $r['status'] ?? 'COMPLETED', 'created_at' => $now, 'updated_at' => $now,
                ]);
                $remember('levies', $r['id'], 'funeral_levy_payments', $id, sha1(json_encode($r)));
                $added['levies']++;
            }
        }

        $totals['added'] = $added;
        $totals['already_imported'] = $skipped;
        $totals['changed_in_source'] = $changed;
        if ($changed > 0) {
            $notes[] = "$changed source row(s) differ from what was imported earlier; they were left as they are.";
        }
    }

    // ── money ──────────────────────────────────────────────────────────────

    /** Sum of decimal strings in whole pesewas, back to "n.nn". */
    private function sum(array $amounts): string
    {
        $pesewas = 0;
        foreach ($amounts as $a) {
            $pesewas += (int) round(((float) $a) * 100);
        }

        return intdiv($pesewas, 100).'.'.str_pad((string) ($pesewas % 100), 2, '0', STR_PAD_LEFT);
    }
}
