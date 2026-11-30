<?php

return [

    /*
    |--------------------------------------------------------------------------
    | SMS driver
    |--------------------------------------------------------------------------
    | 'log'     — development: messages are written to the log, no phone receives them.
    |             In production the app refuses to send through it.
    | 'fake'    — tests only (forced by phpunit.xml): messages are recorded in memory.
    | 'arkesel' — the real provider (needs ARKESEL_API_KEY and an approved sender name).
    |             Note: this also switches on the app's activation / password-reset codes.
    */

    'driver' => env('SMS_DRIVER', 'log'),

    /*
    | Sender name shown on members' phones (at most 11 characters; must be approved by the provider).
    */

    'sender_id' => env('SMS_SENDER_ID') ?: 'RHEMAAOG',

    /*
    | Arkesel (https://sms.arkesel.com). The key is read from .env only: never hard-code or log it.
    */

    'arkesel' => [
        'key'     => env('ARKESEL_API_KEY'),
        'url'     => env('ARKESEL_URL') ?: 'https://sms.arkesel.com/api/v2/sms/send',
        'timeout' => (int) (env('ARKESEL_TIMEOUT') ?: 15),
    ],

    /*
    | When an activation or password-reset code can't be sent, EVERY code request (member or not)
    | gets the same "could not be sent" error for this many seconds. See SmsCodeSender.
    */

    'code_failure_pause_seconds' => 300,

    /*
    | When true, a member whose phone number is also recorded for another member gets no MONEY
    | text (receipts and payment corrections), because someone else could read the amount.
    */

    'skip_shared_numbers' => (bool) env('SMS_SKIP_SHARED_NUMBERS', false),

];
