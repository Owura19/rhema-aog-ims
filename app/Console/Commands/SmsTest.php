<?php

namespace App\Console\Commands;

use App\Contracts\SmsSender;
use App\Models\SmsLog;
use App\Services\Sms\SmsService;
use App\Support\PhoneNumber;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/** Sends ONE real text, to check the provider settings. Prints only what happened (no number, no key). */
class SmsTest extends Command
{
    protected $signature = 'sms:test
        {phone : The mobile number to send to}
        {--message= : The text to send}';

    protected $description = 'Send one test SMS through the configured provider and print its status';

    public function handle(SmsSender $sender, SmsService $sms): int
    {
        if (! $sender->deliversToRealPhones()) {
            $this->error('Not sent: the SMS driver does not reach real phones. Set SMS_DRIVER=arkesel and ARKESEL_API_KEY.');

            return self::FAILURE;
        }

        $number = PhoneNumber::normalise((string) $this->argument('phone'));
        if ($number === null || str_starts_with($number, '+2333')) {
            $this->error('Not sent: that is not a valid Ghana mobile number.');

            return self::FAILURE;
        }

        $log = $sms->queue(
            'test',
            null,
            ['message' => trim((string) $this->option('message')) ?: 'Test message from Rhema AoG.'],
            'test:' . Str::uuid(),
            phone: $number,
            sendNow: true,
        );

        $this->line("Status: {$log->status}");

        return $log->status === SmsLog::SENT ? self::SUCCESS : self::FAILURE;
    }
}
