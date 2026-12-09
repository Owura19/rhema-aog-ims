<?php

namespace App\Exports;

use App\Models\PayrollRun;

/** Bank transfer schedule for a finalised run: name, bank, account number, net pay, and the total. */
class PayrollBankScheduleExport extends PayrollScheduleExport
{
    public function __construct(private readonly PayrollRun $run)
    {
    }

    public function filename(): string
    {
        return 'payroll-bank-transfer-' . $this->run->period . '.xlsx';
    }

    protected function sheetTitle(): string
    {
        return 'Bank transfers';
    }

    protected function header(): array
    {
        return ['Name', 'Bank', 'Account number', 'Net pay (GHS)'];
    }

    protected function moneyColumns(): array
    {
        return [3];
    }

    protected function rows(): array
    {
        return $this->run->paidLines()->get()->map(fn ($l) => [$l->full_name, $l->bank_name, (string) $l->bank_account_no, (string) $l->net])->all();
    }
}
