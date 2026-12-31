<?php

namespace App\Services\Funeral;

use App\Models\FuneralChange;
use App\Models\FuneralImportRun;
use App\Models\FuneralMembership;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * Writes funeral_levy_liabilities for IMPORTED funeral events: one row for every membership that
 * FuneralLevyRule says owes the event, for the event's levy amount, with source = 'backfill'.
 *
 * Inserts only. It never updates or deletes a row, so a re-run adds just what is new (a membership imported
 * later, an event imported later); a changed event amount or a rule that no longer yields an old row is
 * counted and reported, not applied. The unique (event, membership) index makes a race harmless.
 *
 * Events used: origin 'imported', status 'ACTIVE', with a date_recorded and a levy above zero.
 * Events raised in the app (origin 'recorded') write their own rows when they are raised.
 * The result is counts only: no name, number or phone ever leaves this class.
 */
class FuneralLiabilityBackfill
{
    private const CHUNK = 500;

    public function __construct(private readonly FuneralLevyRule $rule) {}

    /**
     * @return array<string, int> the counts (see the keys below); a live run also leaves one funeral_import_runs row
     */
    public function run(bool $dry): array
    {
        $startedAt = now();

        try {
            $totals = DB::transaction(fn () => $this->work($dry));
        } catch (Throwable $e) {
            if (! $dry) {
                $this->record('failed', ['error' => class_basename($e)], $startedAt);
            }

            throw $e;
        }

        if (! $dry) {
            $this->record('ok', $totals, $startedAt);
        }

        return $totals;
    }

    /**
     * What ONE membership should owe under the rule, against what is already written. Reads only.
     *
     * @return array{owed: int, existing: int, to_add: int, cents: int, amount: string, kept: int, kept_cents: int, kept_amount: string, missing: list<array{event_id: int, cents: int}>}
     *
     * "kept" counts rows already on record for an imported event that the rule no longer says this membership owes
     * (a later start month, an earlier withdrawal). They are left alone and still count as owed.
     */
    public function previewFor(int $membershipId): array
    {
        $m = DB::table('funeral_memberships')->where('id', $membershipId)->first(['id', 'dues_start', 'withdrawal_date', 'is_active'])
            ?? throw new InvalidArgumentException('That funeral membership does not exist.');

        return $this->previewRow($m);
    }

    /**
     * Insert the rows previewFor() says are missing, nothing else: no row is updated or deleted, and a repeat adds nothing.
     * One funeral_changes row says how many levies were added; counts only, no name.
     *
     * @return array{added: int, cents: int, amount: string}
     */
    public function applyFor(int $membershipId, User $by): array
    {
        return DB::transaction(function () use ($membershipId, $by) {
            $m = FuneralMembership::lockForUpdate()->find($membershipId)
                ?? throw new InvalidArgumentException('That funeral membership does not exist.');
            $preview = $this->previewRow((object) ['id' => $m->id, 'dues_start' => $m->dues_start, 'withdrawal_date' => $m->withdrawal_date?->toDateString(), 'is_active' => $m->is_active]);

            $now = now();
            $rows = array_map(fn (array $x) => [
                'funeral_event_id' => $x['event_id'], 'funeral_membership_id' => $m->id, 'amount_due' => self::money($x['cents']),
                'source' => 'backfill', 'created_by' => $by->id, 'created_at' => $now, 'updated_at' => $now,
            ], $preview['missing']);
            $added = $rows === [] ? 0 : DB::table('funeral_levy_liabilities')->insertOrIgnore($rows);
            $cents = $added === count($rows) ? $preview['cents'] : 0;

            if ($added > 0) {
                FuneralChange::create([
                    'funeral_membership_id' => $m->id, 'member_id' => $m->member_id, 'user_id' => $by->id, 'user_name' => $by->name,
                    'source' => 'start', 'field' => 'levy_liabilities', 'old_value' => null,
                    'new_value' => 'Added '.$added.' '.($added === 1 ? 'levy' : 'levies').' totalling GH₵ '.number_format($cents / 100, 2),
                    'reason' => 'Levies from earlier funerals that the dues start month, reinstatement or withdrawal date now covers. Existing levy rows were not changed.',
                ]);
            }

            return ['added' => $added, 'cents' => $cents, 'amount' => self::money($cents)];
        });
    }

    private function previewRow(object $m): array
    {
        $existing = [];
        foreach (DB::table('funeral_levy_liabilities')->where('funeral_membership_id', $m->id)->get(['funeral_event_id', 'amount_due']) as $r) {
            $existing[(int) $r->funeral_event_id] = (int) round(((float) $r->amount_due) * 100);
        }

        $c = ['owed' => 0, 'existing' => 0, 'to_add' => 0, 'cents' => 0, 'kept' => 0, 'kept_cents' => 0, 'missing' => []];
        foreach (DB::table('funeral_events')->where('origin', 'imported')->where('status', 'ACTIVE')->whereNotNull('date_recorded')->orderBy('id')->get(['id', 'date_recorded', 'levy_amount']) as $e) {
            $cents = (int) round(((float) $e->levy_amount) * 100);
            if ($cents <= 0) {
                continue;
            }
            $has = isset($existing[(int) $e->id]);
            if (! $this->rule->owes($m->dues_start, $m->withdrawal_date, (bool) $m->is_active, $e->date_recorded)) {
                if ($has) {
                    $c['kept']++;
                    $c['kept_cents'] += $existing[(int) $e->id];
                }

                continue;
            }
            $c['owed']++;
            if ($has) {
                $c['existing']++;
            } else {
                $c['to_add']++;
                $c['cents'] += $cents;
                $c['missing'][] = ['event_id' => (int) $e->id, 'cents' => $cents];
            }
        }
        $c['amount'] = self::money($c['cents']);
        $c['kept_amount'] = self::money($c['kept_cents']);

        return $c;
    }

    private static function money(int $pesewas): string
    {
        return intdiv($pesewas, 100).'.'.str_pad((string) ($pesewas % 100), 2, '0', STR_PAD_LEFT);
    }

    private function work(bool $dry): array
    {
        $events = [];
        $noDate = $noLevy = 0;
        foreach (DB::table('funeral_events')->where('origin', 'imported')->where('status', 'ACTIVE')->orderBy('id')->get(['id', 'date_recorded', 'levy_amount']) as $e) {
            if ($e->date_recorded === null) {
                $noDate++;
            } elseif (($cents = (int) round(((float) $e->levy_amount) * 100)) <= 0) {
                $noLevy++;
            } else {
                $events[] = ['id' => (int) $e->id, 'date' => (string) $e->date_recorded, 'cents' => $cents];
            }
        }

        $memberships = DB::table('funeral_memberships')->orderBy('id')->get(['id', 'dues_start', 'withdrawal_date', 'is_active']);

        // What is already written for these events: "event:membership" => pesewas.
        $existing = [];
        if ($events !== []) {
            foreach (DB::table('funeral_levy_liabilities')->whereIn('funeral_event_id', array_column($events, 'id'))->get(['funeral_event_id', 'funeral_membership_id', 'amount_due']) as $r) {
                $existing[$r->funeral_event_id.':'.$r->funeral_membership_id] = (int) round(((float) $r->amount_due) * 100);
            }
        }

        $c = ['events' => count($events), 'events_no_date' => $noDate, 'events_no_levy' => $noLevy, 'memberships' => $memberships->count(),
            'pairs' => count($events) * $memberships->count(), 'owed' => 0, 'existing' => 0, 'to_create' => 0, 'created' => 0, 'not_owed' => 0,
            'starts_after' => 0, 'withdrawn_before' => 0, 'no_start_memberships' => 0, 'review_memberships' => 0,
            'amount_differs' => 0, 'not_in_rule' => 0, 'rows_now' => count($existing)];

        foreach ($memberships as $m) {
            $c['no_start_memberships'] += FuneralLevyRule::validMonth($m->dues_start) ? 0 : 1;
            $c['review_memberships'] += (! $m->is_active && $m->withdrawal_date === null) ? 1 : 0;
        }

        $now = now();
        $insert = [];
        foreach ($events as $event) {
            foreach ($memberships as $m) {
                $decision = $this->rule->decide($m->dues_start, $m->withdrawal_date, (bool) $m->is_active, $event['date']);
                $key = $event['id'].':'.$m->id;
                $has = isset($existing[$key]);

                if ($has && $existing[$key] !== $event['cents']) {
                    $c['amount_differs']++;
                }
                if ($decision !== FuneralLevyRule::OWES) {
                    $c['not_owed']++;
                    $c['starts_after'] += $decision === FuneralLevyRule::STARTS_AFTER ? 1 : 0;
                    $c['withdrawn_before'] += $decision === FuneralLevyRule::WITHDRAWN_BEFORE ? 1 : 0;
                    $c['not_in_rule'] += $has ? 1 : 0;

                    continue;
                }
                $c['owed']++;
                if ($has) {
                    $c['existing']++;

                    continue;
                }
                $c['to_create']++;
                $insert[] = [
                    'funeral_event_id' => $event['id'], 'funeral_membership_id' => (int) $m->id,
                    'amount_due' => intdiv($event['cents'], 100).'.'.str_pad((string) ($event['cents'] % 100), 2, '0', STR_PAD_LEFT),
                    'source' => 'backfill', 'created_by' => null, 'created_at' => $now, 'updated_at' => $now,
                ];
            }
        }

        if (! $dry) {
            foreach (array_chunk($insert, self::CHUNK) as $chunk) {
                $c['created'] += DB::table('funeral_levy_liabilities')->insertOrIgnore($chunk);
            }
            $c['rows_now'] += $c['created'];
        }

        return $c;
    }

    private function record(string $status, array $totals, $startedAt): void
    {
        FuneralImportRun::create([
            'batch' => 'backfill', 'dry_run' => false, 'status' => $status, 'totals' => $totals,
            'user_id' => null, 'started_at' => $startedAt, 'finished_at' => now(),
        ]);
    }
}
