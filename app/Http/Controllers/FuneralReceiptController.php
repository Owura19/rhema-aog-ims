<?php

namespace App\Http\Controllers;

use App\Models\FuneralReceipt;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The printable receipt. Built only from the receipt row and the snapshot saved with it, so it never changes afterwards
 * and never reads the member's phone or Rhema member ID. The route's permission middleware runs first, so an id that does
 * not exist is a 404 only for someone allowed to see receipts.
 */
class FuneralReceiptController extends Controller
{
    public function show(Request $request, string $receiptId): View
    {
        $receipt = FuneralReceipt::findOrFail((int) $receiptId);
        $user = $request->user();
        $size = $request->query('size') === 'a4' ? 'a4' : 'a5';

        return view('funeral.receipt', [
            'receipt' => $receipt, 'snap' => $receipt->snapshot ?? [], 'size' => $size,
            'receivedOn' => $receipt->created_at,
            'canRecord' => $user->can('record funeral payments'),
            'canViewMember' => $user->can('view funeral') && $receipt->payer_membership_id !== null,
            'void' => $receipt->status === 'VOID',
        ]);
    }
}
