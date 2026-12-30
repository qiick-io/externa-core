<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Trusted proxies
    |--------------------------------------------------------------------------
    |
    | Read by Laravel's TrustProxies middleware. For self-hosted deployments,
    | list only the IP addresses or CIDRs of your trusted reverse proxies.
    |
    */

    'proxies' => env('TRUSTED_PROXIES'),
];
