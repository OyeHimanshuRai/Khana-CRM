<?php

/*
|--------------------------------------------------------------------------
| The Android apps (mobile/)
|--------------------------------------------------------------------------
|
| Each app is a Trusted Web Activity: Chrome showing this site full screen.
| Chrome only hides its address bar when this site vouches for the app, by
| listing the app's package and the SHA-256 fingerprint of the key it is signed
| with at /.well-known/assetlinks.json (see routes/web.php).
|
| Two kinds of key can appear:
|
|   - the committed test key (mobile/debug.keystore), for the APKs built to try
|     the app on a phone. It is a throwaway; its fingerprint is public.
|   - the key the store build is signed with. For Google Play that is Play App
|     Signing's key (Play Console, App integrity), and its fingerprint goes in
|     the TWA_FINGERPRINTS environment variable, comma separated.
|
*/

return [
    'packages' => [
        'tech.restroone.staff',
        'tech.restroone.owner',
        'tech.restroone.jaipur',
    ],

    'fingerprints' => array_values(array_unique(array_filter(array_merge(
        // The committed test key.
        ['F8:26:2E:5E:35:46:AD:75:32:F2:EE:39:E4:E0:7E:54:97:99:6D:E0:E6:58:11:96:6B:AA:3D:BF:DD:7B:05:20'],
        array_map('trim', explode(',', (string) env('TWA_FINGERPRINTS', ''))),
    )))),
];
