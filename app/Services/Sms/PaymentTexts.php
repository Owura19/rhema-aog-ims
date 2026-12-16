<?php

namespace App\Services\Sms;

use App\Jobs\SendSmsJob;
use App\Models\Member;
use App\Models\PaymentReceipt;
use App\Models\PledgePayment;
use App\Models\SmsLog;
use App\Models\Transaction;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * The texts about money received: a receipt, and a correction when that payment is changed,
 * cancelled or restored. The Finance and pledge payment screens call it AFTER their save is
 * committed. Nothing here may stop or undo a payment: every error is caught and logged.
 *
 *  - Texted: Confirmed money in of type Tithe, Offering, Project Offering or Harvest, and
 *    pledge payments ("Pledge" transactions that belong to a pledge), from a current member.
 *  - Only a payment dated today or up to 7 days ago is texted about.
 *  - A correction goes only to someone whose receipt is queued, sent or may have been sent.
 *    A receipt still waiting to go is corrected or withdrawn instead.
 *  - Payments recorded together on one receipt get one text between them, listing the lines
 *    that would have been texted on their own. Changing or voiding a line acts on that text.
 */
class PaymentTexts
{
    public const DAYS = 7;
    public const NAME_LENGTH = 33;
    public const WITHDRAWN = 'withdrawn: payment changed';

    private const TYPES = ['Tithe', 'Offering', 'Project Offering', 'Harvest'];

    /** The receipt for a payment just recorded. */
    public function received(?Transaction $transaction): void
    {
        $this->safely($transaction, function () use ($transaction) {
            $now = $this->read($transaction);
            if ($now && $now['qualifies'] && $this->recent($now['date'])) {
                $this->sendReceipt($now);
            }
        });
    }

    /** The one text for several payments just recorded on a receipt. */
    public function receiptSaved(PaymentReceipt $receipt): void
    {
        $this->safely(null, function () use ($receipt) {
            $lines = $this->textedLines($receipt);
            $first = $lines[0] ?? null;
            if ($first && $this->recent($first['date'])) {
                app(SmsService::class)->queue('receipt', $first['member'], $this->receiptValues($receipt, $lines),
                    $this->wholeKey($receipt->id, $first['member_id']), $receipt);
            }
        });
    }

    /**
     * After a whole receipt is voided: $before holds the snapshots of its lines taken ahead of
     * it. One withdrawal or one correction, not one per line.
     *
     * @param list<?array> $before
     */
    public function receiptVoided(PaymentReceipt $receipt, array $before): void
    {
        $this->safely(null, function () use ($receipt, $before) {
            $told = array_values(array_filter($before, fn ($line) => $line && $line['qualifies']));
            if ($told === []) {
                return;
            }
            $log = SmsLog::where('dedupe_key', $this->wholeKey($receipt->id, $told[0]['member_id']))->first();
            if (! $log || $this->withdraw($log) || ! $this->wasTold($log->refresh()) || ! $this->recent($told[0]['date'])) {
                return;
            }

            $this->receiptCorrection($receipt, $told[0], array_sum(array_column($told, 'pesewas')), 'was cancelled');
        });
    }

    /** One line of a receipt was edited or voided: bring the receipt's text into step. */
    private function lineChanged(array $before): void
    {
        $receipt = PaymentReceipt::find($before['receipt_id']);
        $member = $before['member_id'] ? Member::find($before['member_id']) : null;
        if (! $receipt || ! $member) {
            return;
        }
        $log = SmsLog::where('dedupe_key', $this->wholeKey($receipt->id, $before['member_id']))->first();
        if (! $log) {
            return;
        }

        $lines = $this->textedLines($receipt);
        $now = array_sum(array_column($lines, 'pesewas'));
        $line = collect($lines)->firstWhere('id', $before['id']);
        $was = $now - ($line['pesewas'] ?? 0) + ($before['qualifies'] ? $before['pesewas'] : 0);
        $recent = $this->recent($before['date']);

        if ($log->status === SmsLog::QUEUED) {
            $done = $lines !== [] && $recent ? $this->rewriteWhole($log, $receipt, $lines) : $this->withdraw($log);
            if ($done) {
                return;
            }
            $log->refresh();   // it was being sent meanwhile
        }
        if ($was === $now || ! $recent || ! $this->wasTold($log)) {
            return;
        }

        $this->receiptCorrection($receipt, $before, $was,
            $now === 0 ? 'was cancelled' : 'was changed to GHS ' . number_format($now / 100, 2));
    }

    /** @return list<array> the lines of a receipt that would be texted if recorded on their own */
    private function textedLines(PaymentReceipt $receipt): array
    {
        return $receipt->lines()->get()
            ->map(fn (Transaction $line) => $this->read($line))
            ->filter(fn (?array $line) => $line && $line['qualifies'])
            ->values()->all();
    }

    /** @param non-empty-list<array> $lines */
    private function receiptValues(PaymentReceipt $receipt, array $lines): array
    {
        $byType = [];
        foreach ($lines as $line) {
            $byType[$line['type']] = ($byType[$line['type']] ?? 0) + $line['pesewas'];
        }
        $short = fn (int $pesewas) => number_format($pesewas / 100, $pesewas % 100 === 0 ? 0 : 2);

        return [
            'total'   => $short(array_sum($byType)),
            'lines'   => implode(', ', array_map(fn ($type, $pesewas) => "{$type} {$short($pesewas)}", array_keys($byType), $byType)),
            'receipt' => $receipt->number,
        ];
    }

    private function wholeKey(int $receiptId, ?int $memberId): string
    {
        return "receipt:rct:{$receiptId}:{$memberId}";
    }

    private function rewriteWhole(SmsLog $log, PaymentReceipt $receipt, array $lines): bool
    {
        $templates = app(SmsTemplates::class);
        $message = $templates->render('receipt', $this->receiptValues($receipt, $lines));

        return SmsLog::whereKey($log->id)->where('status', SmsLog::QUEUED)
            ->update(['message' => $message, 'segments' => $templates->segments($message)]) === 1;
    }

    private function receiptCorrection(PaymentReceipt $receipt, array $line, int $oldPesewas, string $change): void
    {
        $member = $line['member_id'] ? Member::find($line['member_id']) : null;
        if (! $member) {
            return;
        }
        $number = SmsLog::where('dedupe_key', 'like', "correction:rct:{$receipt->id}:%")->count() + 1;

        app(SmsService::class)->queue('correction', $member, [
            'reference' => $receipt->number, 'old_amount' => $oldPesewas / 100, 'date' => $this->day($line['date']), 'change' => $change,
        ], "correction:rct:{$receipt->id}:{$number}", $receipt);
    }

    /**
     * What a payment looks like now. Call before editing or deleting it, and hand the answer to
     * changed() or cancelled(). Null when it could not be read (then nothing is texted).
     */
    public function snapshot(?Transaction $transaction): ?array
    {
        $snapshot = null;
        $this->safely($transaction, function () use ($transaction, &$snapshot) {
            $snapshot = $this->read($transaction);
        });

        return $snapshot;
    }

    /** After an edit is saved: $before is the snapshot taken ahead of it. */
    public function changed(?array $before, ?Transaction $transaction): void
    {
        $this->safely($transaction, function () use ($before, $transaction) {
            $after = $before ? $this->read($transaction) : null;
            if (! $after) {
                return;
            }
            if ($before['receipt_id']) {
                $this->lineChanged($before);

                return;
            }
            $recent = $this->recent($after['date']);
            $sameMember = $before['member_id'] === $after['member_id'];

            // No longer this member's payment: cancelled, pending, reclassified or moved.
            if ($before['qualifies'] && (! $sameMember || ! $after['qualifies'])) {
                $this->takeBack($before, $after['date'], $recent);
            }
            // Newly a payment of this member: confirmed, restored, reclassified or moved here.
            if ($after['qualifies'] && (! $sameMember || ! $before['qualifies'])) {
                if ($recent) {
                    $this->arrived($before, $after);
                }

                return;
            }
            if ($before['qualifies'] && $after['qualifies'] && $sameMember && $before['pesewas'] !== $after['pesewas']) {
                $this->amountChanged($before, $after, $recent);
            }
            // Anything else (date, method, note, harvest link) sends nothing.
        });
    }

    /** After a payment is deleted: $before is the snapshot taken ahead of it. */
    public function cancelled(?array $before): void
    {
        $this->safely(null, function () use ($before) {
            if ($before && $before['receipt_id']) {
                $this->lineChanged($before);
            } elseif ($before && $before['qualifies']) {
                $this->takeBack($before, $before['date'], $this->recent($before['date']));
            }
        }, $before['id'] ?? null);
    }

    private function safely(?Transaction $transaction, callable $work, ?int $id = null): void
    {
        try {
            $work();
        } catch (Throwable $e) {
            try {
                // Ids and the error only: never a name, a number or the message.
                Log::error('Payment text not handled', [
                    'transaction_id' => $transaction?->getKey() ?? $id,
                    'exception'      => class_basename($e),
                    'at'             => basename($e->getFile()) . ':' . $e->getLine(),
                ]);
            } catch (Throwable) {
                // Logging failed too: the payment still stands.
            }
        }
    }

    private function read(?Transaction $transaction): ?array
    {
        $tx = $transaction ? Transaction::with('account')->find($transaction->getKey()) : null;
        if (! $tx) {
            return null;
        }

        $payment = PledgePayment::with(['pledge.harvest', 'pledge.purpose'])->where('transaction_id', $tx->id)->first();
        $member = $tx->member_id ? Member::find($tx->member_id) : null;   // deleted members are not texted

        $typed = in_array($tx->type, self::TYPES, true) || ($tx->type === 'Pledge' && $payment);

        return [
            'id'        => (int) $tx->id,
            'receipt_id' => PaymentReceipt::of($tx)?->id,
            'type'      => $tx->type,
            'reference' => $tx->reference,
            'date'      => $tx->transaction_date,
            'amount'    => (float) $tx->amount,
            'pesewas'   => (int) round((float) $tx->amount * 100),
            'member_id' => $tx->member_id ? (int) $tx->member_id : null,
            'member'    => $member,
            // Money in, confirmed, from a member; not a movement on an asset or liability account.
            'qualifies' => $typed && $member && $tx->category === 'Income' && $tx->status === 'Confirmed'
                && ! in_array($tx->account?->type, ['Asset', 'Liability'], true),
            'template'  => $typed ? $this->template($tx, $payment) : null,
        ];
    }

    /** @return array{0: string, 1: array}|null the receipt's template and its values */
    private function template(Transaction $tx, ?PledgePayment $payment): ?array
    {
        $values = ['amount' => (float) $tx->amount, 'date' => $this->day($tx->transaction_date), 'reference' => $tx->reference];

        if ($tx->type === 'Tithe') {
            return ['tithe', $values];
        }
        if ($tx->type === 'Offering') {
            return ['offering', $values];
        }
        if ($tx->type === 'Project Offering') {
            return ['pledge_payment', $values + ['purpose' => 'Project Offering']];
        }

        // Harvest money and pledge payments are described by the pledge they are on.
        $pledge = $payment?->pledge;
        if (! $pledge) {
            return null;
        }
        if ($pledge->harvest) {
            $campaign = $this->shorten($pledge->harvest->name);

            return $pledge->isGiver()
                ? ['pledge_payment', $values + ['purpose' => $campaign]]   // no "paid X of X, balance 0"
                : ['harvest', $values + [
                    'campaign' => $campaign,
                    'pledged'  => (float) $pledge->amount_pledged,
                    'paid'     => $pledge->total_paid,
                    'balance'  => $pledge->balance,
                ]];
        }

        return ['pledge_payment', $values + ['purpose' => $this->shorten($pledge->purpose?->name ?: 'your pledge')]];
    }

    /** A project, campaign or purpose name as texted: at most 33 characters, the stored one untouched. */
    private function shorten(string $name): string
    {
        $name = app(SmsTemplates::class)->clean($name);

        return Str::length($name) > self::NAME_LENGTH
            ? rtrim(Str::substr($name, 0, self::NAME_LENGTH - 3)) . '...'
            : $name;
    }

    private function recent(CarbonInterface $date): bool
    {
        $day = $date->toDateString();

        return $day >= today()->subDays(self::DAYS)->toDateString() && $day <= today()->toDateString();
    }

    private function day(CarbonInterface $date): string
    {
        return $date->format('j M Y');
    }

    private function receiptKey(int $transactionId, int $memberId): string
    {
        return "receipt:txn:{$transactionId}:{$memberId}";
    }

    private function receipt(int $transactionId, ?int $memberId): ?SmsLog
    {
        return $memberId ? SmsLog::where('dedupe_key', $this->receiptKey($transactionId, $memberId))->first() : null;
    }

    private function sendReceipt(array $now): void
    {
        if (! $now['template']) {
            return;
        }
        [$type, $values] = $now['template'];

        app(SmsService::class)->queue($type, $now['member'], $values, $this->receiptKey($now['id'], $now['member_id']),
            Transaction::find($now['id']));
    }

    private function arrived(array $before, array $after): void
    {
        $receipt = $this->receipt($after['id'], $after['member_id']);

        if (! $receipt) {
            $this->sendReceipt($after);
        } elseif ($receipt->status === SmsLog::SKIPPED && $receipt->skip_reason === self::WITHDRAWN) {
            // They were never told: send the receipt after all.
            if ($this->rewrite($receipt, SmsLog::SKIPPED, $after)) {
                SendSmsJob::dispatch($receipt->id)->afterCommit();
            }
        } elseif ($this->wasTold($receipt)) {
            $this->correction($after['member'], $after, $before['amount'], 'was restored at GHS ' . number_format($after['amount'], 2));
        }
    }

    private function takeBack(array $before, CarbonInterface $date, bool $recent): void
    {
        $receipt = $this->receipt($before['id'], $before['member_id']);
        if (! $receipt || $this->withdraw($receipt) || ! $this->wasTold($receipt->refresh()) || ! $recent) {
            return;
        }

        $this->correction($before['member'], ['date' => $date] + $before, $before['amount'], 'was cancelled');
    }

    private function amountChanged(array $before, array $after, bool $recent): void
    {
        $receipt = $this->receipt($after['id'], $after['member_id']);
        if (! $receipt) {
            return;
        }
        if ($receipt->status === SmsLog::QUEUED) {
            // Not gone yet: correct it, or hold it back if the payment is no longer recent.
            $done = $recent ? $this->rewrite($receipt, SmsLog::QUEUED, $after) : $this->withdraw($receipt);
            if ($done) {
                return;
            }
            $receipt->refresh();   // it was being sent meanwhile
        }
        if ($recent && $this->wasTold($receipt)) {
            $this->correction($after['member'], $after, $before['amount'], 'was changed to GHS ' . number_format($after['amount'], 2));
        }
    }

    private function wasTold(SmsLog $receipt): bool
    {
        return in_array($receipt->status, [SmsLog::QUEUED, SmsLog::SENT, SmsLog::UNKNOWN], true);
    }

    /** Stops a receipt that has not been sent. False if it is no longer waiting. */
    private function withdraw(SmsLog $receipt): bool
    {
        return SmsLog::whereKey($receipt->id)->where('status', SmsLog::QUEUED)
            ->update(['status' => SmsLog::SKIPPED, 'skip_reason' => self::WITHDRAWN]) === 1;
    }

    /** Puts the current wording on a receipt that is in $from, and leaves it waiting to be sent. */
    private function rewrite(SmsLog $receipt, string $from, array $now): bool
    {
        if (! $now['template']) {
            return false;
        }
        [$type, $values] = $now['template'];
        $templates = app(SmsTemplates::class);
        $message = $templates->render($type, $values + ['name' => $templates->clean((string) $now['member']->first_name) ?: 'Member']);

        return SmsLog::whereKey($receipt->id)->where('status', $from)->update([
            'type' => $type, 'message' => $message, 'segments' => $templates->segments($message),
            'status' => SmsLog::QUEUED, 'skip_reason' => null, 'error' => null,
        ]) === 1;
    }

    private function correction(?Member $member, array $payment, float $oldAmount, string $change): void
    {
        if (! $member) {
            return;
        }
        // Numbered per payment: two saves at once take the same number, so only one text goes.
        $number = SmsLog::where('dedupe_key', 'like', "correction:txn:{$payment['id']}:%")->count() + 1;

        app(SmsService::class)->queue('correction', $member, [
            'reference' => $payment['reference'], 'old_amount' => $oldAmount, 'date' => $this->day($payment['date']), 'change' => $change,
        ], "correction:txn:{$payment['id']}:{$number}", Transaction::withTrashed()->find($payment['id']));
    }
}
