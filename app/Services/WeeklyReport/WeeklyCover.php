<?php

namespace App\Services\WeeklyReport;

use App\Models\Account;
use App\Models\Loan;
use App\Services\Loans\LoanService;

/**
 * The Cover Note's figures: the report's payments split into loan repayments and the other
 * cash payments, so the cash line is the same as the Weekly Returns', and under it what is
 * still owed on the loan. Read-only; sums are worked in pesewas.
 */
class WeeklyCover
{
    public function __construct(private readonly LoanService $loans) {}

    /**
     * @param  array  $report  as built by WeeklyReport
     * @return array{total_receipts: float, total_payments: float, loan_repayments: ?float, balance: float, loan_balance: ?float}
     *     total_payments leaves out the loan repayments. loan_repayments is null when the period
     *     has none; loan_balance when nothing is owed or there is no loan account.
     */
    public function build(array $report): array
    {
        $pesewas = fn (float|int $amount) => (int) round($amount * 100);

        $repaid = $this->repaid($report);
        $payments = $pesewas($report['total_payments']) - $repaid;

        $account = Account::where('code', config('weekly_report.cover.loan_account_code'))->first();
        $owed = $account ? $this->loans->accountBalance($account->id, $report['to']) : 0.0;

        return [
            'total_receipts'  => $report['total_receipts'],
            'total_payments'  => (float) ($payments / 100),
            'loan_repayments' => $repaid === 0 ? null : (float) ($repaid / 100),
            'balance'         => (float) (($pesewas($report['total_receipts']) - $payments - $repaid) / 100),
            'loan_balance'    => $pesewas($owed) === 0 ? null : $owed,
        ];
    }

    /**
     * The payment rows that repay a loan, in pesewas: the automatic repayments, and any other
     * payment on a loan's liability account (a manual repayment, or one posted by hand).
     */
    private function repaid(array $report): int
    {
        $loanCodes = Account::whereIn('id', Loan::pluck('liability_account_id'))->pluck('code')
            ->push(config('weekly_report.cover.loan_account_code'))->all();

        return collect($report['payments'])->flatMap(fn (array $line) => $line['rows'])
            ->filter(fn (array $row) => ($row['counted'] ?? true) && ($row['source_type'] === 'loan_repayment' || in_array($row['account_code'], $loanCodes, true)))
            ->sum(fn (array $row) => (int) round($row['amount'] * 100));
    }
}
