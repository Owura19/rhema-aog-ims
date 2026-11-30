<?php

namespace App\Jobs;

use App\Contracts\SmsSender;
use App\Models\Member;
use App\Models\SmsLog;
use App\Services\Sms\SmsResult;
use App\Services\Sms\SmsService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sends one sms_logs row, at most once.
 *
 * The row is moved from "queued" to "unknown" BEFORE the provider is called. So if the worker dies
 * half way, or the job is delivered twice, nobody is texted again. Only a clear failure puts the
 * row back to "queued" for another try (3 tries in all).
 */
class SendSmsJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 60;

    private const INTERRUPTED = 'Sending was interrupted: it may or may not have been sent.';

    public function __construct(public readonly int $smsLogId) {}

    /** @return list<int> seconds to wait before the 2nd and 3rd try */
    public function backoff(): array
    {
        return [10, 60];
    }

    public function handle(SmsSender $sender): void
    {
        // Claim the row: only one run can move it out of "queued".
        $claimed = SmsLog::whereKey($this->smsLogId)
            ->where('status', SmsLog::QUEUED)
            ->update([
                'status'   => SmsLog::UNKNOWN,
                'error'    => self::INTERRUPTED,
                'attempts' => DB::raw('attempts + 1'),
            ]);

        if ($claimed === 0) {
            return;
        }

        $log = SmsLog::findOrFail($this->smsLogId);

        if ($reason = $this->blockedBecause($log, $sender)) {
            $log->update(['status' => SmsLog::SKIPPED, 'skip_reason' => $reason, 'error' => null]);

            return;
        }

        try {
            $result = $sender->send('+' . $log->phone, $log->message);
        } catch (Throwable $e) {
            Log::warning('SMS sender threw', ['sms_log_id' => $log->id, 'exception' => class_basename($e)]);
            $result = SmsResult::unknown('Unexpected error while sending: it may or may not have been sent.');
        }

        if ($result->status === SmsResult::SENT) {
            $log->update(['status' => SmsLog::SENT, 'provider_message_id' => $this->short($result->messageId, 100), 'error' => null]);

            return;
        }

        if ($result->status === SmsResult::UNKNOWN) {
            $log->update(['error' => $this->short($result->error)]);   // stays unknown, no retry

            return;
        }

        // A clear failure. Retry only on a real queue (a "sync" job cannot wait and run again).
        $retry = $log->attempts < $this->tries && $this->job !== null && $this->job->getConnectionName() !== 'sync';

        $log->update(['status' => $retry ? SmsLog::QUEUED : SmsLog::FAILED, 'error' => $this->short($result->error)]);

        if ($retry) {
            $this->release($this->backoff()[$log->attempts - 1] ?? 60);
        }
    }

    /** The queue gave up on the job: don't leave the row waiting for ever. */
    public function failed(?Throwable $exception): void
    {
        SmsLog::whereKey($this->smsLogId)
            ->where('status', SmsLog::QUEUED)
            ->update(['status' => SmsLog::FAILED, 'error' => 'The queue stopped trying before it was sent.']);
    }

    /** Checked again just before sending: things may have changed since it was queued. */
    private function blockedBecause(SmsLog $log, SmsSender $sender): ?string
    {
        if ($log->member_id !== null) {
            $member = Member::find($log->member_id);   // deleted members are not texted
            if (! $member) {
                return SmsService::SKIP_NO_MEMBER;
            }
            if ($member->sms_opt_out) {
                return SmsService::SKIP_OPTED_OUT;
            }
        } elseif ($log->type !== 'test') {
            return SmsService::SKIP_NO_MEMBER;
        }

        if (app()->isProduction() && ! $sender->deliversToRealPhones()) {
            return SmsService::SKIP_NOT_CONFIGURED;
        }

        return null;
    }

    private function short(?string $text, int $length = 250): ?string
    {
        return $text === null ? null : mb_substr($text, 0, $length);
    }
}
