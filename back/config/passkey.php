<?php

// SPDX-License-Identifier: AGPL-3.0-only

use App\Support\PasskeyOrigins;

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
    | The origin of the frontend is validated before it enters the list: a
    | value that is not an http(s) origin is discarded, so a broken
    | FRONTEND_URL cannot widen the allowlist with an origin nobody
    | reviewed.
    |
    */

    'allowed_origins' => PasskeyOrigins::resolve([
        'explicit' => env('PASSKEY_ALLOWED_ORIGINS'),
        'apiUrl' => config('app.url'),
        'frontendUrl' => config('app.frontend_url'),
    ]),

];
