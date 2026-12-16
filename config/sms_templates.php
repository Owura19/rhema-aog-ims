<?php

/*
|--------------------------------------------------------------------------
| Wording of every church text message (edit here)
|--------------------------------------------------------------------------
| {placeholders} are filled in by App\Services\Sms\SmsTemplates. Rules:
|  - Write "GHS", never the cedi sign: it makes every message much longer and dearer.
|  - Anything outside the basic SMS alphabet would cut one SMS from 160 characters to 70, so it is
|    rewritten in plain characters before sending (ɛ → e, ɔ → o, curly quotes, long dashes…).
|  - Each message must fit ONE SMS with a 25-character first name, a 33-character campaign, purpose
|    or service name and amounts of 250,000.00 (SmsTemplatesTest checks this). Announcements and
|    tests are free text, so their length depends on what is typed.
|
| 'money' => true marks messages about payments (see sms.skip_shared_numbers).
*/

return [

    'tithe' => [
        'money' => true,
        'text'  => 'Dear {name}, we received your tithe of GHS {amount} on {date}. Ref {reference}. God bless you. - Rhema AoG',
    ],

    'offering' => [
        'money' => true,
        'text'  => 'Dear {name}, we received your offering of GHS {amount} on {date}. Ref {reference}. God bless you. - Rhema AoG',
    ],

    'harvest' => [
        'money' => true,
        'text'  => 'Thank you {name}: GHS {amount} for {campaign}, {date}. Paid {paid} of {pledged}, bal {balance}. Rhema AoG',
    ],

    // Project offering and payments on other pledges
    'pledge_payment' => [
        'money' => true,
        'text'  => 'Dear {name}, we received GHS {amount} for {purpose} on {date}. Ref {reference}. God bless you. - Rhema AoG',
    ],

    // Several payments recorded together: one text for the whole receipt. {lines} is e.g. "Tithe 500, Harvest 200".
    'receipt' => [
        'money' => true,
        'text'  => 'We received GHS {total}: {lines}. Receipt {receipt}.',
    ],

    'attendance' => [
        'money' => false,
        'text'  => 'Dear {name}, thank you for worshipping with us at {service} on {date}. God bless you. - Rhema AoG',
    ],

    'birthday' => [
        'money' => false,
        'text'  => 'Happy birthday {name}! May the Lord bless you and keep you in this new year of your life. - Rhema AoG',
    ],

    'absentee' => [
        'money' => false,
        'text'  => 'Dear {name}, we have missed you at church lately. We hope you are well and look forward to seeing you. - Rhema AoG',
    ],

    'announcement' => [
        'money' => false,
        'text'  => 'Rhema AoG: {title}. {message}',
    ],

    // A payment that was edited or cancelled. {change} is e.g. "was changed to GHS 50.00" or "was cancelled".
    'correction' => [
        'money' => true,
        'text'  => 'Dear {name}, payment {reference} of GHS {old_amount} on {date} {change}. Questions? Contact the church. - Rhema AoG',
    ],

    // php artisan sms:test
    'test' => [
        'money' => false,
        'text'  => '{message}',
    ],

];
