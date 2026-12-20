# Deploy, upgrade and rollback

Commands in order, and what success looks like after each one (fleet convention F30).

## Deploy or upgrade

Upgrading to 1.6.0 goes through 1.5.11: deploy 1.5.11, restart every web and queue process, check `php artisan config:show hashing` (`driver` bcrypt, `rehash_on_login` false; 1.5.11 reads bcrypt and Argon2id hashes and never rewrites one), and deploy 1.6.0 only after every older process has stopped. See [UPGRADING.md](../../UPGRADING.md#password-policy-and-argon2id-hashing).

1. Back up first (`backup.md`): the database and `.env`.
2. Put the new release in place (`git checkout vX.Y.Z` or the new image) and install its dependencies (`composer install --no-dev --optimize-autoloader`).
3. Run the upgrade command: `php artisan externa:upgrade --force` (migrations, package checks, queue restart). Success is a **zero exit status** (product output varies, for example "Automated subset done"). The upgrade **clears** any on-disk config cache, runs against this release's files, then restarts the queue — it does **not** run `config:cache`.
4. Rebuild the configuration cache in the **deploy pipeline** (not in upgrade), only when the cache build will select the same dotenv files as production boots:
    - Set `APP_ENV` in the **real process environment** (platform / host env vars — the way Laravel Cloud injects them), not only as a key inside `.env`. A value that exists only in `.env` can make `php artisan config:cache` load `.env.production` (or another `.env.{name}`) and bake the wrong database target into the cache.
    - Use the same exported `APP_ENV` (or explicit `--env=`) for build, `config:cache` / `optimize`, and runtime.
    - After caching, verify the effective target (`php artisan about`, or `php artisan env` / a config value you know differs per environment) before treating the deploy as successful.
    - If you cannot keep those inputs identical, **leave the deployment uncached** (`config:clear` / no `config:cache`) rather than shipping a wrong cache.
      Laravel Cloud does not persist deploy-time cache writes into the running app, so the build must still produce the cache that will ship when you do cache. If Artisan fails to boot on a stale cache before upgrade runs, **prefer deleting** `bootstrap/cache/config.php` (or `clear-config-cache.php`) and retry. `APP_CONFIG_CACHE` pointing at a non-existent path is only a temporary bypass: clear or rebuild the real cache path before normal service.
5. Check `GET /health/ready` (`200`), then sign in and open one collection.

For a self-hosted production deployment behind a reverse proxy, keep the app
port private and set `TRUSTED_PROXIES` to the proxy addresses or dedicated
proxy CIDRs. Run `php artisan externa:check-trusted-proxies` to check for
catch-all trust, including `/0` CIDRs. The Docker app runs this check on startup. See the [1.5.x
upgrade checklist](../../UPGRADING.md#reverse-proxy-trust-on-15x-docker-installations)
for how to check the published app port.

For a first deployment with an empty users table, run `php artisan externa:setup-link` after
migrating, then open the printed link in the browser. See [First-run setup](../installation.md).

## Rollback

- **Code only** (the new release broke something, its migrations were expand-only, F21): put the previous release back, `composer install --no-dev`, `php artisan optimize:clear`, `php artisan queue:restart`. The schema stays; the previous release works with it.
- **Code and data** (a migration damaged data, or the release contracted a column): put the app in maintenance mode (`php artisan down`), restore the backup taken in step 1 (`backup.md`), put the previous release back, `php artisan up`.

**From 1.6.0, roll back to 1.5.11 only.** 1.5.10 and older cannot verify the Argon2id hashes 1.6.0 writes (Laravel's default makes the bcrypt hasher throw on them), so those users would be locked out. While 1.5.11 and 1.6.0 run side by side, pause password writes (see UPGRADING.md).

Write down what happened in `incident.md`.
