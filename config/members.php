<?php

/*
|--------------------------------------------------------------------------
| Member records
|--------------------------------------------------------------------------
*/

return [

    // Profile photos. Private: served only to staff with 'view members', and to the
    // mobile app through short-lived signed links.
    'photos' => [
        'disk'           => 'local',   // storage/app/private (back this folder up: see README)
        'max_kb'         => 8192,      // as uploaded (PHP upload_max_filesize must allow it too)
        'max_megapixels' => 40,        // refused before decoding (memory guard)
        'long_side'      => 600,       // stored photo, JPEG
        'thumb_side'     => 160,       // stored thumbnail, JPEG
        'quality'        => 82,
        'url_minutes'    => 60,        // signed links for the app last this long
    ],
];
