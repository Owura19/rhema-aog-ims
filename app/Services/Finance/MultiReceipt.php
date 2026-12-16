<?php

namespace App\Services\Finance;

use App\Http\Controllers\FinanceController;
use App\Models\Account;
use App\Models\Harvest;
use App\Models\Member;
use App\Models\PaymentReceipt;
use App\Models\Pledge;
use App\Models\Transaction;
use App\Services\Harvest\HarvestLinkException;
use App\Services\HarvestLinker;
use App\Services\LedgerService;
use App\Services\Loans\LoanService;
use App\Support\PostingAccounts;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Saves several payments from one member as one receipt. Each line becomes an ordinary
 * Confirmed income transaction with its own ledger entry and, for harvest money, its own
 * pledge payment: exactly what recording it on its own makes. All of it is saved in one
 * database transaction, or none of it is.
 */
class MultiReceipt
{
    public const MIN_LINES = 2;
    public const MAX_LINES = 20;

    /** How many times a save is tried when another save took the same TXN or JE number. */
    private const ATTEMPTS = 5;

    public function __construct(private readonly HarvestLinker $linker, private readonly LedgerService $ledger) {}

    /** The types a line may have: the ones offered for new transactions, less Expense. */
    public static function types(): array
    {
        return array_values(array_diff(PostingAccounts::types(), config('finance_types.any_expense_account')));
    }

    /**
     * @param array<string, mixed> $input the form as sent
     *
     * @throws ValidationException nothing has been saved
     */
    public function save(array $input, int $userId): PaymentReceipt
    {
        $data = $this->validate($input);

        for ($attempt = 1; ; $attempt++) {
            if ($saved = PaymentReceipt::where('form_token', $data['form_token'])->first()) {
                return $saved;
            }

            try {
                // The whole save is tried again, not one insert: a fresh database transaction
                // is what lets the retry see the number the other save took.
                return DB::transaction(fn () => $this->write($data, $userId));
            } catch (UniqueConstraintViolationException $e) {
                if ($saved = PaymentReceipt::where('form_token', $data['form_token'])->first()) {
                    return $saved;
                }
                if ($attempt >= self::ATTEMPTS || ! str_contains($e->getMessage(), 'reference_unique')) {
                    throw $e;
                }
            }
        }
    }

    private function validate(array $input): array
    {
        $data = Validator::make($input, [
            'form_token'              => 'required|uuid',
            'member_id'               => ['required', Rule::exists('members', 'id')->whereNull('deleted_at')],
            'transaction_date'        => 'required|date',
            'church_service_id'       => 'nullable|exists:church_services,id',
            'payment_method'          => 'required|in:Cash,Mobile Money,Bank Transfer,Cheque,Other',
            'mobile_money_number'     => 'nullable|string|max:20',
            'cheque_number'           => 'nullable|string|max:50',
            'bank_name'               => 'nullable|string|max:255',
            'cash_account_id'         => ['required', Rule::in(FinanceController::cashAccounts()->pluck('id')->all())],
            'lines'                   => 'required|array|min:' . self::MIN_LINES . '|max:' . self::MAX_LINES,
            'lines.*.type'            => ['required', Rule::in(self::types())],
            'lines.*.account_id'      => 'required|integer',
            'lines.*.amount'          => 'required|numeric|min:0.01|max:999999999',
            'lines.*.description'     => 'nullable|string|max:1000',
            'lines.*.harvest_id'      => ['nullable', 'integer'],
            'lines.*.pledge_id'       => ['nullable', 'regex:/^([0-9]+|giver)$/'],
            'lines.*.accept_increase' => 'nullable|boolean',
        ], [
            'member_id.required'           => 'Choose the member the receipt is for.',
            'cash_account_id.required'     => 'Choose the cash or bank account the money was paid into.',
            'cash_account_id.in'           => 'Choose a cash or bank account for "Paid into".',
            'lines.required'               => 'Add at least two payments. A single payment is recorded with Record Transaction.',
            'lines.min'                    => 'Add at least two payments. A single payment is recorded with Record Transaction.',
            'lines.*.type.required'        => 'Choose the type of this payment.',
            'lines.*.type.in'              => 'That type cannot go on a receipt of income.',
            'lines.*.account_id.required'  => 'Choose the account to post this payment to.',
            'lines.*.amount.required'      => 'Enter the amount of this payment.',
            'lines.*.amount.min'           => 'The amount must be more than 0.',
        ])->validate();

        $data['lines'] = array_values($data['lines']);

        $errors = [];
        foreach ($data['lines'] as $i => $line) {
            $account = Account::find($line['account_id']);
            $allowed = PostingAccounts::idsFor($line['type']);
            if (! $account || $account->is_group || ! $account->is_active || $account->type !== 'Income'
                || ($allowed !== null && ! in_array((int) $account->id, $allowed, true))) {
                $errors["lines.{$i}.account_id"] = ($account ? "{$account->code} — {$account->name}" : 'That') . " is not an account for {$line['type']}.";
            }
            if ($line['type'] === 'Harvest'
                && (empty($line['harvest_id']) || ! Harvest::whereKey($line['harvest_id'])->where('status', 'Active')->exists())) {
                $errors["lines.{$i}.harvest_id"] = 'Choose an active harvest for this payment.';
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return $data;
    }

    private function write(array $data, int $userId): PaymentReceipt
    {
        // First, so a second submit of the same form waits here on the token.
        $receipt = PaymentReceipt::create(['form_token' => $data['form_token'], 'created_by' => $userId]);
        $receipt->update(['number' => PaymentReceipt::numberFor($receipt->id)]);

        $targets = $this->pledgeTargets($data);

        foreach ($data['lines'] as $i => $line) {
            $transaction = Transaction::create([
                'type'                => $line['type'],
                'category'            => 'Income',
                'status'              => 'Confirmed',
                'account_id'          => $line['account_id'],
                'amount'              => $line['amount'],
                'description'         => $line['description'] ?? null,
                'member_id'           => $data['member_id'],
                'transaction_date'    => $data['transaction_date'],
                'church_service_id'   => $data['church_service_id'] ?? null,
                'payment_method'      => $data['payment_method'],
                'mobile_money_number' => $data['mobile_money_number'] ?? null,
                'cheque_number'       => $data['cheque_number'] ?? null,
                'bank_name'           => $data['bank_name'] ?? null,
                'receipt_number'      => $receipt->number,
                'recorded_by'         => $userId,
            ]);

            $this->ledger->postIncome(
                (float) $transaction->amount,
                $transaction->account_id,
                (int) $data['cash_account_id'],
                $transaction->transaction_date,
                "{$transaction->type} — {$transaction->reference}",
                'transaction',
                $transaction->id
            );

            if (isset($targets[$i])) {
                [$harvest, $pledgeId] = $targets[$i];
                try {
                    $this->linker->link($transaction, $harvest, $pledgeId, null, ! empty($line['accept_increase']));
                } catch (ValidationException $e) {
                    // over the pledge's balance: say which line
                    throw ValidationException::withMessages(collect($e->errors())
                        ->mapWithKeys(fn ($messages, $key) => ["lines.{$i}.{$key}" => $messages])->all());
                } catch (HarvestLinkException $e) {
                    throw ValidationException::withMessages(["lines.{$i}.pledge_id" => $e->getMessage()]);
                }
            }

            app(LoanService::class)->syncTransaction($transaction);
        }

        return $receipt;
    }

    /**
     * Where each harvest line's money goes, decided before any line is written. Only the
     * member's own pledges are used, each locked until the save is over and used once.
     *
     * @return array<int, array{0: Harvest, 1: int|string}> by line: the harvest, and a pledge id or 'giver'
     */
    private function pledgeTargets(array $data): array
    {
        $lines = collect($data['lines'])->filter(fn ($line) => $line['type'] === 'Harvest');
        if ($lines->isEmpty()) {
            return [];
        }

        $memberId = (int) $data['member_id'];
        // In id order, so two receipts for the same pledges cannot lock each other out.
        $own = Pledge::whereIn('harvest_id', $lines->pluck('harvest_id')->unique()->all())
            ->where('member_id', $memberId)->orderBy('id')->lockForUpdate()->get();

        $targets = $used = $errors = [];
        foreach ($lines as $i => $line) {
            $harvest = Harvest::findOrFail($line['harvest_id']);
            $open = $own->where('harvest_id', $harvest->id)->where('status', '!=', 'Cancelled')->values();
            $chosen = ($line['pledge_id'] ?? null) ?: null;

            [$target, $error] = $this->target($harvest, $memberId, $open, $chosen);
            if (! $error) {
                $key = $target === 'giver' ? "giver:{$harvest->id}" : "pledge:{$target}";
                if (isset($used[$key])) {
                    $error = $target === 'giver'
                        ? "Line {$used[$key]} already records a gift to {$harvest->name}. Put the two amounts on one line."
                        : "Line {$used[$key]} already pays into this pledge. Put the two amounts on one line.";
                } else {
                    $used[$key] = $i + 1;
                }
            }

            if ($error) {
                $errors["lines.{$i}.pledge_id"] = $error;
            } else {
                $targets[$i] = [$harvest, $target];
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return $targets;
    }

    /**
     * @param  Collection<int, Pledge> $open the member's pledges on the harvest that are not cancelled
     * @return array{0: int|string|null, 1: ?string} a pledge id or 'giver', or the problem
     */
    private function target(Harvest $harvest, int $memberId, Collection $open, int|string|null $chosen): array
    {
        if ($chosen === 'giver') {
            return ['giver', null];
        }
        if ($chosen) {
            $pick = $open->firstWhere('id', (int) $chosen);

            return match (true) {
                ! $pick         => [null, "That is not one of this member's open pledges on {$harvest->name}."],
                $pick->isGiver() => ['giver', null],
                default          => [(int) $pick->id, null],
            };
        }

        $real = $open->reject->isGiver()->values();
        if ($real->count() === 1) {
            return [(int) $real->first()->id, null];
        }
        if ($real->count() > 1) {
            return [null, 'This member has more than one pledge on this harvest: choose which one the money is for.'];
        }

        $byName = $this->linker->candidates($harvest, $memberId, null)['name'];
        if ($byName->isNotEmpty()) {
            return [null, $byName->pluck('reference')->implode(', ') . ' is recorded under a name only and may be this member\'s. '
                . 'Record this harvest payment on its own with Record Transaction, where you can confirm it, or choose "record as a harvest giver".'];
        }

        return ['giver', null];
    }
}
