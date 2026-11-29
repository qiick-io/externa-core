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

## 1.5.1

Do not run `migrate:rollback` through the `owner_id` API-key migration: it refuses and would
erase every recorded API key owner. Restore a pre-upgrade backup instead.
