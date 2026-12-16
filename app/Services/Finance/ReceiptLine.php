<?php

namespace App\Services\Finance;

use App\Models\Account;
use App\Models\PaymentReceipt;
use App\Models\Pledge;
use App\Models\PledgePayment;
use App\Models\Transaction;
use App\Services\TransactionLedger;
use App\Support\PostingAccounts;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The rules for changing one line of a receipt afterwards. Its amount, type and account are its
 * own. Who paid, when, how and into which account belong to the whole receipt and are locked:
 * to change one of those, the receipt is voided and entered again.
 */
class ReceiptLine
{
    /** Columns of a transaction that belong to its receipt. */
    public const LOCKED = ['member_id', 'payer_name', 'transaction_date', 'payment_method', 'category', 'status'];

    public function __construct(private readonly TransactionLedger $ledger) {}

    public static function lockedMessage(PaymentReceipt $receipt): string
    {
        return "This payment is one line of receipt {$receipt->number}, so its member, date, payment method, paid-into account, "
            . "category and status can't be changed here. If one of them is wrong, void receipt {$receipt->number} and enter it again. Nothing was saved.";
    }

    /**
     * Checks the edit form of a line before anything is saved. Locked fields the form did not
     * send (they are greyed out) are filled in as they are.
     *
     * @throws ValidationException
     */
    public function checkEdit(Request $request, Transaction $line, PaymentReceipt $receipt): void
    {
        $text = fn ($value) => Str::trim(is_scalar($value) ? (string) $value : '');

        $current = [
            // nulls stay null: a value merged in here does not pass through ConvertEmptyStringsToNull
            'member_id'        => $line->member_id,
            'payer_name'       => $line->payer_name,
            'transaction_date' => $line->transaction_date->toDateString(),
            'payment_method'   => $line->payment_method,
            'category'         => $line->category,
            'status'           => $line->status,
        ];
        foreach ($current as $field => $value) {
            if (! $request->exists($field)) {
                $request->merge([$field => $value]);
            } elseif ($text($request->input($field)) !== $text($value)) {
                throw ValidationException::withMessages(['receipt_line' => self::lockedMessage($receipt)]);
            }
        }

        $cash = $text($request->input('cash_account_id'));
        if ($cash !== '' && (int) $cash !== (int) $this->ledger->cashAccountId($line)) {
            throw ValidationException::withMessages(['receipt_line' => self::lockedMessage($receipt)]);
        }

        // A new type needs an account of that type, even if the account field was not touched.
        $type = $text($request->input('type'));
        $accountId = $request->exists('account_id') ? (int) $request->input('account_id') : (int) $line->account_id;
        if ($type !== $line->type || $accountId !== (int) $line->account_id) {
            if (! in_array($type, MultiReceipt::types(), true) && $type !== $line->type) {
                throw ValidationException::withMessages(['type' => "A payment on a receipt can't be changed to {$type}. Nothing was saved."]);
            }
            $account = Account::find($accountId);
            $allowed = PostingAccounts::idsFor($type);
            if (! $account || $account->type !== 'Income' || ($allowed !== null && ! in_array($accountId, $allowed, true))) {
                throw ValidationException::withMessages(['account_id' => ($account ? "{$account->code} — {$account->name}" : 'That') . " is not an account for {$type}. Nothing was saved."]);
            }
        }

        $pledgeId = $text($request->input('pledge_id'));
        if ($type === 'Harvest' && ctype_digit($pledgeId)) {
            $pledge = Pledge::find((int) $pledgeId);
            if (! $pledge || (int) $pledge->member_id !== (int) $line->member_id) {
                throw ValidationException::withMessages(['pledge_id' => "A payment on a receipt can only go on the member's own pledge. Nothing was saved."]);
            }
        }
    }

    /**
     * After the line's pledge payment has been brought up to date, still inside the save: a
     * pledge is paid by one line of a receipt at most.
     *
     * @throws ValidationException which rolls the edit back
     */
    public function checkPledge(Transaction $line, PaymentReceipt $receipt): void
    {
        $payment = PledgePayment::where('transaction_id', $line->id)->first();
        if (! $payment) {
            return;
        }

        $siblings = $receipt->lines()->whereKeyNot($line->id)->pluck('id');
        if (PledgePayment::where('pledge_id', $payment->pledge_id)->whereIn('transaction_id', $siblings)->exists()) {
            throw ValidationException::withMessages(['pledge_id' => "Another line of receipt {$receipt->number} already pays into that pledge. Change the amount on that line instead. Nothing was saved."]);
        }
    }
}
