<?php

namespace App\Services\WeeklyReport;

use App\Models\Account;
use App\Services\Loans\LoanService;

/**
 * The Cover Note's figures, the accountant's way: loan repayments are not counted as cash
 * payments, and what is still owed on the loan is shown under the cash line. The other pages
 * keep counting repayments as payments. Read-only; sums are worked in pesewas.
 */
class WeeklyCover
{
    public function __construct(private readonly LoanService $loans) {}

    /**
     * @param  array  $report  as built by WeeklyReport
     * @return array{total_receipts: float, total_payments: float, balance: float, loan_balance: ?float}
     *     loan_balance is null when there is nothing to show: nothing owed, or no loan account
     */
    public function build(array $report): array
    {
        $pesewas = fn (float|int $amount) => (int) round($amount * 100);

        $repaid = WeeklyReport::loanRepayments($report)->sum(fn (array $row) => $pesewas($row['amount']));
        $payments = $pesewas($report['total_payments']) - $repaid;

        $account = Account::where('code', config('weekly_report.cover.loan_account_code'))->first();
        $owed = $account ? $this->loans->accountBalance($account->id, $report['to']) : 0.0;

        return [
            'total_receipts' => $report['total_receipts'],
            'total_payments' => (float) ($payments / 100),
            'balance'        => (float) (($pesewas($report['total_receipts']) - $payments) / 100),
            'loan_balance'   => $pesewas($owed) === 0 ? null : $owed,
        ];
    }
}
