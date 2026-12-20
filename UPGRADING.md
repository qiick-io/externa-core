# Upgrading Externa Core

Operator notes that do not belong in the Keep a Changelog file. Each release that needs an
extra warning gets a short section here; the full upgrade steps stay in `CHANGELOG.md`.

## 1.5.11

1.5.11 is the required step before 1.6.0. Externa 1.6.0 hashes passwords with Argon2id, and a
release before 1.5.11 cannot read those hashes: Laravel's default makes the bcrypt hasher throw
on them, so those users could not sign in.

- **What changes.** `config/hashing.php` keeps writing bcrypt, turns off `bcrypt.verify` so the
  hasher also verifies Argon2id hashes, and turns off rehashing at sign-in. A sign-in never
  rewrites a hash, so an Argon2id hash written by 1.6.0 stays Argon2id on 1.5.11. No schema change.
  Do not set `HASH_DRIVER` or `HASH_VERIFY`; this release ignores them.
- **Required path.** 1.5.x, then 1.5.11, then 1.6.0. A release older than 1.5.11 must never run
  next to 1.6.0, and a rollback from 1.6.0 goes to 1.5.11 and no further.
- **Cut over every process before 1.6.0.** After deploying 1.5.11, rebuild the configuration
  cache (`php artisan config:cache`, or your pipeline's `optimize` step) and check it with
  `php artisan config:show hashing`: `driver` is `bcrypt`, `bcrypt.verify` is `false` and
  `rehash_on_login` is `false`. Restart every web and queue process: PHP-FPM or the web
  container, `php artisan octane:reload` under Octane, `php artisan horizon:terminate` under
  Horizon and `php artisan queue:restart` for plain workers. Then upgrade to 1.6.0 only after
  every older process has stopped.
- **Password writes during an overlap.** While 1.5.11 and 1.6.0 serve traffic side by side,
  pause every password write (registration, first-run setup, Forgot password resets, password
  changes, administrator user create and edit). A password written then is bcrypt or Argon2id
  depending on which process served it. Alternatively stop every process of one release before
  any process of the other serves traffic.
- **Passwords of 72 bytes or more.** bcrypt keeps only the first 72 bytes. 1.6.0 refuses an old
  bcrypt hash of such a password, and those users reset it with Forgot password. Check that
  `/forgot-password` is reachable and that the application can send mail before you upgrade.

## 1.5.1

Do not run `migrate:rollback` through the `owner_id` API-key migration: it refuses and would
erase every recorded API key owner. Restore a pre-upgrade backup instead.
