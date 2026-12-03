<?php

namespace App\Http\Controllers;

use App\Models\PaymentVoucher;
use App\Models\Account;
use App\Models\Transaction;
use App\Services\LedgerService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

class PaymentVoucherController extends Controller
{
    public function index(Request $request)
    {
        $query = PaymentVoucher::with(['account', 'preparedBy'])->latest('voucher_date')->latest('id');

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
            'paid'     => PaymentVoucher::where('status', 'Paid')->sum('amount'),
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

        return view('vouchers.create', compact('accounts', 'cashAccounts'));
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'voucher_date'    => 'required|date',
            'payee'           => 'required|string|max:255',
            'description'     => 'required|string',
            'category'        => 'required|in:Expense,Asset',
            'account_id'      => 'required|exists:accounts,id',
            'cash_account_id' => 'required|exists:accounts,id',
            'amount'          => 'required|numeric|min:0.01',
            'payment_method'  => 'required|in:Cash,Cheque,Bank Transfer,Mobile Money',
            'cheque_number'   => 'nullable|string|max:50',
            'paper_voucher_no' => 'nullable|string|max:30',
            'notes'           => 'nullable|string',
        ]);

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
        return view('vouchers.edit', compact('voucher', 'accounts'));
    }

    public function update(Request $request, PaymentVoucher $voucher)
    {
        $validated = $request->validate([
            'voucher_date'    => 'required|date',
            'payee'           => 'required|string|max:255',
            'description'     => 'required|string',
            'category'        => 'required|in:Expense,Asset',
            'account_id'      => 'required|exists:accounts,id',
            'cash_account_id' => 'required|exists:accounts,id',
            'amount'          => 'required|numeric|min:0.01',
            'payment_method'  => 'required|in:Cash,Cheque,Bank Transfer,Mobile Money',
            'cheque_number'   => 'nullable|string|max:50',
            'paper_voucher_no' => 'nullable|string|max:30',
            'notes'           => 'nullable|string',
        ]);

        $voucher->update($validated);

        // Adding or correcting only the paper voucher number touches no money, so the
        // posted transaction (which may have been corrected in Finance) is left as it is.
        $changed = array_diff(array_keys($voucher->getChanges()), ['updated_at']);
        $onlyPaperNo = array_values($changed) === ['paper_voucher_no'];

        // If this voucher was paid, keep its transaction + ledger posting in sync
        if (! $onlyPaperNo && $voucher->status === 'Paid' && $voucher->transaction_id) {
            $txn = \App\Models\Transaction::find($voucher->transaction_id);
            if ($txn) {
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
        }

        return redirect()->route('vouchers.show', $voucher)->with('success', "Voucher {$voucher->voucher_no} updated.");
    }

    public function destroy(PaymentVoucher $voucher)
    {
        // Void the linked transaction + its ledger entry so the books stay balanced
        if ($voucher->transaction_id) {
            $ledger = new LedgerService();
            $ledger->removeForSource('transaction', $voucher->transaction_id);
            $txn = \App\Models\Transaction::find($voucher->transaction_id);
            if ($txn) $txn->delete();
        }
        $no = $voucher->voucher_no;
        $voucher->delete();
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
     * Mark paid — THIS posts to the accounts (double-entry) and creates the transaction.
     * Money only hits the books at this step, never before.
     */
    public function pay(PaymentVoucher $voucher)
    {
        if (! $voucher->can_pay) {
            return back()->with('error', 'Only approved vouchers can be paid.');
        }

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

        $voucher->update([
            'status'         => 'Paid',
            'paid_by'        => auth()->id(),
            'paid_at'        => now(),
            'transaction_id' => $transaction->id,
        ]);

        return back()->with('success', "Voucher {$voucher->voucher_no} marked as paid and posted to the accounts.");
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

    private function nextVoucherNo(): string
    {
        // Derive from the highest existing number, not the row count,
        // so deleted vouchers (gaps) never cause a duplicate.
        $last = PaymentVoucher::selectRaw("MAX(CAST(SUBSTRING(voucher_no, 4) AS UNSIGNED)) as maxno")->value('maxno');
        $n = ((int) $last) + 1;
        return 'PV-' . str_pad($n, 5, '0', STR_PAD_LEFT);
    }
}