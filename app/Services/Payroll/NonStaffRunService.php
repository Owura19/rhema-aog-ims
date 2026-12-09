<?php

namespace App\Services\Payroll;

use App\Models\NonStaffRecipient;
use App\Models\NonStaffRun;
use App\Models\NonStaffRunEvent;
use App\Models\NonStaffRunLine;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * A month's non-staff allowance voucher list. Fixed monthly allowances paid in full: no tax, no deductions of any
 * kind. Same shape as the staff payroll run: draft (refresh, leave someone out with a note), finalise (locked),
 * reopen (Super Admin only, with a note), every step in non_staff_run_events. Nothing touches the finance ledger.
 * (The payroll start month does not apply here: it is a payroll setting.)
 */
class NonStaffRunService
{
    public function create(string $period, User $user): NonStaffRun
    {
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period)) {
            throw new PayrollRunException('Choose a month.');
        }
        if (NonStaffRun::where('period', $period)->exists()) {
            throw new PayrollRunException('There is already a non-staff run for ' . $this->label($period) . '.');
        }

        return DB::transaction(function () use ($period, $user) {
            $run = NonStaffRun::create(['period' => $period, 'status' => NonStaffRun::DRAFT, 'created_by' => $user->id]);
            $this->event($run, 'created', $user);
            $this->syncLines($run);

            return $run->fresh();
        });
    }

    public function regenerate(NonStaffRun $run, User $user): NonStaffRun
    {
        return $this->locked($run, function (NonStaffRun $run) use ($user) {
            $this->requireDraft($run);
            $this->syncLines($run);
            $this->event($run, 'regenerated', $user);
        });
    }

    public function exclude(NonStaffRun $run, NonStaffRunLine $line, string $note, User $user): NonStaffRun
    {
        $note = trim($note);

        return $this->locked($run, function (NonStaffRun $run) use ($line, $note, $user) {
            $this->requireDraft($run);
            if ($note === '') {
                throw new PayrollRunException('A note is required to leave someone out of this month.');
            }
            $line = $this->lineOf($run, $line);

            $line->update(['excluded_at' => now(), 'excluded_note' => $note]);
            $this->refreshTotal($run);
            $this->event($run, 'excluded', $user, $note, $line->recipient_id);
        });
    }

    public function include(NonStaffRun $run, NonStaffRunLine $line, User $user): NonStaffRun
    {
        return $this->locked($run, function (NonStaffRun $run) use ($line, $user) {
            $this->requireDraft($run);
            $line = $this->lineOf($run, $line);

            $line->update(['excluded_at' => null, 'excluded_note' => null]);
            $this->refreshTotal($run);
            $this->event($run, 'included', $user, null, $line->recipient_id);
        });
    }

    /** @return list<string> */
    public function blockers(NonStaffRun $run): array
    {
        $problems = [];

        if (! $run->paidLines()->exists()) {
            $problems[] = 'Nobody is being paid in this run.';
        }

        $stale = $this->staleReasons($run);
        if ($stale) {
            $problems[] = 'The recipients list has changed since this draft was made (' . implode('; ', $stale) . '). Use "Refresh from recipients" first.';
        }

        return $problems;
    }

    public function finalise(NonStaffRun $run, User $user): NonStaffRun
    {
        return $this->locked($run, function (NonStaffRun $run) use ($user) {
            $this->requireDraft($run);

            $blockers = $this->blockers($run);
            if ($blockers) {
                throw new PayrollRunException(implode(' ', $blockers));
            }

            $this->refreshTotal($run);
            $run->update(['status' => NonStaffRun::FINALISED, 'finalised_by' => $user->id, 'finalised_at' => now()]);
            $this->event($run, 'finalised', $user);
        });
    }

    public function reopen(NonStaffRun $run, string $note, User $user): NonStaffRun
    {
        $note = trim($note);

        return $this->locked($run, function (NonStaffRun $run) use ($note, $user) {
            if (! $run->isFinalised()) {
                throw new PayrollRunException('Only a finalised run can be reopened.');
            }
            if ($note === '') {
                throw new PayrollRunException('A note is required to reopen a finalised run.');
            }

            $run->update(['status' => NonStaffRun::DRAFT, 'finalised_by' => null, 'finalised_at' => null]);
            $this->event($run, 'reopened', $user, $note);
        });
    }

    /** @return list<string> */
    public function staleReasons(NonStaffRun $run): array
    {
        $lines = $run->lines()->get()->keyBy('recipient_id');
        $payable = NonStaffRecipient::where('is_active', true)->get()->keyBy('id');
        $reasons = [];

        foreach ($payable as $id => $person) {
            $line = $lines->get($id);
            if (! $line) {
                $reasons[] = "{$person->name} is not on this run";
            } elseif ($this->differs($line, $person)) {
                $reasons[] = "{$person->name}'s details changed";
            }
        }
        foreach ($lines as $id => $line) {
            if (! $payable->has($id)) {
                $reasons[] = "{$line->name} is no longer active";
            }
        }

        return $reasons;
    }

    // ── internals ────────────────────────────────────────────────────────────

    private function syncLines(NonStaffRun $run): void
    {
        $payable = NonStaffRecipient::where('is_active', true)->get()->keyBy('id');
        $lines = $run->lines()->get()->keyBy('recipient_id');

        foreach ($lines as $id => $line) {
            if (! $payable->has($id)) {
                $line->delete();
            }
        }
        foreach ($payable as $id => $person) {
            $attrs = ['amount' => $person->monthly_allowance, 'name' => $person->name, 'role_description' => $person->role_description,
                'bank_name' => $person->bank_name, 'bank_account_no' => $person->bank_account_no];
            $line = $lines->get($id);
            $line ? $line->update($attrs) : $run->lines()->create($attrs + ['recipient_id' => $id]);
        }

        $this->refreshTotal($run);
    }

    private function refreshTotal(NonStaffRun $run): void
    {
        $run->update(['total' => (string) ($run->paidLines()->sum('amount') ?: '0')]);
    }

    private function differs(NonStaffRunLine $line, NonStaffRecipient $person): bool
    {
        return (string) $line->amount !== (string) $person->monthly_allowance
            || $line->name !== $person->name
            || $line->role_description !== $person->role_description
            || $line->bank_name !== $person->bank_name
            || (string) $line->bank_account_no !== (string) $person->bank_account_no;
    }

    private function lineOf(NonStaffRun $run, NonStaffRunLine $line): NonStaffRunLine
    {
        if ($line->run_id !== $run->id) {
            throw new PayrollRunException('That person is not on this run.');
        }

        return $line;
    }

    private function requireDraft(NonStaffRun $run): void
    {
        if (! $run->isDraft()) {
            throw new PayrollRunException('This run is finalised and locked. Only a Super Admin can reopen it.');
        }
    }

    private function locked(NonStaffRun $run, \Closure $change): NonStaffRun
    {
        return DB::transaction(function () use ($run, $change) {
            $fresh = NonStaffRun::lockForUpdate()->findOrFail($run->id);
            $change($fresh);

            return $fresh->fresh();
        });
    }

    private function event(NonStaffRun $run, string $action, User $user, ?string $note = null, ?int $recipientId = null): void
    {
        NonStaffRunEvent::create(['run_id' => $run->id, 'action' => $action, 'user_id' => $user->id, 'note' => $note, 'recipient_id' => $recipientId]);
    }

    private function label(string $period): string
    {
        return date('F Y', strtotime($period . '-01'));
    }
}
