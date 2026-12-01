<?php

/*
| Browser-side security settings (see App\Support\Csp).
|
| CSP_MODE: off | report | enforce. `report` is the safe default: the policy is sent as Report-Only, nothing is
| blocked, and what it would have blocked arrives at /api/v1/csp-report (storage/logs/csp.log).
*/

return [
    'csp' => [
        'mode' => env('CSP_MODE', 'report'),

        // Where a page may load SCRIPT FILES from, besides this site. Inline blocks need the request's nonce instead.
        'script_hosts' => [
            'https://checkout.razorpay.com',   // the payment window
            'https://www.gstatic.com',         // Firebase (push notifications)
            'https://unpkg.com',               // the barcode scanner library on the counter
        ],

        'style_hosts' => [
            'https://fonts.bunny.net',
            'https://fonts.googleapis.com',
            'https://cdnjs.cloudflare.com',
        ],

        // Where a page's own scripts may call.
        'connect_hosts' => [
            'https://api.razorpay.com',
            'https://lumberjack.razorpay.com',
            'https://lumberjack-metrics.razorpay.com',
            'https://nominatim.openstreetmap.org',   // the address search on the shop map
            'https://fcm.googleapis.com',
            'https://firebaseinstallations.googleapis.com',
            'https://fcmregistrations.googleapis.com',
        ],

        // Payment frames and the places a form may post to besides this site.
        'frame_hosts' => [
            'https://api.razorpay.com',
            'https://checkout.razorpay.com',
        ],
    ],
];
