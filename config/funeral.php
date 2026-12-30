<?php

return [

    /*
    | Funeral collections (built in stages; this file only holds the settings).
    |
    | sms_receipts   Text a funeral receipt to the payer. OFF in code: switch it on in the live .env
    |                with FUNERAL_SMS_RECEIPTS=true after a first test.
    | cutover_date   The first day the new system takes funeral money. A payment dated before it is
    |                refused (the older months come from the imported export).
    */

    'sms_receipts' => filter_var(env('FUNERAL_SMS_RECEIPTS', false), FILTER_VALIDATE_BOOLEAN),

    'cutover_date' => env('FUNERAL_CUTOVER_DATE', '2027-01-01'),

];
