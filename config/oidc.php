<?php

declare(strict_types=1);

/*
 * Externa's overrides of the qiick/laravel-oidc defaults (vendor/qiick/laravel-oidc/config/oidc.php).
 * Only these top-level keys are replaced; every other key keeps the package default.
 *
 * The provider (issuer, client id and secret), JIT, auto-link, SSO-only mode, allowed domains
 * and the button label are NOT read from here or from OIDC_* env vars: they come from
 * Settings → Authentication & Security (AppServiceProvider::registerOidcBindings()). Only the
 * Docker and lab variables of `http` are env vars.
 *
 * Package route registration is off: `routes/web.php` registers the same paths so the
 * callback can dual-read `users.oidc_sub` for one release (LegacyOidcSubjectBridgeService)
 * before the package links the identity. While SSO is off the routes still answer 404 through
 * OidcSettingsRepositoryService::isEnabled().
 */
return [

    /*
     * Unused while the app owns the callback (Fortify LoginResponse picks the home path). Kept
     * so a future switch back to the package callback stays permission-aware via `/`.
     */
    'home' => '/',

    /*
     * No remember-me cookie for SSO logins: a session it restores has no SSO identity, so a
     * back-channel logout could not end it.
     */
    'remember' => false,

    /*
     * Algorithms accepted for the signed id_token (asymmetric only). Wider than the package
     * default (RS256 alone) so IdPs that sign with PS256 / ES256 / ES384 keep working.
     */
    'id_token' => [

        'algorithms' => ['RS256', 'PS256', 'ES256', 'ES384'],

    ],

    /*
     * Where `/auth/oidc/logged-out` sends the browser once the IdP has ended its session.
     */
    'logout' => [

        'redirect_to' => '/login',

    ],

    'users' => [

        'active_column' => 'is_active',

    ],

    /*
     * Routes are registered in `routes/web.php` (same paths and names) so the callback can run
     * the legacy-subject bridge. Throttle lives on redirect only (60/min per IP); the callback
     * is exempt so a shared office IP is not locked out mid-login.
     */
    'routes' => [

        'enabled' => false,

        'prefix' => 'auth/oidc',

        'middleware' => ['web', 'guest'],

    ],

    /*
     * The package defaults, listed so .env.example documents their env vars. `discovery_base` and
     * `server_origin` serve Docker setups where the app reaches the IdP under another host than
     * the browser. Private-network access is an explicit Externa operator opt-in.
     */
    'http' => [

        'timeout_seconds' => 10,

        'discovery_base' => env('OIDC_DISCOVERY_BASE'),

        'server_origin' => env('OIDC_SERVER_ORIGIN'),

        'allow_private_hosts' => filter_var(env('EXTERNA_OIDC_ALLOW_PRIVATE_HOSTS', false), FILTER_VALIDATE_BOOL),

    ],

];
