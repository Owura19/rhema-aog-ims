<?php

return [

    /*
    | Funeral collections (built in stages; this file only holds the settings).
    |
    | sms_receipts   Text a funeral receipt to the payer. OFF in code: switch it on in the live .env
    |                with FUNERAL_SMS_RECEIPTS=true after a first test.
    | cutover_date   The first day the new system takes funeral money. A payment dated before it is
    |                refused (the older months come from the imported export).
    | recording_enabled  Lets /funeral/record SAVE a dues payment. OFF in code: switch it on in the live .env
    |                with FUNERAL_RECORDING_ENABLED=true once the Oct-Dec 2026 export is imported. While off, the screen
    |                only previews and the save route itself refuses and writes nothing.
    */

    'recording_enabled' => filter_var(env('FUNERAL_RECORDING_ENABLED', false), FILTER_VALIDATE_BOOLEAN),

    'sms_receipts' => filter_var(env('FUNERAL_SMS_RECEIPTS', false), FILTER_VALIDATE_BOOLEAN),

    'cutover_date' => env('FUNERAL_CUTOVER_DATE', '2027-01-01'),

];
