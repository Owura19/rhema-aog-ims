<?php

namespace App\Services\Payroll;

use App\Models\PayrollRun;
use App\Models\PayrollRunEvent;
use App\Models\PayrollRunLine;
use App\Models\PayrollSetting;
use App\Models\PayrollStaff;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Creating, refreshing, finalising and reopening a month's staff payroll. Nothing here touches the finance ledger.
 *
 * - A DRAFT can be created, regenerated from the staff list, and have people excluded or included again.
 * - FINALISE is blocked unless rates and PAYE bands are in force for the month, the month is not before the start
 *   month, somebody is paid, and the draft still matches the staff list (otherwise: regenerate first).
 *   It stores the rates and bands used, so later changes to the settings never alter the run.
 * - A finalised run is locked. REOPEN (Super Admin only, enforced by the route) needs a note.
 * - Every step is written to payroll_run_events, with who and when.
 */
class PayrollRunService
{
    /** The staff details copied onto a line. */
    private const COPIED = ['full_name', 'job_title', 'category', 'bank_name', 'bank_account_no', 'ssnit_no', 'tin'];

    public function __construct(private readonly PayrollCalculator $calculator, private readonly PayrollRatesResolver $rates)
    {
    }

    public function create(string $period, User $user): PayrollRun
    {
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period)) {
            throw new PayrollRunException('Choose a month.');
        }
        $start = PayrollSetting::startMonth();
        if ($period < $start) {
            throw new PayrollRunException('Payroll starts from ' . $this->label($start) . '. No run can be made for an earlier month.');
        }
        if (PayrollRun::where('period', $period)->exists()) {
            throw new PayrollRunException('There is already a payroll run for ' . $this->label($period) . '.');
        }

        return DB::transaction(function () use ($period, $user) {
            $run = PayrollRun::create(['period' => $period, 'status' => PayrollRun::DRAFT, 'created_by' => $user->id]);
            $this->event($run, 'created', $user);
            $this->syncLines($run);

            return $run->fresh();
        });
    }

    /** Pull the staff list in again: new people added, people who left removed, details and amounts refreshed. Exclusions stay. */
    public function regenerate(PayrollRun $run, User $user): PayrollRun
    {
        return $this->locked($run, function (PayrollRun $run) use ($user) {
            $this->requireDraft($run);
            $this->syncLines($run);
            $this->event($run, 'regenerated', $user);

            return $run;
        });
    }

    public function exclude(PayrollRun $run, PayrollRunLine $line, string $note, User $user): PayrollRun
    {
        $note = trim($note);

        return $this->locked($run, function (PayrollRun $run) use ($line, $note, $user) {
            $this->requireDraft($run);
            if ($note === '') {
                throw new PayrollRunException('A note is required to leave someone out of this month.');
            }
            $line = $this->lineOf($run, $line);

            $line->update(['excluded_at' => now(), 'excluded_note' => $note]);
            $this->refreshTotals($run);
            $this->event($run, 'excluded', $user, $note, $line->payroll_staff_id);

            return $run;
        });
    }

    public function include(PayrollRun $run, PayrollRunLine $line, User $user): PayrollRun
    {
        return $this->locked($run, function (PayrollRun $run) use ($line, $user) {
            $this->requireDraft($run);
            $line = $this->lineOf($run, $line);

            $line->update(['excluded_at' => null, 'excluded_note' => null]);
            $this->refreshTotals($run);
            $this->event($run, 'included', $user, null, $line->payroll_staff_id);

            return $run;
        });
    }

    /** Everything that stops this draft being finalised, in plain English. @return list<string> */
    public function blockers(PayrollRun $run): array
    {
        $problems = [];

        if ($run->period < PayrollSetting::startMonth()) {
            $problems[] = 'This month is before the payroll start month (' . $this->label(PayrollSetting::startMonth()) . ').';
        }

        $problems = array_merge($problems, $this->rates->problemsFor($run->period));

        if (! $run->paidLines()->exists()) {
            $problems[] = 'Nobody is being paid in this run.';
        }

        $stale = $this->staleReasons($run);
        if ($stale) {
            $problems[] = 'The staff list has changed since this draft was made (' . implode('; ', $stale) . '). Use "Refresh from staff list" first.';
        }

        return $problems;
    }

    public function finalise(PayrollRun $run, User $user): PayrollRun
    {
        return $this->locked($run, function (PayrollRun $run) use ($user) {
            $this->requireDraft($run);

            $blockers = $this->blockers($run);
            if ($blockers) {
                throw new PayrollRunException(implode(' ', $blockers));
            }

            $config = $this->rates->forPeriod($run->period);
            $this->calculateLines($run, $config);
            $this->refreshTotals($run);

            $run->update([
                'status' => PayrollRun::FINALISED,
                'rates_snapshot' => $config,
                'finalised_by' => $user->id,
                'finalised_at' => now(),
            ]);
            $this->event($run, 'finalised', $user);

            return $run;
        });
    }

    public function reopen(PayrollRun $run, string $note, User $user): PayrollRun
    {
        $note = trim($note);

        return $this->locked($run, function (PayrollRun $run) use ($note, $user) {
            if (! $run->isFinalised()) {
                throw new PayrollRunException('Only a finalised run can be reopened.');
            }
            if ($note === '') {
                throw new PayrollRunException('A note is required to reopen a finalised run.');
            }

            $run->update(['status' => PayrollRun::DRAFT, 'finalised_by' => null, 'finalised_at' => null, 'rates_snapshot' => null]);
            $this->event($run, 'reopened', $user, $note);

            return $run;
        });
    }

    /** Short reasons the lines no longer match the staff list. @return list<string> */
    public function staleReasons(PayrollRun $run): array
    {
        $lines = $run->lines()->get()->keyBy('payroll_staff_id');
        $payable = PayrollStaff::payableIn($run->period)->get()->keyBy('id');
        $reasons = [];

        foreach ($payable as $id => $person) {
            $line = $lines->get($id);
            if (! $line) {
                $reasons[] = "{$person->full_name} is not on this run";
            } elseif ($this->differs($line, $person)) {
                $reasons[] = "{$person->full_name}'s details changed";
            }
        }
        foreach ($lines as $id => $line) {
            if (! $payable->has($id)) {
                $reasons[] = "{$line->full_name} is no longer payable this month";
            }
        }

        return $reasons;
    }

    // ── internals ────────────────────────────────────────────────────────────

    /** Make the lines match the staff list (keeping exclusions), then calculate. */
    private function syncLines(PayrollRun $run): void
    {
        $payable = PayrollStaff::payableIn($run->period)->get()->keyBy('id');
        $lines = $run->lines()->get()->keyBy('payroll_staff_id');

        foreach ($lines as $staffId => $line) {
            if (! $payable->has($staffId)) {
                $line->delete();
            }
        }
        foreach ($payable as $id => $person) {
            $attrs = ['basic' => $person->basic_salary] + collect(self::COPIED)->mapWithKeys(fn ($f) => [$f => $person->{$f}])->all();
            $line = $lines->get($id);
            $line ? $line->update($attrs) : $run->lines()->create($attrs + ['payroll_staff_id' => $id]);
        }

        $problems = $this->rates->problemsFor($run->period);
        $this->calculateLines($run, $problems ? null : $this->rates->forPeriod($run->period));
        $this->refreshTotals($run);
    }

    /** Fill each line's SSNIT, PAYE and net. With no rates in force the figures are left at zero (finalising is blocked). */
    private function calculateLines(PayrollRun $run, ?array $config): void
    {
        foreach ($run->lines()->get() as $line) {
            $line->update($config
                ? $this->calculator->calculate((string) $line->basic, $config)
                : ['ssnit_base' => 0, 'ssnit_employee' => 0, 'ssnit_employer' => 0, 'tier1' => 0, 'tier2' => 0, 'taxable' => 0, 'paye' => 0, 'net' => 0]);
        }
    }

    private function refreshTotals(PayrollRun $run): void
    {
        $sum = fn (string $column) => (string) ($run->paidLines()->sum($column) ?: '0');

        $run->update([
            'total_basic' => $sum('basic'),
            'total_ssnit_employee' => $sum('ssnit_employee'),
            'total_ssnit_employer' => $sum('ssnit_employer'),
            'total_paye' => $sum('paye'),
            'total_net' => $sum('net'),
        ]);
    }

    private function differs(PayrollRunLine $line, PayrollStaff $person): bool
    {
        foreach (self::COPIED as $field) {
            if ((string) $line->{$field} !== (string) $person->{$field}) {
                return true;
            }
        }

        return (string) $line->basic !== (string) $person->basic_salary;
    }

    private function lineOf(PayrollRun $run, PayrollRunLine $line): PayrollRunLine
    {
        if ($line->run_id !== $run->id) {
            throw new PayrollRunException('That person is not on this run.');
        }

        return $line;
    }

    private function requireDraft(PayrollRun $run): void
    {
        if (! $run->isDraft()) {
            throw new PayrollRunException('This run is finalised and locked. Only a Super Admin can reopen it.');
        }
    }

    /** Run the change in a transaction on a freshly locked copy of the run, so two people cannot act at once. */
    private function locked(PayrollRun $run, \Closure $change): PayrollRun
    {
        return DB::transaction(function () use ($run, $change) {
            $fresh = PayrollRun::lockForUpdate()->findOrFail($run->id);
            $change($fresh);

            return $fresh->fresh();
        });
    }

    private function event(PayrollRun $run, string $action, User $user, ?string $note = null, ?int $staffId = null): void
    {
        PayrollRunEvent::create(['run_id' => $run->id, 'action' => $action, 'user_id' => $user->id, 'note' => $note, 'payroll_staff_id' => $staffId]);
    }

    private function label(string $period): string
    {
        return date('F Y', strtotime($period . '-01'));
    }
}
