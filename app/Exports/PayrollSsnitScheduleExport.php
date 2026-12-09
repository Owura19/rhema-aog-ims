<?php

namespace App\Exports;

use App\Models\PayrollRun;

/** SSNIT schedule: name, SSNIT number, basic, employee share, employer share, Tier 1 and Tier 2 amounts. Headings carry the rates the run used. */
class PayrollSsnitScheduleExport extends PayrollScheduleExport
{
    public function __construct(private readonly PayrollRun $run)
    {
    }

    public function filename(): string
    {
        return 'payroll-ssnit-schedule-' . $this->run->period . '.xlsx';
    }

    protected function sheetTitle(): string
    {
        return 'SSNIT';
    }

    protected function header(): array
    {
        $s = $this->run->rates_snapshot ?? [];
        $pct = fn (string $key) => isset($s[$key]) ? ' ' . rtrim(rtrim($s[$key], '0'), '.') . '%' : '';

        return [
            'Name', 'SSNIT number', 'Basic salary (GHS)',
            'Employee' . $pct('ssnit_employee_pct') . ' (GHS)', 'Employer' . $pct('ssnit_employer_pct') . ' (GHS)',
            'Tier 1' . $pct('tier1_pct') . ' (GHS)', 'Tier 2' . $pct('tier2_pct') . ' (GHS)',
        ];
    }

    protected function moneyColumns(): array
    {
        return [2, 3, 4, 5, 6];
    }

    protected function rows(): array
    {
        return $this->run->paidLines()->get()->map(fn ($l) => [
            $l->full_name, (string) $l->ssnit_no, (string) $l->basic, (string) $l->ssnit_employee, (string) $l->ssnit_employer, (string) $l->tier1, (string) $l->tier2,
        ])->all();
    }
}
