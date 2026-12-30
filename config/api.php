<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default API key rate limit
    |--------------------------------------------------------------------------
    |
    | Requests per minute when an API key has no explicit rate_limit_per_minute.
    | Anonymous (public) traffic uses the route throttle middleware only.
    |
    */

    'default_rate_limit_per_minute' => (int) env('API_KEY_RATE_LIMIT', 60),

    /*
    |--------------------------------------------------------------------------
    | API key rotation and expiry
    |--------------------------------------------------------------------------
    |
    | key_rotation_grace_hours: how long the secret replaced by a rotation keeps
    | working, so an integration can switch without downtime (0 = not at all).
    | key_expiry_notice_days: owners (and issuers) are notified this many days
    | before a key expires, once, by the daily externa:notify-expiring-api-keys command.
    |
    */

    'key_rotation_grace_hours' => max(0, (int) env('API_KEY_ROTATION_GRACE_HOURS', 24)),

    'key_expiry_notice_days' => max(1, (int) env('API_KEY_EXPIRY_NOTICE_DAYS', 7)),

    /*
    |--------------------------------------------------------------------------
    | Request cost budget (60 s window)
    |--------------------------------------------------------------------------
    |
    | Extra abuse control stacked after ResolveApiAccessMiddleware. 0 = disabled
    | (open default until operators set API_COST_LIMIT).
    |
    */

    'cost_limit' => (int) env('API_COST_LIMIT', 0),

    'cost' => [
        'base' => (int) env('API_COST_BASE', 1),
        'include' => (int) env('API_COST_INCLUDE', 2),
        /** Per dotted relational filter key (`author.name`), stacked with #113 budget. */
        'filter_relation' => (int) env('API_COST_FILTER_RELATION', 2),
        'mutation' => (int) env('API_COST_MUTATION', 5),
    ],

    /*
    |--------------------------------------------------------------------------
    | Payload caps
    |--------------------------------------------------------------------------
    |
    | max_body_bytes: 0 = disabled. max_per_page: existing Public API ceiling
    | made configurable (default 100, same as hard-coded before #113).
    |
    */

    'max_body_bytes' => (int) env('API_MAX_BODY_BYTES', 0),

    'max_per_page' => (int) env('API_MAX_PER_PAGE', 100),

    /*
    |--------------------------------------------------------------------------
    | Batch item write ceiling
    |--------------------------------------------------------------------------
    |
    | Max entries per Public CMS API batch create/update/delete request (#125).
    |
    */

    'max_batch_size' => max(1, (int) env('API_MAX_BATCH_SIZE', 100)),

    /*
    |--------------------------------------------------------------------------
    | Public response cache TTL (seconds)
    |--------------------------------------------------------------------------
    |
    | Safety-net TTL for versioned REST/GraphQL payload keys. Writes still
    | bump the collection version; Settings flush bumps the global epoch.
    | Global-only for now (no per-collection override) — see #115.
    |
    */

    'response_cache_ttl' => max(1, (int) env('PUBLIC_API_CACHE_TTL', 120)),

];
