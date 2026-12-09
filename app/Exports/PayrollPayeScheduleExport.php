<?php

namespace App\Exports;

use App\Models\PayrollRun;

/** PAYE schedule for GRA: name, TIN, basic, SSNIT (employee), taxable income, PAYE. */
class PayrollPayeScheduleExport extends PayrollScheduleExport
{
    public function __construct(private readonly PayrollRun $run)
    {
    }

    public function filename(): string
    {
        return 'payroll-paye-schedule-' . $this->run->period . '.xlsx';
    }

    protected function sheetTitle(): string
    {
        return 'PAYE';
    }

    protected function header(): array
    {
        return ['Name', 'TIN', 'Basic salary (GHS)', 'SSNIT employee (GHS)', 'Taxable income (GHS)', 'PAYE (GHS)'];
    }

    protected function moneyColumns(): array
    {
        return [2, 3, 4, 5];
    }

    protected function rows(): array
    {
        return $this->run->paidLines()->get()->map(fn ($l) => [
            $l->full_name, (string) $l->tin, (string) $l->basic, (string) $l->ssnit_employee, (string) $l->taxable, (string) $l->paye,
        ])->all();
    }
}
