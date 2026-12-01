# Upgrading Externa Core

Operator notes that do not belong in the Keep a Changelog file. Each release that needs an
extra warning gets a short section here; the full upgrade steps stay in `CHANGELOG.md`.

## 1.6.0 (Unreleased)

`php artisan externa:upgrade` now clears any on-disk configuration cache before migrate and
ends with `queue:restart`. It does **not** run `config:cache`. Rebuild the cache in your
deploy pipeline only when process `APP_ENV` matches production boots (see
`docs/runbooks/deploy.md`). If Artisan cannot boot on a stale cache, delete
`bootstrap/cache/config.php` or run `php scripts/clear-config-cache.php`, then re-run
upgrade. No schema or `.env` change for this behaviour.

**One account per email, whatever its case.** The migration
`2026_12_01_100000_make_users_email_case_insensitive` stores every `users.email` lower-cased
and trimmed and makes it unique case-insensitively. Before it changes anything it looks for
accounts whose addresses are equal once case and surrounding spaces are ignored (only possible
on PostgreSQL and SQLite); if it finds any, the upgrade stops and names them by id and public
id, soft-deleted accounts included. Give every account but one in each group another email
address, then run `externa:upgrade` again. No account is merged or deleted for you. On MySQL
and MariaDB the same migration turns the users date columns from `TIMESTAMP` into `DATETIME`;
the values the app reads do not change.

## 1.5.1

Do not run `migrate:rollback` through the `owner_id` API-key migration: it refuses and would
erase every recorded API key owner. Restore a pre-upgrade backup instead.
