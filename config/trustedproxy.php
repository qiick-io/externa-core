<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Trusted proxies
    |--------------------------------------------------------------------------
    |
    | Read by Laravel's TrustProxies middleware. Comma-separated IPs/CIDRs of the
    | reverse proxies. Unset = forwarded headers are ignored. A catch-all (`*`,
    | `0.0.0.0/0`, `::/0`) logs a warning in production; Externa 1.6.0 refuses it.
    |
    */

    'proxies' => env('TRUSTED_PROXIES'),
];
