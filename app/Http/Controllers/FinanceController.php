<?php

namespace App\Http\Controllers;

use App\Models\Transaction;
use App\Support\PostingAccounts;
use App\Models\Member;
use App\Models\ChurchService;
use App\Models\Harvest;
use App\Exports\FinanceExport;
use App\Services\HarvestLinker;
use App\Services\Sms\PaymentTexts;
use App\Services\TransactionLedger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class FinanceController extends Controller
{
    /**
     * Most transactions one PDF export may contain. Dompdf needs roughly
     * 20–35 ms per row on a laptop and production (t3.small) is slower, so
     * keep exports well inside the time limit. Bigger selections: Export Excel.
     */
    public const PDF_MAX_ROWS = 400;

    public function index(Request $request)
    {
        $query = Transaction::with(['member', 'churchService', 'recordedBy'])->orderByDesc('id');

        if ($request->filled('type')) {
            $query->where('type', $request->type);
        }

        if ($request->filled('category')) {
            $query->where('category', $request->category);
        }

        if ($request->filled('payment_method')) {
            $query->where('payment_method', $request->payment_method);
        }

        if ($request->filled('date_from')) {
            $query->whereDate('transaction_date', '>=', $request->date_from);
        }

        if ($request->filled('date_to')) {
            $query->whereDate('transaction_date', '<=', $request->date_to);
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('reference', 'like', "%{$search}%")
                  ->orWhere('receipt_number', 'like', "%{$search}%")
                  ->orWhere('payer_name', 'like', "%{$search}%")
                  ->orWhereHas('member', fn($m) => $m->where('first_name', 'like', "%{$search}%")
                      ->orWhere('last_name', 'like', "%{$search}%"));
            });
        }

        $transactions = $query->paginate(20)->withQueryString();

        // Build a matching base query for the summary cards, using the
        // exact same filters as the list above (but not paginated).
        $hasDateFilter = $request->filled('date_from') || $request->filled('date_to');

        $statsBase = Transaction::query();
        if ($request->filled('type')) {
            $statsBase->where('type', $request->type);
        }
        if ($request->filled('category')) {
            $statsBase->where('category', $request->category);
        }
        if ($request->filled('payment_method')) {
            $statsBase->where('payment_method', $request->payment_method);
        }
        if ($request->filled('date_from')) {
            $statsBase->whereDate('transaction_date', '>=', $request->date_from);
        }
        if ($request->filled('date_to')) {
            $statsBase->whereDate('transaction_date', '<=', $request->date_to);
        }
        if ($request->filled('search')) {
            $search = $request->search;
            $statsBase->where(function ($q) use ($search) {
                $q->where('reference', 'like', "%{$search}%")
                  ->orWhere('receipt_number', 'like', "%{$search}%")
                  ->orWhere('payer_name', 'like', "%{$search}%")
                  ->orWhereHas('member', fn($m) => $m->where('first_name', 'like', "%{$search}%")
                      ->orWhere('last_name', 'like', "%{$search}%"));
            });
        }
        // No date range selected: default to the current year, same as before
        if (!$hasDateFilter) {
            $statsBase->whereYear('transaction_date', now()->year);
        }

        $stats = [
            'total_income'    => (clone $statsBase)->where('category', 'Income')->sum('amount'),
            'total_expense'   => (clone $statsBase)->where('category', 'Expense')->sum('amount'),
            'total_tithes'    => (clone $statsBase)->where('type', 'Tithe')->sum('amount'),
            'total_offerings' => (clone $statsBase)->where('type', 'Offering')->sum('amount'),
            'total_count'     => (clone $statsBase)->count(),
        ];
        $stats['net_balance'] = $stats['total_income'] - $stats['total_expense'];

        if ($hasDateFilter) {
            $rangeLabel = ($request->filled('date_from') ? \Carbon\Carbon::parse($request->date_from)->format('M d, Y') : 'Start')
                . ' – '
                . ($request->filled('date_to') ? \Carbon\Carbon::parse($request->date_to)->format('M d, Y') : 'Today');
        } else {
            $rangeLabel = 'This Year';
        }

        return view('finance.index', compact('transactions', 'stats', 'rangeLabel'));
    }

    /** Cash / Bank accounts only (Current Assets group) for the "Paid to / from" dropdown. */
    public static function cashAccounts(): \Illuminate\Support\Collection
    {
        $currentAssetsGroup = \App\Models\Account::where('code', '1000')->first();

        return \App\Models\Account::where('is_group', false)
            ->where('type', 'Asset')
            ->when($currentAssetsGroup, fn($q) => $q->where('parent_id', $currentAssetsGroup->id))
            ->orderBy('sort_order')
            ->get();
    }

    public function create()
    {
        $members  = Member::orderBy('first_name')->get();
        $services = ChurchService::forPicker()->get();

        // Income/Expense accounts for the "Post to Account" dropdown
        $accounts = \App\Models\Account::whereIn('type', ['Income', 'Expense'])
            ->orderBy('sort_order')
            ->get();

        $cashAccounts = self::cashAccounts();

        // Balance-sheet accounts (all Asset + Liability) for asset/liability transactions
        $balanceSheetAccounts = \App\Models\Account::where('is_group', false)
            ->whereIn('type', ['Asset', 'Liability'])
            ->orderBy('type')
            ->orderBy('sort_order')
            ->get();

        $harvests = Harvest::where('status', 'Active')->orderByDesc('year')->orderBy('name')->get();

        $options = PostingAccounts::options($accounts);
        $balanceOptions = PostingAccounts::options($balanceSheetAccounts);

        return view('finance.create', compact('members', 'services', 'cashAccounts', 'harvests', 'options', 'balanceOptions'));
    }

    /**
     * Pledge picker for harvest money: the payer's pledges on a harvest (JSON).
     * rule: "single" (goes to that pledge), "choose" (staff must pick), "giver" (no pledge:
     * recorded as a harvest giver).
     */
    public function harvestPledges(Request $request, HarvestLinker $linker)
    {
        $request->validate([
            'harvest_id' => 'required|exists:harvests,id',
            'member_id'  => 'nullable|integer',
            'payer_name' => 'nullable|string|max:255',
            'transaction_id' => 'nullable|integer',   // editing: its own payment doesn't count against the balance
        ]);

        $editing = Transaction::find($request->integer('transaction_id'));
        $linked  = $editing ? $linker->linkedPayment($editing) : null;
        $harvest = Harvest::findOrFail($request->integer('harvest_id'));
        ['own' => $own, 'name' => $byName] = $linker->candidates($harvest, $request->integer('member_id') ?: null, $request->input('payer_name'));
        $real = $own->reject->isGiver();

        // single: their one pledge is used. choose: staff must pick (several, or only name
        // matches, which a person must confirm). giver: nothing to pick.
        $rule = $real->count() === 1 ? 'single' : ($real->count() > 1 || $byName->isNotEmpty() ? 'choose' : 'giver');
        $row  = fn ($p, string $match) => [
            'current'   => (int) $linked?->pledge_id === (int) $p->id ? (float) $linked->amount : 0.0,
            'id'        => $p->id,
            'reference' => $p->reference,
            'pledged'   => (float) $p->amount_pledged,
            'paid'      => $p->total_paid,
            'balance'   => $p->balance,
            'giver'     => $p->isGiver(),
            'match'     => $p->isGiver() ? 'giver' : $match,
        ];

        return response()->json([
            'rule'    => $rule,
            'pledges' => $own->map(fn ($p) => $row($p, 'own'))->concat($byName->map(fn ($p) => $row($p, 'name')))->values(),
        ]);
    }

    /**
     * For harvest money: the harvest and pledge to record it against, or a validation error.
     *
     * @return array{0: ?Harvest, 1: int|string|null} the pledge: an id, 'giver', or null (decide)
     */
    private function harvestTarget(Request $request, array $validated, HarvestLinker $linker, ?Transaction $existing = null): array
    {
        if (($validated['type'] ?? null) !== 'Harvest' || empty($validated['harvest_id'])) {
            return [null, null];
        }

        $harvest  = Harvest::findOrFail($validated['harvest_id']);
        $pledgeId = match (true) {
            $request->input('pledge_id') === 'giver' => 'giver',
            default                                  => $request->integer('pledge_id') ?: null,
        };

        if ($validated['status'] === 'Confirmed') {
            $memberId  = $validated['member_id'] ?? null;
            $payerName = $validated['payer_name'] ?? null;

            // Editing: keep the pledge it is already on when that is still one of the payer's
            if (! $pledgeId && $existing && ($current = $linker->linkedPayment($existing))) {
                if ($linker->pledgesFor($harvest, $memberId, $payerName)->contains('id', $current->pledge_id)) {
                    $pledgeId = $current->pledge_id;
                }
            }

            $resolved = $linker->resolve($harvest, $memberId, $payerName, $pledgeId);
            if ($resolved['error']) {
                throw \Illuminate\Validation\ValidationException::withMessages(['pledge_id' => $resolved['error']]);
            }
            // More than the pledge's balance: refused before anything is saved, unless accepted
            if ($resolved['pledge'] && ! $resolved['giver']) {
                $linker->checkIncrease($resolved['pledge'], (float) $validated['amount'], $existing ? $linker->linkedPayment($existing) : null,
                    $request->boolean('accept_increase'));
            }
        }

        return [$harvest, $pledgeId];
    }

    public function store(Request $request, HarvestLinker $linker)
    {
        $validated = $request->validate([
            'harvest_id'           => ['nullable', 'required_if:type,Harvest', Rule::exists('harvests', 'id')->where('status', 'Active')],
            'pledge_id'            => ['nullable', 'regex:/^([0-9]+|giver)$/'],
            'type'                 => ['required', Rule::in(PostingAccounts::types())],
            'subcategory'          => 'nullable|string|max:100',
            'account_id'           => 'nullable|exists:accounts,id',
            'cash_account_id'      => 'nullable|exists:accounts,id',
            'category'             => 'required|in:Income,Expense,Asset,Liability',
            'direction'            => 'nullable|in:in,out',
            'amount'               => 'required|numeric|min:0.01',
            'member_id'            => 'nullable|exists:members,id',
            'payer_name'           => 'nullable|string|max:255',
            'transaction_date'     => 'required|date',
            'church_service_id'    => 'nullable|exists:church_services,id',
            'payment_method'       => 'required|in:Cash,Mobile Money,Bank Transfer,Cheque,Other',
            'mobile_money_number'  => 'nullable|string|max:20',
            'cheque_number'        => 'nullable|string|max:50',
            'bank_name'            => 'nullable|string|max:255',
            'status'               => 'required|in:Pending,Confirmed,Cancelled',
            'description'          => 'nullable|string',
        ]);

        $this->checkAccountForType($validated);

        $validated['recorded_by'] = auth()->id();

        // Harvest money: which harvest/pledge it goes to (checked before anything is saved)
        [$harvest, $pledgeId] = $this->harvestTarget($request, $validated, $linker);

        // Pull out fields that aren't columns on transactions
        $cashAccountId = $request->input('cash_account_id');
        $direction     = $request->input('direction');
        unset($validated['cash_account_id'], $validated['direction'], $validated['harvest_id'], $validated['pledge_id']);

        // Asset/Liability transactions store as Income or Expense category on the
        // transaction record (based on money direction), but post to the ledger
        // against the chosen balance-sheet account.
        $balanceSheetType = null;
        if (in_array($validated['category'], ['Asset', 'Liability'])) {
            $balanceSheetType = $validated['category']; // remember it for posting
            // Money IN behaves like income (cash up), money OUT like expense (cash down)
            $validated['category'] = ($direction === 'in') ? 'Income' : 'Expense';
        }

        $acceptIncrease = $request->boolean('accept_increase');

        // The transaction, its ledger entry and (for harvest money) its pledge payment
        // are saved together or not at all.
        DB::beginTransaction();
        try {
            $finance = Transaction::create($validated);

            // ── DOUBLE-ENTRY POSTING ─────────────────────────────────
            if ($finance->account_id && $cashAccountId && $finance->status === 'Confirmed') {
                $ledger = new \App\Services\LedgerService();
                $desc = "{$finance->type} — " . ($finance->reference ?? 'Transaction');

                if ($balanceSheetType) {
                    // ASSET or LIABILITY movement
                    $amount = (float) $finance->amount;
                    if ($direction === 'in') {
                        // Money in: debit cash/bank, credit the balance-sheet account
                        $ledger->postEntry([
                            ['account_id' => $cashAccountId,        'debit' => $amount, 'credit' => 0],
                            ['account_id' => $finance->account_id,  'debit' => 0,       'credit' => $amount],
                        ], $finance->transaction_date, $desc, 'transaction', $finance->id);
                    } else {
                        // Money out: debit the balance-sheet account, credit cash/bank
                        $ledger->postEntry([
                            ['account_id' => $finance->account_id,  'debit' => $amount, 'credit' => 0],
                            ['account_id' => $cashAccountId,        'debit' => 0,       'credit' => $amount],
                        ], $finance->transaction_date, $desc, 'transaction', $finance->id);
                    }
                } elseif ($finance->category === 'Income') {
                    $ledger->postIncome(
                        (float) $finance->amount,
                        $finance->account_id,
                        $cashAccountId,
                        $finance->transaction_date,
                        $desc,
                        'transaction',
                        $finance->id
                    );
                } else {
                    $ledger->postExpense(
                        (float) $finance->amount,
                        $finance->account_id,
                        $cashAccountId,
                        $finance->transaction_date,
                        $desc,
                        'transaction',
                        $finance->id
                    );
                }
            }

            // Harvest money: record it on the payer's harvest pledge (no extra transaction)
            if ($harvest && $finance->status === 'Confirmed') {
                $linker->link($finance, $harvest, $pledgeId, null, $acceptIncrease);
            }

            // Loan repayment (e.g. Project Offering / Harvest): now that its own entry exists,
            // the repayment can be paid from the account it was received into.
            app(\App\Services\Loans\LoanService::class)->syncTransaction($finance);

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        // Saved: now the receipt text. It catches its own errors.
        app(PaymentTexts::class)->received($finance);

        return redirect()->route('finance.show', $finance)
            ->with('success', "Transaction {$finance->reference} recorded successfully!");
    }

    public function show(Transaction $finance)
    {
        $finance->load(['member', 'churchService', 'recordedBy']);
        $transaction = $finance;
        return view('finance.show', compact('transaction'));
    }

    public function edit(Transaction $finance, HarvestLinker $linker)
    {
        $transaction = $finance;
        $members     = Member::orderBy('first_name')->get();
        $services    = ChurchService::forPicker($transaction->church_service_id)->get();   // keeps this record's own service listed

        // Harvest money: the pledge it is on now, and the harvests it may be moved to
        $linked   = $linker->linkedPayment($transaction);
        $harvests = Harvest::where('status', 'Active')
            ->when($linked?->pledge?->harvest_id, fn ($q, $id) => $q->orWhere('id', $id))
            ->orderByDesc('year')->orderBy('name')->get();

        // The cash / bank account its ledger entry uses now (prefills "Paid to / from")
        $cashAccounts = self::cashAccounts();
        $currentCash  = app(TransactionLedger::class)->cashAccountId($transaction);

        // "Post to Account": the same choices as when recording, plus, for money posted to an
        // asset or liability account, the other accounts of that kind
        $accounts = \App\Models\Account::whereIn('type', ['Income', 'Expense'])->orderBy('sort_order')->get();
        $balanceSheetAccounts = in_array($transaction->account?->type, ['Asset', 'Liability'], true)
            ? \App\Models\Account::where('is_group', false)->where('type', $transaction->account->type)->orderBy('sort_order')->get()
            : collect();

        $options = PostingAccounts::options($accounts);
        $balanceOptions = PostingAccounts::options($balanceSheetAccounts);

        // A "Pledge" transaction has no harvest picker: the overpayment notice gets its figures here
        $increaseFor = ($transaction->type === 'Pledge' || ($this->isPledgePayment($transaction, $linked) && ! $linked->pledge?->harvest_id))
            && $linked?->pledge && ! $linked->pledge->isGiver() && $linked->pledge->status !== 'Cancelled'
            ? ['pledged' => (float) $linked->pledge->amount_pledged, 'paid' => $linked->pledge->total_paid, 'current' => (float) $linked->amount]
            : null;

        return view('finance.edit', compact('transaction', 'members', 'services', 'harvests', 'linked', 'cashAccounts', 'currentCash',
            'options', 'balanceOptions', 'increaseFor'));
    }

    public function update(Request $request, Transaction $finance, HarvestLinker $linker, TransactionLedger $ledger)
    {
        // One line of a receipt for several payments: some fields belong to the whole receipt
        $paymentReceipt = \App\Models\PaymentReceipt::of($finance);
        if ($paymentReceipt) {
            app(\App\Services\Finance\ReceiptLine::class)->checkEdit($request, $finance, $paymentReceipt);
        }

        $linked  = $linker->linkedPayment($finance);
        $current = $linked?->pledge?->harvest_id;
        $pledgeLocked = $this->isPledgePayment($finance, $linked);

        // Is anything other than the account being changed? (Correcting only the account, or
        // saving the form untouched, must leave the pledge, loan and member's texts alone.)
        $otherChanges = $this->changesBesidesAccount($request, $finance, $linked, $ledger);

        $validated = $request->validate([
            'account_id'           => 'sometimes|nullable|exists:accounts,id',
            'cash_account_id'      => 'nullable|exists:accounts,id',
            // an Active harvest, or the one it is already recorded against
            'harvest_id'           => ['nullable', $otherChanges && ! $pledgeLocked ? 'required_if:type,Harvest' : 'sometimes', Rule::exists('harvests', 'id')->where(
                fn ($q) => $q->where('status', 'Active')->when($current, fn ($q) => $q->orWhere('id', $current))
            )],
            'pledge_id'            => ['nullable', 'regex:/^([0-9]+|giver)$/'],
            'type'                 => ['required', Rule::in(PostingAccounts::types($finance->type))],
            'subcategory'          => 'nullable|string|max:100',
            'category'             => 'required|in:Income,Expense',
            'amount'               => 'required|numeric|min:0.01',
            'member_id'            => 'nullable|exists:members,id',
            'payer_name'           => 'nullable|string|max:255',
            'transaction_date'     => 'required|date',
            'church_service_id'    => 'nullable|exists:church_services,id',
            'payment_method'       => 'required|in:Cash,Mobile Money,Bank Transfer,Cheque,Other',
            'mobile_money_number'  => 'nullable|string|max:20',
            'cheque_number'        => 'nullable|string|max:50',
            'bank_name'            => 'nullable|string|max:255',
            'status'               => 'required|in:Pending,Confirmed,Cancelled',
            'description'          => 'nullable|string',
        ]);

        // A payment recorded on a pledge's page ("Pledge" transaction): amount, date and method
        // may be corrected here, but cancelling or re-classifying it would leave the pledge wrong.
        // That is an old "Pledge" transaction, or a Harvest one the pledge page recorded.
        $pledgePayment = $pledgeLocked ? $linked : null;
        if ($pledgePayment) {
            foreach (['status', 'type', 'category'] as $field) {
                if ($validated[$field] !== $finance->{$field}) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['pledge_payment' => 'This is a payment on pledge '
                        . ($pledgePayment->pledge?->reference ?? '(removed)') . ', so its status, type and category can\'t be changed here. '
                        . 'To cancel or remove it, delete the payment from the pledge page instead. Nothing was saved.']);
                }
            }

            // Nor can the harvest or pledge it sits on be changed through the pickers.
            $harvestSent = (string) $request->input('harvest_id');
            $pledgeSent  = (string) $request->input('pledge_id');
            if ($finance->type === 'Harvest'
                && (($harvestSent !== '' && (int) $harvestSent !== (int) $pledgePayment->pledge?->harvest_id)
                    || ($pledgeSent !== '' && ($pledgeSent === 'giver' ? ! $pledgePayment->pledge?->isGiver() : (int) $pledgeSent !== (int) $pledgePayment->pledge_id)))) {
                throw \Illuminate\Validation\ValidationException::withMessages(['pledge_payment' => 'This is a payment on pledge '
                    . ($pledgePayment->pledge?->reference ?? '(removed)') . ', so the harvest and pledge it belongs to can\'t be changed here. '
                    . 'Delete the payment from the pledge page instead and record it again. Nothing was saved.']);
            }

            // Who paid belongs to the pledge too. (Blank and missing are the same, and the form
            // submission trims stray spaces: neither is a change.)
            foreach (['member_id', 'payer_name'] as $field) {
                if (array_key_exists($field, $validated)
                    && \Illuminate\Support\Str::trim((string) $validated[$field]) !== \Illuminate\Support\Str::trim((string) $finance->{$field})) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['pledge_payment' => 'This is a payment on pledge '
                        . ($pledgePayment->pledge?->reference ?? '(removed)') . ', so its member and payer name can\'t be changed here. '
                        . 'Delete the payment from the pledge page instead and record it again for the right member. Nothing was saved.']);
                }
            }
        }

        $accountChanged = array_key_exists('account_id', $validated)
            && (int) $validated['account_id'] !== (int) $finance->account_id;
        if ($accountChanged) {
            $this->checkPostingAccount($finance, $validated, $ledger);
        }

        if (! $otherChanges) {
            // Only the account (or nothing): move the ledger entry and leave the rest alone. An
            // untouched form writes nothing unless the ledger is out of step with the transaction.
            if ($accountChanged || ! $ledger->inStep($finance)) {
                $cash = $ledger->cashAccountId($finance);
                DB::transaction(function () use ($finance, $validated, $accountChanged, $ledger, $cash) {
                    if ($accountChanged) {
                        $finance->update(['account_id' => $validated['account_id']]);
                    }
                    $ledger->repost($finance, $cash);
                });
            }

            return redirect()->route('finance.show', $finance)
                ->with('success', "Transaction {$finance->reference} updated successfully!");
        }

        // (A pledge-page payment stays on its own pledge: the pickers are not read.)
        [$harvest, $pledgeId] = $pledgePayment ? [null, null] : $this->harvestTarget($request, $validated, $linker, $finance);

        // The cash / bank side, read before the edit: the one chosen on the form, else the one
        // its ledger entry already uses.
        $cash = ($validated['cash_account_id'] ?? null) ?: $ledger->cashAccountId($finance);
        unset($validated['harvest_id'], $validated['pledge_id'], $validated['cash_account_id']);

        // A "Pledge" transaction's amount follows onto its pledge: the same rule applies
        $acceptIncrease = $request->boolean('accept_increase');
        $raise = $pledgePayment?->pledge
            && $linker->checkIncrease($pledgePayment->pledge, (float) $validated['amount'], $pledgePayment, $acceptIncrease);

        $texts = app(PaymentTexts::class);
        $before = $texts->snapshot($finance);

        DB::transaction(function () use ($finance, $validated, $linker, $harvest, $pledgeId, $ledger, $cash, $pledgePayment, $acceptIncrease, $raise, $paymentReceipt) {
            $wasHarvest = $finance->type === 'Harvest';

            $finance->update($validated);

            // Re-post its own ledger entry so the ledger matches the edited amount, date,
            // category and status (it used to keep the entry from when it was recorded).
            $ledger->repost($finance, $cash);

            // Keep the harvest pledge payment in step: amount/date/method follow the
            // transaction; a new member, harvest or pledge moves it; anything that is no
            // longer Confirmed harvest money loses it. Only for harvest money (now or before
            // this edit): a "Pledge" transaction keeps the pledge payment it belongs to.
            if (! $pledgePayment && ($wasHarvest || $finance->type === 'Harvest') && ($harvest || $linker->linkedPayment($finance))) {
                $linker->sync($finance, $harvest, $pledgeId, $acceptIncrease);
                if ($paymentReceipt) {
                    app(\App\Services\Finance\ReceiptLine::class)->checkPledge($finance, $paymentReceipt);
                }
            }

            // The pledge's paid and balance figures follow the transaction.
            $pledgePayment?->update([
                'amount'         => $finance->amount,
                'payment_date'   => $finance->transaction_date,
                'payment_method' => $finance->payment_method,
            ]);
            if ($raise) {
                $linker->raise($pledgePayment);
            }
        });

        $texts->changed($before, $finance);

        return redirect()->route('finance.show', $finance)
            ->with('success', "Transaction {$finance->reference} updated successfully!");
    }

    /**
     * A new transaction posts to one of its type's accounts; an Asset or Liability entry to
     * an account of that kind.
     */
    private function checkAccountForType(array $validated): void
    {
        $account = empty($validated['account_id']) ? null : \App\Models\Account::find($validated['account_id']);
        if (! $account) {
            return;
        }

        $category = $validated['category'];
        $problem = match (true) {
            in_array($category, ['Asset', 'Liability'], true)
                => $account->type === $category ? null : "{$account->code} — {$account->name} is not " . ($category === 'Asset' ? 'an asset' : 'a liability') . ' account.',
            ! $this->belongsToType($account, $validated['type'])
                => "{$account->code} — {$account->name} is not an account for {$validated['type']}.",
            default => null,
        };

        if ($problem) {
            throw \Illuminate\Validation\ValidationException::withMessages(['account_id' => $problem . ' Nothing was saved.']);
        }
    }

    private function belongsToType(\App\Models\Account $account, string $type): bool
    {
        $ids = PostingAccounts::idsFor($type);

        return $ids === null || in_array((int) $account->id, $ids, true);
    }

    /** Does the submitted edit form change anything besides the account posted to? */
    private function changesBesidesAccount(Request $request, Transaction $finance, ?\App\Models\PledgePayment $linked, TransactionLedger $ledger): bool
    {
        // As the form sends it: line endings and stray spaces are not changes.
        $text = fn ($value) => trim(str_replace("\r\n", "\n", is_scalar($value) ? (string) $value : ''));
        $sent = fn (string $field) => $request->exists($field) ? $text($request->input($field)) : null;

        foreach (['type', 'subcategory', 'category', 'member_id', 'payer_name', 'church_service_id', 'payment_method',
            'mobile_money_number', 'cheque_number', 'bank_name', 'status', 'description'] as $field) {
            if ($sent($field) !== null && $sent($field) !== $text($finance->{$field})) {
                return true;
            }
        }

        $amount = $sent('amount');
        if ($amount !== null && (! is_numeric($amount) || round((float) $amount * 100) !== round((float) $finance->amount * 100))) {
            return true;
        }
        $date = $sent('transaction_date');
        if ($date !== null && $date !== $finance->transaction_date->toDateString()) {
            return true;
        }

        // Blank means "as it is" for the cash account, the harvest and the pledge.
        $cash = (string) $sent('cash_account_id');
        if ($cash !== '' && (int) $cash !== (int) $ledger->cashAccountId($finance)) {
            return true;
        }
        $harvest = (string) $sent('harvest_id');
        if ($finance->type === 'Harvest' && $harvest !== '' && (int) $harvest !== (int) $linked?->pledge?->harvest_id) {
            return true;
        }
        $pledge = (string) $sent('pledge_id');

        return $finance->type === 'Harvest' && $pledge !== ''
            && ($pledge === 'giver' ? ! $linked?->pledge?->isGiver() : (int) $pledge !== (int) $linked?->pledge_id);
    }

    /**
     * A new "Post to Account" must suit the transaction: an income account for income, an
     * expense account for an expense. Money already on an asset or liability account may also
     * move to another account of that kind.
     */
    private function checkPostingAccount(Transaction $finance, array $validated, TransactionLedger $ledger): void
    {
        $account = \App\Models\Account::find($validated['account_id']);
        $category = $validated['category'];
        $kind = $finance->account?->type;

        $problem = match (true) {
            ! $account => 'Choose the account to post to.',
            $account->type !== $category && ! (in_array($kind, ['Asset', 'Liability'], true) && $account->type === $kind)
                => ($category === 'Income' ? 'An income' : 'An expense') . " transaction must post to an {$category} account. "
                    . "{$account->code} — {$account->name} is not one.",
            (int) $account->id === (int) (($validated['cash_account_id'] ?? null) ?: $ledger->cashAccountId($finance))
                => 'The account posted to cannot also be the cash or bank account.',
            // asset and liability accounts are outside the types' lists
            $account->type === $category && ! $this->belongsToType($account, $validated['type'])
                => "{$account->code} — {$account->name} is not an account for {$validated['type']}.",
            default => null,
        };

        if ($problem) {
            throw \Illuminate\Validation\ValidationException::withMessages(['account_id' => $problem . ' Nothing was saved.']);
        }
    }

    public function destroy(Transaction $finance)
    {
        $ref = $finance->reference;

        $texts = app(PaymentTexts::class);
        $before = $texts->snapshot($finance);

        // The model's deleted hook removes the ledger entry and any linked pledge payment.
        DB::transaction(fn () => $finance->delete());

        $texts->cancelled($before);

        return redirect()->route('finance.index')
            ->with('success', "Transaction {$ref} deleted.");
    }

    /**
     * The "Breakdown by Type" line of a transaction: its type, except that every Pledge-type
     * transaction is shown as Harvest, whatever the pledge's purpose or the account it is posted to
     * (the church's rule). Display only.
     */
    /**
     * Money recorded on a pledge's own page: an old "Pledge" transaction, or a Harvest one the
     * pledge page made. Its amount, date and method may be corrected in Finance; it cannot be
     * detached from its pledge.
     */
    private function isPledgePayment(Transaction $transaction, ?\App\Models\PledgePayment $linked): bool
    {
        return $linked && ($transaction->type === 'Pledge' || \App\Models\HarvestLinkEvent::isPledgePagePayment($linked->id));
    }

    private const HARVEST_LINE_SQL = "CASE WHEN transactions.type = 'Pledge' THEN 'Harvest' ELSE transactions.type END";

    public function report(Request $request)
    {
        $year  = $request->get('year', now()->year);
        $month = $request->get('month', null);

        // A date range overrides Year and Month. Unlike the Tithe Report (which needs both ends),
        // either end may be left open. Both ends are included.
        $dateFrom = $request->query('date_from');
        $dateTo   = $request->query('date_to');
        $from = $this->reportDate($dateFrom);
        $to   = $this->reportDate($dateTo);
        $rangeError = null;
        if (filled($dateFrom) && ! $from) {
            $rangeError = 'The From date is not a valid date.';
        } elseif (filled($dateTo) && ! $to) {
            $rangeError = 'The To date is not a valid date.';
        } elseif ($from && $to && $from->gt($to)) {
            $rangeError = 'The From date must not be later than the To date.';
        }
        $ranged = $from || $to || filled($dateFrom) || filled($dateTo);

        $scope = function ($q) use ($ranged, $from, $to, $year, $month) {
            $q->where('status', 'Confirmed');
            if ($ranged) {
                $from && $q->whereDate('transaction_date', '>=', $from->toDateString());
                $to && $q->whereDate('transaction_date', '<=', $to->toDateString());
            } else {
                $q->whereYear('transaction_date', $year);
                $month && $q->whereMonth('transaction_date', $month);
            }
        };

        if ($rangeError) {
            return view('finance.report', [
                'income' => 0, 'expense' => 0, 'balance' => 0,
                'byType' => collect(), 'monthRows' => [], 'topGivers' => collect(),
                'year' => $year, 'month' => $month,
                'dateFrom' => $dateFrom, 'dateTo' => $dateTo, 'ranged' => true,
                'rangeLabel' => null, 'rangeError' => $rangeError,
            ]);
        }

        $query = Transaction::query()->tap($scope);

        $income  = (clone $query)->where('category', 'Income')->sum('amount');
        $expense = (clone $query)->where('category', 'Expense')->sum('amount');
        $balance = $income - $expense;

        // One Harvest line: Harvest-type transactions plus every Pledge-type transaction
        // (display only: the cards and the grand total are unchanged, every transaction is counted once).
        $byType = Transaction::selectRaw(self::HARVEST_LINE_SQL . ' as line, category, SUM(amount) as total, COUNT(*) as count')
            ->tap($scope)
            ->groupBy('line', 'category')
            ->orderBy('line')->orderBy('category')
            ->get()
            ->each(fn ($row) => $row->type = $row->line);

        // Monthly Breakdown: the whole year when Year/Month is used (as before); the months the range touches otherwise.
        $monthly = Transaction::selectRaw('YEAR(transaction_date) as yr, MONTH(transaction_date) as month, category, SUM(amount) as total')
            ->where('status', 'Confirmed')
            ->when($ranged, function ($q) use ($from, $to) {
                $from && $q->whereDate('transaction_date', '>=', $from->toDateString());
                $to && $q->whereDate('transaction_date', '<=', $to->toDateString());
            }, fn ($q) => $q->whereYear('transaction_date', $year))
            ->groupBy('yr', 'month', 'category')
            ->orderBy('yr')->orderBy('month')
            ->get();

        $monthRows = [];
        foreach ($monthly->groupBy(fn ($r) => $r->yr . '-' . $r->month) as $rows) {
            $inc = $rows->where('category', 'Income')->sum('total');
            $exp = $rows->where('category', 'Expense')->sum('total');
            if ($inc > 0 || $exp > 0) {
                $first = $rows->first();
                $label = \Carbon\Carbon::create((int) $first->yr, (int) $first->month, 1)->format($ranged ? 'F Y' : 'F');
                $monthRows[] = ['label' => $label, 'income' => $inc, 'expense' => $exp];
            }
        }

        $topGivers = Transaction::selectRaw('member_id, SUM(amount) as total')
            ->where('category', 'Income')
            ->tap($scope)
            ->whereNotNull('member_id')
            ->groupBy('member_id')
            ->orderByDesc('total')
            ->take(10)
            ->with('member')
            ->get();

        $rangeLabel = null;
        if ($ranged) {
            $rangeLabel = match (true) {
                (bool) ($from && $to) => $from->format('d M Y') . ' to ' . $to->format('d M Y'),
                (bool) $from          => 'From ' . $from->format('d M Y'),
                default               => 'Up to ' . $to->format('d M Y'),
            };
        }

        // The read-only "Funeral Board" card: only for someone who may see both Finance and Funeral. It follows the
        // same period as the report but is never added to the figures above (and is not in the PDF or Excel export).
        $funeral = null;
        if ($request->user()->can('view finance') && $request->user()->can('view funeral')) {
            $funeral = app(\App\Services\Funeral\FuneralFinanceSummary::class)
                ->for($from, $to, (int) $year, $month ? (int) $month : null);
        }

        return view('finance.report', compact(
            'income', 'expense', 'balance',
            'byType', 'monthRows', 'topGivers',
            'year', 'month', 'dateFrom', 'dateTo', 'ranged', 'rangeLabel', 'rangeError', 'funeral'
        ));
    }

    /** A Y-m-d date from a query value, or null when empty or not a real date. */
    private function reportDate(mixed $value): ?\Carbon\Carbon
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }
        $date = \Carbon\Carbon::createFromFormat('Y-m-d', $value);

        return $date && $date->format('Y-m-d') === $value ? $date->startOfDay() : null;
    }

    public function titheReport(Request $request)
    {
        $year  = $request->get('year', now()->year);
        $month = $request->get('month', null);

        $dateFrom = $request->get('date_from');
        $dateTo   = $request->get('date_to');
        $q = Transaction::where('type', 'Tithe');
        if ($dateFrom && $dateTo) {
            $q->whereDate('transaction_date', '>=', $dateFrom)
              ->whereDate('transaction_date', '<=', $dateTo);
        } else {
            $q->whereYear('transaction_date', $year);
            if ($month) {
                $q->whereMonth('transaction_date', $month);
            }
        }

        // Per-member totals (registered members)
        $members = (clone $q)
            ->whereNotNull('member_id')
            ->selectRaw('member_id, SUM(amount) as total, COUNT(*) as payments')
            ->groupBy('member_id')
            ->orderByDesc('total')
            ->with('member')
            ->get();

        // Anonymous / walk-in tithes as one lump
        $walkIn = (clone $q)
            ->whereNull('member_id')
            ->selectRaw('SUM(amount) as total, COUNT(*) as payments')
            ->first();

        $grandTotal = (clone $q)->sum('amount');

        $years = Transaction::selectRaw('DISTINCT YEAR(transaction_date) as y')
            ->orderByDesc('y')->pluck('y');

        return view('finance.tithe-report', compact(
            'members', 'walkIn', 'grandTotal', 'year', 'month', 'years', 'dateFrom', 'dateTo'
        ));
    }

    public function exportExcel(Request $request)
    {
        // A year that is not a number (or an absurd one) is the current year.
        $year = filter_var($request->query('year'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1900, 'max_range' => 2200]]);

        return (new FinanceExport($year === false ? now()->year : $year))->download();
    }

    public function receiptView(Transaction $transaction)
    {
        $transaction->load(['member', 'churchService', 'recordedBy']);
        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('receipts.transaction', compact('transaction'));
        $pdf->setPaper([0, 0, 226.77, 600], 'portrait');
        $pdf->setOptions([
            'dpi'                  => 150,
            'defaultFont'          => 'DejaVu Sans',
            'isRemoteEnabled'      => false,
            'isHtml5ParserEnabled' => true,
        ]);
        return $pdf->stream('Receipt_' . $transaction->reference . '.pdf');
    }

    public function print(Transaction $transaction)
    {
        $transaction->load(['member', 'churchService', 'recordedBy']);
        $pledgeInfo = null;
        $pp = \App\Models\PledgePayment::with('pledge')->where('transaction_id', $transaction->id)->first();
        if ($pp && $pp->pledge) {
            $pl = $pp->pledge;
            $paid = \App\Models\PledgePayment::where('pledge_id', $pl->id)->sum('amount');
            $pledgeInfo = ['reference'=>$pl->reference,'pledged'=>(float)$pl->amount_pledged,'total_paid'=>(float)$paid,'balance'=>max(0,(float)$pl->amount_pledged-(float)$paid)];
        }
        return view('receipts.print', compact('transaction', 'pledgeInfo'));
    }

    public function exportPdf(Request $request)
    {
        // Headroom under nginx's 60 s fastcgi_read_timeout (PHP-FPM default is 30 s).
        set_time_limit(55);
        ini_set('memory_limit', '512M');
        $query = Transaction::with(['member', 'churchService', 'recordedBy'])->orderByDesc('id');

        if ($request->filled('type')) {
            $query->where('type', $request->type);
        }
        if ($request->filled('category')) {
            $query->where('category', $request->category);
        }
        if ($request->filled('payment_method')) {
            $query->where('payment_method', $request->payment_method);
        }
        if ($request->filled('date_from')) {
            $query->whereDate('transaction_date', '>=', $request->date_from);
        }
        if ($request->filled('date_to')) {
            $query->whereDate('transaction_date', '<=', $request->date_to);
        }
        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('reference', 'like', "%{$search}%")
                  ->orWhere('receipt_number', 'like', "%{$search}%")
                  ->orWhere('payer_name', 'like', "%{$search}%")
                  ->orWhereHas('member', fn($m) => $m->where('first_name', 'like', "%{$search}%")
                      ->orWhere('last_name', 'like', "%{$search}%"));
            });
        }

        // No date range given: default to the CURRENT MONTH (a whole year is too big for one PDF).
        $hasDateFilter = $request->filled('date_from') || $request->filled('date_to');
        if (!$hasDateFilter) {
            $query->whereBetween('transaction_date', [
                now()->startOfMonth()->toDateString(),
                now()->endOfMonth()->toDateString(),
            ]);
        }

        // Refuse oversized exports before loading anything (dompdf time/memory grow with row count).
        $count = (clone $query)->count();
        if ($count > self::PDF_MAX_ROWS) {
            return redirect()->route('finance.index', $request->query())->with('error',
                'This selection has ' . number_format($count) . ' transactions — too many for a PDF (maximum '
                . self::PDF_MAX_ROWS . '). Narrow the date range, or use Export Excel.');
        }

        $transactions = $query->get();

        $stats = [
            'total_income'  => $transactions->where('category', 'Income')->sum('amount'),
            'total_expense' => $transactions->where('category', 'Expense')->sum('amount'),
        ];
        $stats['net_balance'] = $stats['total_income'] - $stats['total_expense'];

        if ($hasDateFilter) {
            $rangeLabel = ($request->filled('date_from') ? \Carbon\Carbon::parse($request->date_from)->format('M d, Y') : 'Start')
                . ' to '
                . ($request->filled('date_to') ? \Carbon\Carbon::parse($request->date_to)->format('M d, Y') : 'Today');
        } else {
            $rangeLabel = now()->format('F Y'); // e.g. "November 2026"
        }

        $filters = $request->only(['search', 'type', 'category', 'payment_method', 'date_from', 'date_to']);

        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('finance.pdf', compact('transactions', 'stats', 'rangeLabel', 'filters'));
        $pdf->setPaper('a4', 'landscape');
        $pdf->setOptions([
            'dpi'                  => 150,
            'defaultFont'          => 'DejaVu Sans',
            'isRemoteEnabled'      => false,
            'isHtml5ParserEnabled' => true,
        ]);

        $filename = 'Transactions_' . now()->format('Y-m-d') . '.pdf';
        return $pdf->stream($filename);
    }
}
