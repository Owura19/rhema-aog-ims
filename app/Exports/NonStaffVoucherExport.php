<?php

namespace App\Exports;

use App\Models\NonStaffRun;

/** The non-staff allowance voucher list for a finalised run: name, role, bank, account number, amount, and the total. */
class NonStaffVoucherExport extends PayrollScheduleExport
{
    public function __construct(private readonly NonStaffRun $run)
    {
    }

    public function filename(): string
    {
        return 'non-staff-allowances-' . $this->run->period . '.xlsx';
    }

    protected function sheetTitle(): string
    {
        return 'Allowance vouchers';
    }

    protected function header(): array
    {
        return ['Name', 'Role / description', 'Bank', 'Account number', 'Allowance (GHS)'];
    }

    protected function moneyColumns(): array
    {
        return [4];
    }

    protected function rows(): array
    {
        return $this->run->paidLines()->get()->map(fn ($l) => [$l->name, $l->role_description, $l->bank_name, (string) $l->bank_account_no, (string) $l->amount])->all();
    }
}
