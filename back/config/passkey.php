<?php

// SPDX-License-Identifier: AGPL-3.0-only

return [

    /*
    |--------------------------------------------------------------------------
    | Relying Party ID
    |--------------------------------------------------------------------------
    |
    | The effective domain for WebAuthn credentials. Must be a registrable
    | domain suffix of the origin the browser uses. Defaults to the host of
    | app.url.
    |
    */

    'rp_id' => env('PASSKEY_RP_ID', parse_url(env('APP_URL', 'http://localhost:8000'), PHP_URL_HOST) ?: 'localhost'),

    /*
    |--------------------------------------------------------------------------
    | Relying Party Name
    |--------------------------------------------------------------------------
    */

    'rp_name' => env('PASSKEY_RP_NAME', env('APP_NAME', 'SSO Server')),

    /*
    |--------------------------------------------------------------------------
    | Challenge timeout (seconds)
    |--------------------------------------------------------------------------
    */

    'timeout' => env('PASSKEY_TIMEOUT', 60),

    /*
    |--------------------------------------------------------------------------
    | Allowed Origins
    |--------------------------------------------------------------------------
    |
    | Origins from which WebAuthn ceremonies are allowed (the browser origin
    | of the SPA that drives navigator.credentials). Comma-separated. Must
    | include the frontend origin. Defaults to the API url plus the origin
    | of the frontend of the mode (http://localhost:8100).
    |
    */

    'allowed_origins' => env('PASSKEY_ALLOWED_ORIGINS')
        ? array_values(array_filter(array_map('trim', explode(',', env('PASSKEY_ALLOWED_ORIGINS')))))
        : array_values(array_unique(array_filter([
            config('app.url', 'http://localhost:8000'),
            config('app.frontend_url') ?: 'http://localhost:8100',
        ]))),

];
