# Deploy, upgrade and rollback

Commands in order, and what success looks like after each one (fleet convention F30).

## Deploy or upgrade

Upgrading to 1.6.0 goes through 1.5.11 or a later 1.5 patch: deploy it, restart every web and queue process, check `php artisan config:show hashing` (`driver` bcrypt, `rehash_on_login` false; it reads bcrypt and Argon2id hashes and never rewrites one), and deploy 1.6.0 only after every older process has stopped. See [UPGRADING.md](../../UPGRADING.md#password-policy-and-argon2id).

1. Back up first (`backup.md`): the database and `.env`.

   The daily activity log purge (03:00 UTC) permanently removes the IP address, user agent and sign-in identifier from kept entries older than both the maximum age and 730 days. To keep them, set `AUDIT_KEEP_VISITOR_DETAILS=true` in the environment before the deployment. Older versions ignore it, so you can set it early. [Activity log](../activity-log.md#visitor-details-of-old-entries)
2. Stop serving requests: run `php artisan down`, or stop the web server and the queue workers. With Docker, stop the old app and worker containers. A new release can need its new tables from the first request ([1.6.0 does](../../UPGRADING.md#migrate-before-160-serves-requests)); step 4 ends maintenance mode.
3. Put the new release in place (`git checkout vX.Y.Z` or the new image) and install its dependencies (`composer install --no-dev --optimize-autoloader`).
4. Run the upgrade command: `php artisan externa:upgrade --force` (migrations, package checks, queue restart). Success is a **zero exit status** (product output varies, for example "Automated subset done"). The upgrade **clears** any on-disk config cache, runs against this release's files, then restarts the queue — it does **not** run `config:cache`.
5. Rebuild the configuration cache in the **deploy pipeline** (not in upgrade), only when the cache build will select the same dotenv files as production boots:
    - Set `APP_ENV` in the **real process environment** (platform / host env vars — the way Laravel Cloud injects them), not only as a key inside `.env`. A value that exists only in `.env` can make `php artisan config:cache` load `.env.production` (or another `.env.{name}`) and bake the wrong database target into the cache.
    - Use the same exported `APP_ENV` (or explicit `--env=`) for build, `config:cache` / `optimize`, and runtime.
    - After caching, verify the effective target (`php artisan about`, or `php artisan env` / a config value you know differs per environment) before treating the deploy as successful.
    - If you cannot keep those inputs identical, **leave the deployment uncached** (`config:clear` / no `config:cache`) rather than shipping a wrong cache.
      Laravel Cloud does not persist deploy-time cache writes into the running app, so the build must still produce the cache that will ship when you do cache. If Artisan fails to boot on a stale cache before upgrade runs, **prefer deleting** `bootstrap/cache/config.php` (or `clear-config-cache.php`) and retry. `APP_CONFIG_CACHE` pointing at a non-existent path is only a temporary bypass: clear or rebuild the real cache path before normal service.
6. Check `GET /health/ready` (`200`), then sign in and open one collection.

When `QUEUE_CONNECTION=database` or `CACHE_STORE=database` on MySQL, a `queue:work` daemon keeps polling through a short disconnect. If maintenance status is unreadable it waits before reserving work, keeps the last readable restart signal, and backs off. After eight failed iterations it exits with an error so the supervisor can replace the process. Schema errors still surface. Delivery is at-least-once: a job reserved when MySQL drops is not acknowledged until it finishes, so `retry_after` can make another worker run it again. A SIGTERM that arrives while `getNextJob` is reading the queue-pause cache can still reserve one job; that matches stock Laravel, which checks `shouldQuit` after the job. Horizon on Redis is unchanged. The worker `--timeout` is only the default deadline: a job class `$timeout` wins, so `ImportCollectionJob`, `ConvertCollectionFieldJob` and `EmptyFilesTrashJob` may run for 600 seconds even when Docker passes `--timeout=90`. Keep `retry_after` above both the worker timeout and the longest job timeout that worker will run, otherwise the reservation expires while the job is still running and another worker can start it again. The Docker `queue` role runs `php artisan queue:work --sleep=1 --tries=3 --timeout=90`; `DB_QUEUE_RETRY_AFTER`, `REDIS_QUEUE_RETRY_AFTER` and `BEANSTALKD_QUEUE_RETRY_AFTER` default to 660, above every job. Self-hosted installs that already set those variables keep their values: raise them above 600 seconds. A job whose worker is killed starts again after that time. Emptying a large trash runs in several jobs of up to about 8 minutes each. On Laravel Cloud with Redis, configure a Custom worker with `php artisan horizon`. On Laravel Cloud with the database queue, keep `DB_QUEUE_RETRY_AFTER` unset or above 600 and configure a Custom worker with `php artisan queue:work database --sleep=1 --tries=3 --timeout=90`. For a disposable beta database reset, stop the queue workers and the scheduler first, then start them again after upgrade and `/health/ready`.

For a self-hosted production deployment behind a reverse proxy, keep the app
port private and set `TRUSTED_PROXIES` to the comma-separated IP addresses or
CIDRs dedicated to your proxies, as the app sees them. A proxy on the same host
is `127.0.0.1`. A proxy in another Docker container connects from its address
on the shared network, and a proxy on the Docker host usually reaches a
container from the bridge gateway (often `172.17.0.1`).

Externa refuses to boot when `TRUSTED_PROXIES` holds a catch-all entry
(`*`, `**`, `0.0.0.0/0` or `::/0`): with one, any client that reaches the app
port could forge its IP address, scheme and host. Keep the app port private and
have the edge proxy replace client-supplied forwarding headers with its own.
On Laravel Cloud leave `TRUSTED_PROXIES` empty. When the app is served directly,
without a proxy, leave it empty too.

Run `php artisan externa:check-trusted-proxies` before upgrading to confirm the
list. The Docker app runs this check on startup. See the [1.5.x upgrade
checklist](../../UPGRADING.md#reverse-proxy-trust-on-15x-docker-installations)
for how to check the published app port.

Externa does not force `https` on the links it generates, also in production: the Docker quick start runs in production mode at `http://localhost:8080`, and forced `https` links would break it. This is a permanent exception to the fleet rule F25 (`qiick-standards.json`). For a public installation, set `APP_URL` to the `https://` address and `TRUSTED_PROXIES` as above: requests get `https` links through the trusted proxy, and mails and jobs from the queue get them from `APP_URL`.

For a first deployment with an empty users table, run `php artisan externa:setup-link` after
migrating, then open the printed link in the browser. See [First-run setup](../installation.md).

## Rollback

- **Code only** (the new release broke something, its migrations were expand-only, F21): put the previous release back, `composer install --no-dev`, `php artisan optimize:clear`, `php artisan queue:restart`. The schema stays; the previous release works with it. After a rollback from 1.6.0, read [the activity log note](../../UPGRADING.md#activity-log-retention-and-audit-schema).
- **Code and data** (a migration damaged data, or the release contracted a column): put the app in maintenance mode (`php artisan down`), restore the backup taken in step 1 (`backup.md`), put the previous release back, `php artisan up`.

**From 1.6.0, roll back to 1.5.11 or a later 1.5 patch only.** 1.5.10 and older cannot verify the Argon2id hashes 1.6.0 writes (Laravel's default makes the bcrypt hasher throw on them), so those users would be locked out. While 1.5 and 1.6.0 run side by side, pause password writes (see UPGRADING.md).

Write down what happened in `incident.md`.
