<?php

namespace Tests\Feature\Finance;

use App\Models\HarvestLinkEvent;
use App\Models\PledgePayment;
use App\Models\Transaction;

/**
 * The same Finance-edit rules for payments saved before "Pledge" stopped being a type: a "Pledge"
 * transaction with no pledge-page event. They must keep behaving exactly as they did.
 */
class LegacyPledgePaymentFinanceEditTest extends PledgePaymentFinanceEditTest
{
    protected string $expectedType = 'Pledge';

    protected function afterRecorded(PledgePayment $payment): PledgePayment
    {
        Transaction::whereKey($payment->transaction_id)->update(['type' => 'Pledge']);
        HarvestLinkEvent::query()->delete();

        return PledgePayment::findOrFail($payment->id);
    }
}
