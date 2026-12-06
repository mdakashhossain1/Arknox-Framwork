<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Security Headers
    |--------------------------------------------------------------------------
    |
    | These headers are added to every response of the "web" middleware group
    | by Arknox\Http\Middleware\SetSecurityHeaders. Set a header to null to
    | leave it out. The Content-Security-Policy is off by default because a
    | strict policy has to list the CDNs and the Vite dev server you use.
    |
    */

    'headers' => [
        'enabled' => env('SECURITY_HEADERS', true),

        'X-Frame-Options' => 'SAMEORIGIN',
        'X-Content-Type-Options' => 'nosniff',
        'Referrer-Policy' => 'strict-origin-when-cross-origin',
        'Permissions-Policy' => 'geolocation=(), microphone=(), camera=()',
        'Cross-Origin-Opener-Policy' => 'same-origin',
        'Content-Security-Policy' => env('SECURITY_CSP'),
    ],

    /*
    |--------------------------------------------------------------------------
    | HTTP Strict Transport Security
    |--------------------------------------------------------------------------
    |
    | Only sent on HTTPS requests.
    |
    */

    'hsts' => [
        'enabled' => env('SECURITY_HSTS', true),
        'max_age' => 31536000,
        'include_subdomains' => true,
        'preload' => false,
    ],

];
