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
and trimmed and makes it unique case-insensitively. Before it changes anything, it can stop
the upgrade in two expected ways; no email is changed and no account is merged or deleted:

- **"N email address(es) belong to more than one account …"** lists accounts, soft-deleted
  ones included, whose addresses become equal once case and surrounding spaces are ignored
  (on MySQL and MariaDB also accents, through the `_ci` collation). The message names them
  by id and public id only. Look them up privately on the database, for example
  `SELECT id, public_id, email, deleted_at FROM users WHERE id IN (…);`, give every account
  but one in each group another address (`UPDATE users SET email = … WHERE id = …;` works for
  a soft-deleted one), then run `externa:upgrade` again.
- **"users.email uses the case-sensitive collation …"** (MySQL and MariaDB with a `_bin` or
  `_cs` `DB_COLLATION`): change the column to a case-insensitive collation such as
  `utf8mb4_unicode_ci`, after resolving any accounts that would then collide, and run the
  upgrade again.

Any other database error during this migration is an infrastructure failure: the email
rewrite runs in one transaction, so nothing was changed; fix the cause and run it again.
Password reset links sent before the upgrade to an address that was rewritten stop working;
the person requests a new one. The users date columns stay `TIMESTAMP` on MySQL and MariaDB
for now (declared C79 divergence).

## 1.5.1

Do not run `migrate:rollback` through the `owner_id` API-key migration: it refuses and would
erase every recorded API key owner. Restore a pre-upgrade backup instead.
