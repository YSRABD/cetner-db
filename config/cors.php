<?php

/*
 * Cross-origin requests (D-057). The desktop and phone apps call the API from native code, which CORS does not
 * concern, so no web origin is allowed by default (the security guide's "API responses"). A browser build of the
 * desktop app (feedback item 44) lists its own origins in CORS_ALLOWED_ORIGINS, comma separated, e.g.
 * "http://localhost:1420,http://tauri.localhost,tauri://localhost"; it then reads a file's name from
 * Content-Disposition.
 */
return [

    'paths' => ['api/*'],

    'allowed_methods' => ['*'],

    'allowed_origins' => array_values(array_filter(array_map('trim', explode(',', (string) env('CORS_ALLOWED_ORIGINS', ''))),
        fn (string $origin) => $origin !== '' && $origin !== '*')),

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['*'],

    'exposed_headers' => ['Content-Disposition'],

    'max_age' => 600,

    // Bearer tokens only: no cookies cross origins.
    'supports_credentials' => false,

];
