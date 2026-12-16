<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\ChurchService;
use App\Models\Harvest;
use App\Models\Member;
use App\Models\PaymentReceipt;
use App\Models\PledgePayment;
use App\Models\Transaction;
use App\Services\Finance\MultiReceipt;
use App\Services\Sms\PaymentTexts;
use App\Services\TransactionLedger;
use App\Support\PostingAccounts;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** "Record several payments": one member, one visit, one receipt with a line per payment. */
class PaymentReceiptController extends Controller
{
    public function create()
    {
        return view('finance.receipts.create', [
            'members'      => Member::orderBy('first_name')->get(),
            'services'     => ChurchService::forPicker()->get(),
            'cashAccounts' => FinanceController::cashAccounts(),
            'harvests'     => Harvest::where('status', 'Active')->orderByDesc('year')->orderBy('name')->get(),
            'types'        => MultiReceipt::types(),
            'typeAccounts' => PostingAccounts::map(),
            'options'      => PostingAccounts::options(Account::where('type', 'Income')->orderBy('sort_order')->get()),
        ]);
    }

    public function store(Request $request, MultiReceipt $receipts)
    {
        $receipt = $receipts->save($request->all(), (int) auth()->id());

        if (! $receipt->wasRecentlyCreated) {
            return redirect()->route('finance.receipts.show', $receipt)
                ->with('success', "This form was already saved as receipt {$receipt->number}. Nothing was recorded twice.");
        }

        // Saved: now the one text for the receipt. It catches its own errors.
        app(PaymentTexts::class)->receiptSaved($receipt);

        return redirect()->route('finance.receipts.show', $receipt)
            ->with('success', "Receipt {$receipt->number} recorded.");
    }

    public function show(PaymentReceipt $receipt, TransactionLedger $ledger)
    {
        return view('finance.receipts.show', $this->details($receipt, $ledger));
    }

    public function print(PaymentReceipt $receipt, TransactionLedger $ledger)
    {
        return view('finance.receipts.print', $this->details($receipt, $ledger));
    }

    /** Voids every payment still on the receipt: all of them or none. The number is kept. */
    public function destroy(PaymentReceipt $receipt)
    {
        $texts = app(PaymentTexts::class);

        $snapshots = DB::transaction(function () use ($receipt, $texts) {
            $snapshots = [];
            foreach ($receipt->lines()->lockForUpdate()->get() as $line) {
                $snapshots[] = $texts->snapshot($line);
                // The model's deleted hook removes the line's ledger entry and pledge payment.
                $line->delete();
            }

            return $snapshots;
        });

        if ($snapshots === []) {
            return redirect()->route('finance.receipts.show', $receipt)->with('success', "Receipt {$receipt->number} was already voided.");
        }

        $texts->receiptVoided($receipt, $snapshots);

        return redirect()->route('finance.receipts.show', $receipt)->with('success', "Receipt {$receipt->number} voided.");
    }

    /**
     * What the receipt's page and its printout show. Voided lines are listed but not counted.
     */
    private function details(PaymentReceipt $receipt, TransactionLedger $ledger): array
    {
        $all = Transaction::withTrashed()->with(['member', 'churchService', 'recordedBy', 'account'])
            ->where('receipt_number', $receipt->number)->orderBy('id')->get();
        $lines = $all->reject->trashed()->values();

        $payments = PledgePayment::with('pledge.harvest')->whereIn('transaction_id', $lines->pluck('id'))->get()->keyBy('transaction_id');
        $first = $lines->first() ?? $all->first();
        $cashId = $lines->isNotEmpty() ? $ledger->cashAccountId($lines->first()) : null;

        return [
            'receipt'     => $receipt,
            'lines'       => $lines,
            'voided'      => $all->filter->trashed()->values(),
            'first'       => $first,
            'payments'    => $payments,
            'cashAccount' => $cashId ? Account::find($cashId) : null,
            'total'       => $lines->where('status', 'Confirmed')->sum(fn (Transaction $t) => (int) round((float) $t->amount * 100)) / 100,
        ];
    }
}
