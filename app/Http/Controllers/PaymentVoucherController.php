<?php

namespace App\Http\Controllers;

use App\Models\PaymentVoucher;
use App\Models\Account;
use App\Models\JournalLine;
use App\Models\Transaction;
use App\Services\LedgerService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class PaymentVoucherController extends Controller
{
    public function index(Request $request)
    {
        $query = PaymentVoucher::with(['account', 'cashAccount', 'preparedBy'])->latest('voucher_date')->latest('id');

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        // (a hand-typed ?search[]=… is ignored)
        $search = is_string($request->query('search')) ? trim($request->query('search')) : '';
        if ($search !== '') {
            $this->search($query, $search);
        }

        $vouchers = $query->paginate(20)->withQueryString();

        $stats = [
            'pending'  => PaymentVoucher::where('status', 'Pending')->count(),
            'approved' => PaymentVoucher::where('status', 'Approved')->count(),
            // payments only: moving money between the church's own accounts pays nobody
            'paid'     => PaymentVoucher::where('status', 'Paid')->where('category', '!=', PaymentVoucher::TRANSFER)->sum('amount'),
        ];

        return view('vouchers.index', compact('vouchers', 'stats', 'search'));
    }

    /** Partial match on the voucher's text columns and, for a number, its amount. */
    private function search(Builder $query, string $term): void
    {
        // % and _ are ordinary characters to the person typing them
        $like = fn (string $value) => '%' . addcslashes($value, '\\%_') . '%';

        $query->where(function (Builder $q) use ($term, $like) {
            foreach (['voucher_no', 'paper_voucher_no', 'payee', 'description', 'cheque_number', 'notes'] as $column) {
                $q->orWhere($column, 'like', $like($term));
            }
            // "3200", "3,200" and "3,200.00" all look for the amount, stored as 3200.00
            if (preg_match('/^(\d{1,3}(,\d{3})+|\d+)(\.\d{0,2})?$/', $term)) {
                $q->orWhereRaw('CAST(amount AS CHAR) LIKE ?', [$like(str_replace(',', '', $term))]);
            }
        });
    }

    public function create()
    {
        // Expense + Asset accounts to charge the payment to
        $accounts = Account::where('is_group', false)
            ->whereIn('type', ['Expense', 'Asset'])
            ->orderBy('type')->orderBy('sort_order')->get();

        // Cash/Bank accounts (Current Assets) to pay from
        $currentAssetsGroup = Account::where('code', '1000')->first();
        $cashAccounts = Account::where('is_group', false)
            ->where('type', 'Asset')
            ->when($currentAssetsGroup, fn($q) => $q->where('parent_id', $currentAssetsGroup->id))
            ->orderBy('sort_order')->get();

        [$cashIds, $transferIds] = $this->cashIds();

        return view('vouchers.create', compact('accounts', 'cashAccounts', 'cashIds', 'transferIds'));
    }

    public function store(Request $request)
    {
        $validated = $this->validateVoucher($request);

        $validated['voucher_no']  = $this->nextVoucherNo();
        $validated['status']      = 'Pending';
        $validated['prepared_by'] = auth()->id();

        $voucher = PaymentVoucher::create($validated);

        return redirect()->route('vouchers.show', $voucher)
            ->with('success', "Voucher {$voucher->voucher_no} created. Print it for signatures, then approve.");
    }

    public function show(PaymentVoucher $voucher)
    {
        $voucher->load(['account', 'cashAccount', 'preparedBy', 'approvedBy', 'paidBy', 'transaction']);
        return view('vouchers.show', compact('voucher'));
    }

    // ── EDIT (edit vouchers permission) ─────────────────────────
    public function edit(PaymentVoucher $voucher)
    {
        $accounts = \App\Models\Account::orderBy('code')->get();
        [$cashIds, $transferIds] = $this->cashIds($voucher);

        return view('vouchers.edit', compact('voucher', 'accounts', 'cashIds', 'transferIds'));
    }

    public function update(Request $request, PaymentVoucher $voucher)
    {
        $validated = $this->validateVoucher($request, $voucher);

        return DB::transaction(function () use ($validated, $voucher) {
            // Locked and read again, so an edit cannot cross a payment being posted.
            $voucher = PaymentVoucher::lockForUpdate()->findOrFail($voucher->getKey());

            // A paid transfer has a journal entry and no transaction; the others the reverse.
            if ($voucher->status === 'Paid' && $voucher->is_transfer !== ($validated['category'] === PaymentVoucher::TRANSFER)) {
                return back()->withInput()->with('error', 'A paid voucher cannot be changed between Bank Transfer and Expense or Asset. Delete it and raise a new one.');
            }

            $voucher->update($validated);

            // Adding or correcting only the paper voucher number touches no money, so the
            // posted transaction (which may have been corrected in Finance) is left as it is.
            $changed = array_diff(array_keys($voucher->getChanges()), ['updated_at']);
            $onlyPaperNo = array_values($changed) === ['paper_voucher_no'];

            // If this voucher was paid, keep its posting in sync
            if (! $onlyPaperNo && $voucher->status === 'Paid') {
                if ($voucher->is_transfer) {
                    (new LedgerService())->removeForSource(PaymentVoucher::ENTRY_SOURCE, $voucher->id);
                    $this->postTransfer($voucher);
                } elseif ($voucher->transaction_id) {
                    $this->repostPayment($voucher);
                }
            }

            return redirect()->route('vouchers.show', $voucher)->with('success', "Voucher {$voucher->voucher_no} updated.");
        });
    }

    /** Brings a paid Expense or Asset voucher's transaction and ledger entry up to date. */
    private function repostPayment(PaymentVoucher $voucher): void
    {
        $txn = Transaction::find($voucher->transaction_id);
        if (! $txn) {
            return;
        }

        $txn->update([
            'account_id'       => $voucher->account_id,
            'amount'           => $voucher->amount,
            'payer_name'       => $voucher->payee,
            'transaction_date' => $voucher->voucher_date,
            'payment_method'   => $voucher->payment_method,
            'cheque_number'    => $voucher->cheque_number,
            'description'      => "Voucher {$voucher->voucher_no}: {$voucher->description}",
        ]);
        // Re-post the double-entry ledger with corrected accounts/amount
        $ledger = new LedgerService();
        $ledger->removeForSource('transaction', $txn->id);
        if ($voucher->account_id && $voucher->cash_account_id) {
            $ledger->postEntry([
                ['account_id' => $voucher->account_id,      'debit' => (float) $voucher->amount, 'credit' => 0],
                ['account_id' => $voucher->cash_account_id, 'debit' => 0, 'credit' => (float) $voucher->amount],
            ], $voucher->voucher_date, "Voucher {$voucher->voucher_no}: {$voucher->payee}", 'transaction', $txn->id);
        }
    }

    public function destroy(PaymentVoucher $voucher)
    {
        $no = $voucher->voucher_no;

        DB::transaction(function () use ($voucher) {
            $voucher = PaymentVoucher::lockForUpdate()->findOrFail($voucher->getKey());
            $ledger = new LedgerService();

            if ($voucher->is_transfer) {
                $ledger->removeForSource(PaymentVoucher::ENTRY_SOURCE, $voucher->id);
            }
            // Void the linked transaction + its ledger entry so the books stay balanced
            if ($voucher->transaction_id) {
                $ledger->removeForSource('transaction', $voucher->transaction_id);
                $txn = Transaction::find($voucher->transaction_id);
                if ($txn) $txn->delete();
            }
            $voucher->delete();
        });

        return redirect()->route('vouchers.index')->with('success', "Voucher {$no} deleted.");
    }

    /**
     * Mark approved (after physical signatures on the printout).
     */
    public function approve(PaymentVoucher $voucher)
    {
        if (! $voucher->can_approve) {
            return back()->with('error', 'Only pending vouchers can be approved.');
        }

        $voucher->update([
            'status'      => 'Approved',
            'approved_by' => auth()->id(),
            'approved_at' => now(),
        ]);

        return back()->with('success', "Voucher {$voucher->voucher_no} approved. It can now be paid.");
    }

    /**
     * Mark paid — THIS posts to the accounts. Money only hits the books at this step, never
     * before. The voucher's row is locked, so two clicks at once cannot post it twice.
     */
    public function pay(Request $request, PaymentVoucher $voucher)
    {
        return DB::transaction(function () use ($request, $voucher) {
            $voucher = PaymentVoucher::lockForUpdate()->findOrFail($voucher->getKey());

            if (! $voucher->can_pay) {
                return back()->with('error', 'Only approved vouchers can be paid.');
            }

            return $voucher->is_transfer ? $this->completeTransfer($request, $voucher) : $this->completePayment($voucher);
        });
    }

    /** An Expense or Asset voucher: creates the transaction and posts it. */
    private function completePayment(PaymentVoucher $voucher)
    {
        // Create the underlying transaction (recorded as an Expense outflow)
        $transaction = Transaction::create([
            'type'             => 'Expense',
            'category'         => 'Expense',
            'account_id'       => $voucher->account_id,
            'amount'           => $voucher->amount,
            'payer_name'       => $voucher->payee,
            'transaction_date' => $voucher->voucher_date,
            'payment_method'   => $voucher->payment_method,
            'cheque_number'    => $voucher->cheque_number,
            'status'           => 'Confirmed',
            'description'      => "Voucher {$voucher->voucher_no}: {$voucher->description}",
            'recorded_by'      => auth()->id(),
        ]);

        // Post double-entry: debit the expense/asset account, credit cash/bank
        if ($voucher->account_id && $voucher->cash_account_id) {
            (new LedgerService())->postEntry([
                ['account_id' => $voucher->account_id,      'debit' => (float) $voucher->amount, 'credit' => 0],
                ['account_id' => $voucher->cash_account_id, 'debit' => 0, 'credit' => (float) $voucher->amount],
            ], $voucher->voucher_date, "Voucher {$voucher->voucher_no}: {$voucher->payee}", 'transaction', $transaction->id);
        }

        $this->markPaid($voucher, $transaction->id);

        return back()->with('success', "Voucher {$voucher->voucher_no} marked as paid and posted to the accounts.");
    }

    /**
     * A transfer voucher: one journal entry, no transaction. Taking an account below zero
     * is allowed, but only once the warning has been shown and accepted.
     */
    private function completeTransfer(Request $request, PaymentVoucher $voucher)
    {
        [$cashIds] = $this->cashIds();
        if ($voucher->account_id === $voucher->cash_account_id
            || ! $cashIds->contains($voucher->account_id) || ! $cashIds->contains($voucher->cash_account_id)) {
            return back()->with('error', 'The From and To accounts must be two different cash or bank accounts. Edit the voucher first.');
        }

        $balance = $this->ledgerPesewas($voucher->cash_account_id);
        $after = $balance - (int) round((float) $voucher->amount * 100);
        if ($after < 0 && ! $request->boolean('confirm_overdraw')) {
            return back()->with('overdraw', ['balance' => $balance / 100, 'after' => $after / 100]);
        }

        $this->postTransfer($voucher);
        $this->markPaid($voucher, null);

        return back()->with('success', "Voucher {$voucher->voucher_no} marked as done and posted to the accounts.");
    }

    /** Dr the To account / Cr the From account. */
    private function postTransfer(PaymentVoucher $voucher): void
    {
        (new LedgerService())->postEntry([
            ['account_id' => $voucher->account_id,      'debit' => (float) $voucher->amount, 'credit' => 0],
            ['account_id' => $voucher->cash_account_id, 'debit' => 0, 'credit' => (float) $voucher->amount],
        ], $voucher->voucher_date->toDateString(), Str::limit("Voucher {$voucher->voucher_no}: {$voucher->description}", 250),
            PaymentVoucher::ENTRY_SOURCE, $voucher->id);
    }

    private function markPaid(PaymentVoucher $voucher, ?int $transactionId): void
    {
        $voucher->update([
            'status'         => 'Paid',
            'paid_by'        => auth()->id(),
            'paid_at'        => now(),
            'transaction_id' => $transactionId,
        ]);
    }

    /** What the ledger says an asset account holds, in pesewas. */
    private function ledgerPesewas(int $accountId): int
    {
        $net = JournalLine::where('account_id', $accountId)->selectRaw('SUM(debit) - SUM(credit) AS net')->value('net');

        return (int) round((float) $net * 100);
    }

    public function reject(PaymentVoucher $voucher)
    {
        if (! in_array($voucher->status, ['Pending', 'Approved'])) {
            return back()->with('error', 'This voucher cannot be rejected.');
        }
        $voucher->update(['status' => 'Rejected']);
        return back()->with('success', "Voucher {$voucher->voucher_no} rejected.");
    }

    public function print(PaymentVoucher $voucher)
    {
        $voucher->load(['account', 'cashAccount', 'preparedBy', 'approvedBy']);
        return view('vouchers.print', compact('voucher'));
    }

    /** The rules for the create and edit forms; what the two accounts may be depends on the category. */
    private function validateVoucher(Request $request, ?PaymentVoucher $voucher = null): array
    {
        [$cashIds, $transferIds] = $this->cashIds($voucher);
        $account = ['required', 'exists:accounts,id'];
        $cashAccount = ['required', 'exists:accounts,id'];

        if ($request->input('category') === PaymentVoucher::TRANSFER) {
            $cashAccount = ['required', Rule::in($transferIds)];
            $account = ['required', Rule::in($transferIds), function (string $attribute, mixed $value, \Closure $fail) use ($request) {
                if ((int) $value === (int) $request->input('cash_account_id')) {
                    $fail('The From and To accounts must be different.');
                }
            }];
        } elseif ($request->input('category') === 'Asset') {
            // An older voucher already charged to one keeps it, so that it can still be edited.
            $kept = $voucher?->category === 'Asset' ? $voucher->account_id : null;
            $account[] = function (string $attribute, mixed $value, \Closure $fail) use ($cashIds, $kept) {
                if ($cashIds->contains((int) $value) && (int) $value !== $kept) {
                    $fail('A cash or bank account cannot be bought as an asset. To move money between accounts, choose Bank Transfer.');
                }
            };
        }

        return $request->validate([
            'voucher_date'    => 'required|date',
            'payee'           => 'required|string|max:255',
            'description'     => 'required|string',
            'category'        => 'required|in:Expense,Asset,Transfer',
            'account_id'      => $account,
            'cash_account_id' => $cashAccount,
            'amount'          => 'required|numeric|min:0.01',
            'payment_method'  => 'required|in:Cash,Cheque,Bank Transfer,Mobile Money',
            'cheque_number'   => 'nullable|string|max:50',
            'paper_voucher_no' => 'nullable|string|max:30',
            'notes'           => 'nullable|string',
        ], [
            'cash_account_id.in' => 'The From account must be an active cash or bank account.',
            'account_id.in'      => 'The To account must be an active cash or bank account.',
        ]);
    }

    /**
     * @return array{\Illuminate\Support\Collection, \Illuminate\Support\Collection} the ids of all
     *     cash and bank accounts, and of those a transfer may use: the active ones, and any the
     *     transfer voucher being edited already has
     */
    private function cashIds(?PaymentVoucher $voucher = null): array
    {
        $accounts = Account::cashAndBank()->get(['id', 'is_active']);
        $kept = $voucher?->is_transfer ? [$voucher->account_id, $voucher->cash_account_id] : [];

        return [
            $accounts->pluck('id'),
            $accounts->filter(fn (Account $a) => $a->is_active || in_array($a->id, $kept, true))->pluck('id')->values(),
        ];
    }

    private function nextVoucherNo(): string
    {
        // Derive from the highest existing number, not the row count,
        // so deleted vouchers (gaps) never cause a duplicate.
        $last = PaymentVoucher::selectRaw("MAX(CAST(SUBSTRING(voucher_no, 4) AS UNSIGNED)) as maxno")->value('maxno');
        $n = ((int) $last) + 1;
        return 'PV-' . str_pad($n, 5, '0', STR_PAD_LEFT);
    }
}