### Changed

- Use the public SSO session and webhook transport APIs provided by `qiick/laravel-oidc` 1.0.0-rc.11 and `qiick/laravel-outbound` 1.0.0-rc.8.
- Back-channel logout can refresh signing keys after the sender reaches the rejection limit when discovery is cached and the JWKS cooldown permits a refresh.

### Upgrade notes

- First-time SSO auto-linking and just-in-time provisioning require an ASCII mailbox name before `@`. Existing issuer and subject links and internationalised domains remain supported.
- Keep `oidc.cache.jwks_refetch_cooldown_seconds` above zero and configure Laravel's `TrustProxies` through `TRUSTED_PROXIES` when deploying behind a reverse proxy. See [the OIDC upgrade notes](UPGRADING.md#oidc-and-outbound-package-updates).
