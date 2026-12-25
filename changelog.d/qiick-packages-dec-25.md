### Security

- **Webhooks and outbound requests.** `qiick/laravel-outbound` 1.0.0-rc.5 fixes GHSA-47xv-f877-7fwf: the start of a large error response from another server no longer reaches the application log.
- **SSO-only mode.** A correct password of a user who must use SSO now fails exactly like a wrong one. `qiick/laravel-oidc` 1.0.0-rc.7 fixes [GHSA-hwx7-v8mf-mw76](https://github.com/qiick-io/laravel-oidc/security/advisories/GHSA-hwx7-v8mf-mw76).
- **Identity provider outages.** While the provider does not answer, back-channel logout requests no longer keep every PHP worker busy ([GHSA-pfhw-348h-hx4w](https://github.com/qiick-io/laravel-oidc/security/advisories/GHSA-pfhw-348h-hx4w)).
- **SSO sessions.** Turning SSO off now signs out everyone who signed in through SSO on their next request. The settings page says so. Requires `qiick/laravel-oidc` 1.0.0-rc.8.

### Changed

- **Old activity log entries lose their visitor details.** The daily purge permanently removes the IP address, user agent and sign-in identifier from entries that "Latest entries kept per log" keeps past the maximum age, and never before 730 days. The entry itself stays, and entries under a legal hold are not touched. Settings → General says so. Requires `qiick/laravel-audit` 1.0.0-rc.11.

### Upgrade notes

- **The removal of these details cannot be undone.** To keep them, see [UPGRADING](UPGRADING.md#activity-log-retention-and-audit-schema) before you upgrade.
