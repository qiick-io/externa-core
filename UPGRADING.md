# Upgrading Externa Core

Operator notes that do not belong in the Keep a Changelog file. Each release that needs an
extra warning gets a short section here; the full upgrade steps stay in `CHANGELOG.md`.

## 1.6.0 (Unreleased)

### Collection and field creation limits

- Each installation can create up to 1,000 collections. The limit covers schema definitions across all organisations, including inactive and trashed collections. That is room for 100 projects with 10 collections each.
- Each collection can have up to 500 field definitions, including layout groups. That is 50 times the size of the largest bundled collection pack. Collection items do not count toward either limit.
- Creation in the UI, API-backed tools and imports fails with a validation message at the applicable limit. Existing collections and fields remain readable and editable. Existing trashed collections can still be restored. Creation becomes available again when the count falls below the limit.
- REST and GraphQL collection catalogs and MCP collection and schema reads continue to return all entries allowed by the caller's permissions, including existing catalogs and schemas above the new limits. REST collection detail continues to return all data fields in sort order.

### Paginated conversation history and bounded previews

- The Assistant conversation endpoint and initial page load include the latest 50 messages. Pass `messages_meta.older_cursor` as `before` to fetch the preceding window, or use **Load older** in the Assistant.
- The chat item picker pages individual matches across collections. Groups can continue on the next page. Pass `meta.next_cursor` to continue and use `meta.has_more` to check for another page. `meta.total_is_lower_bound` indicates that the total includes only matches seen so far and the next match.
- The item chat thread list can return a lower-bound total when there are more readable threads. Check `meta.total_is_lower_bound` before treating the total as exact.
- Field conversion shows up to 100 preview entries and prioritizes failures in the sample. `items_meta` gives the displayed and total row counts. A successful conversion still processes every item.

### Migrate before 1.6.0 serves requests

1.6.0 needs its new tables from the first request. If it runs on the 1.5 database, signed-in pages answer with a server error and new accounts cannot be created until the migrations have run. Nothing is lost.

- **Server without Docker.** Run `php artisan down`, or stop the web server and the queue workers, before you replace the code. Then install the dependencies and run `php artisan externa:upgrade --force`. It migrates and ends maintenance mode. If you stopped the services, start them after it.
- **Docker.** Migrate before you send traffic to the new containers. Stop the old app and worker containers, run `php artisan externa:upgrade --force` once in a container of the new image, then start the app and the workers. A container migrates when it starts only if `RUN_MIGRATIONS=true`, and workers in other containers do not always wait for it.
- **Rolling deployment.** Run the 1.6.0 migrations before the first 1.6.0 process receives requests or jobs.

### Trusted proxies: no catch-all

Externa now refuses to boot in every environment when `TRUSTED_PROXIES` holds `*`, `**`, `0.0.0.0/0`, `::/0` or equivalent ranges that trust forwarded headers from public connections. Every request and Artisan command fails with a message naming the entry when possible. Before you upgrade, replace a catch-all with the addresses of your reverse proxies as the app sees them (for example `127.0.0.1` for a proxy on the same host, or the Docker bridge gateway for a host proxy). Leave `TRUSTED_PROXIES` unset for a direct installation and on Laravel Cloud. See [Deploy](docs/runbooks/deploy.md) and [Reverse proxy trust on 1.5.x Docker installations](#reverse-proxy-trust-on-15x-docker-installations).

### Command names

Every Externa Artisan command is now named `externa:<verb>`. The released names stay as aliases until 2.0, so cron entries, scripts and runbooks keep working without a change. Switch them to the new names when convenient. The scheduler already uses the new names.

| Released name | New name |
| --- | --- |
| `ai:models` | `externa:list-ai-models` |
| `ai:prune-tool-audit` | `externa:prune-ai-tool-audit` |
| `ai:rotate-webhook-token` | `externa:rotate-ai-webhook-token` |
| `ai:scrub-tool-call-arguments` | `externa:scrub-ai-tool-call-arguments` |
| `ai:verify-chat-actions` | `externa:verify-ai-chat-actions` |
| `files:backfill-effective-access` | `externa:backfill-file-effective-access` |
| `settings:backfill-scope-ref` | `externa:backfill-settings-scope-ref` |
| `users:backfill-public-id` | `externa:backfill-user-public-id` |
| `mcp-oauth:check` | `externa:check-mcp-oauth` |
| `ai:cleanup-attachments` | `externa:cleanup-ai-chat-attachments` |
| `chat:cleanup-attachments` | `externa:cleanup-chat-attachments` |
| `files:cleanup-zips` | `externa:cleanup-expired-file-zips` |
| `files:cleanup-uploads` | `externa:cleanup-stale-file-uploads` |
| `chat:export-direct` | `externa:export-direct-chats` |
| `git-export:sync` | `externa:sync-git-export` |
| `oidc:import-legacy-subjects` | `externa:import-legacy-oidc-subjects` |
| `mcp:prune-unused-oauth-clients` | `externa:prune-unused-oauth-clients` |
| `collections:migrate-form-layout-to-groups` | `externa:migrate-form-layout-to-groups` |
| `files:migrate-private-disk` | `externa:migrate-private-files-disk` |
| `api-keys:notify-expiring` | `externa:notify-expiring-api-keys` |
| `collections:process-schedules` | `externa:process-collection-item-schedules` |
| `collections:prune-revisions` | `externa:prune-collection-item-revisions` |
| `ai:repair-sync-source` | `externa:repair-ai-sync-source` |
| `ai:run-sync-sources` | `externa:run-ai-sync-sources` |
| `permissions:sync` | `externa:sync-permissions` |

These commands that delete data have a new `--dry-run` option, which counts what a run would remove and changes nothing: `externa:prune-ai-tool-audit`, `externa:cleanup-ai-chat-attachments`, `externa:cleanup-chat-attachments`, `externa:cleanup-expired-file-zips`, `externa:cleanup-stale-file-uploads`, `externa:prune-collection-item-revisions`, `externa:process-collection-item-schedules` and `externa:sync-permissions` (with `--prune`, it also counts the stale permissions).

### Assistant approval for user, group and role changes

If you enabled destructive assistant tools, confirm your identity when you approve a user, group or role change in chat. You can still reject the proposed change from the conversation.

### CSV exports (GHSA-w464-5xjw-gqcv)

The exports of the activity log and of collection items change in three ways, as in 1.5.18:

- A value that starts with `=`, `+`, `-`, `@`, a tab or a line break, also after spaces, gets an apostrophe in front, so a spreadsheet shows it as text. Plain numbers such as `-5` stay as they are.
- Inside a value, an apostrophe also follows a semicolon, tab or line break that comes before one of these signs: `a;=1` becomes `a;'=1`, and a text with the lines `- one` and `- two` gets an apostrophe before each hyphen. Excel splits the file on semicolons in Italian, German and many other languages, and would start a new cell there.
- Every value is in double quotes, and the files follow RFC 4180: a double quote is always written twice and the backslash has no special meaning. A script that reads them must not set an escape character. In PHP, call `fgetcsv($stream, escape: '')`.

The spreadsheet import of the assistant reads files the same way and removes those apostrophes, so an exported file imports with its original values. A CSV file exported before this version can hold a backslash before a double quote: export it again before you import it.

Do not open an older activity log export in a spreadsheet; export it again. If a program needs the exact values, use the JSON export.

The files stay separated by commas. If your spreadsheet shows a whole row in one cell, import the file and choose the comma as separator (in Excel: **Data → From Text/CSV**).

**Tables in the assistant.** An answer with a table no longer has the buttons that copy or download it. They come from a library that writes CSV and TSV without this protection. The collection export gives the same rows in a safe file.

### API keys after account recovery

Account recovery ends previous browser sessions, disconnects OAuth apps, and revokes personal API keys. This includes recovery-code sign-in, every emailed password reset, administrator-set passwords, operator recovery, and automatic SSO linking that retires passkeys from before password recovery. Reissue revoked personal keys and update the integrations that used them.

Removing a passkey from your own account also disconnects your OAuth apps. Authorize the apps again to reconnect them. Your API keys and browser sessions stay active after ordinary passkey removal.

The upgrade adds a nullable `revoked_by` column to API keys and OAuth grants. New revocations record the acting user's ID when available, and unattended commands appear as system activity in the audit log. Existing rows keep their revocation dates and have no new actor assigned.

Externa 1.4 assigned earlier shared keys to a human owner without recording which assignments came from the backfill. The upgrade records the active human-owned `ek_` keys that exist at migration time. Pause key writes while the migration captures that snapshot. While the ownership review is pending, recovery defers only those keys that still use their recorded secret and logs a warning when it defers any. Newly issued or rotated keys are revoked on recovery even when the public prefix still starts with `ek_`. Existing ownerless keys and keys bound to service principals are outside the recovery sweep.

1. Run `php artisan externa:review-legacy-api-keys --dry-run` after the upgrade. Check the listed UUIDs, public prefixes, owners, creators and dates against your integration records or pre-backfill backups.
2. Confirm shared use for each selected key. Run `php artisan externa:review-legacy-api-keys --confirm --operator="operator and evidence reference" --shared=<uuid>` with one `--shared` per confirmed key. Omit `--shared` if there are no shared keys. Leave the review pending while any candidate still needs investigation.
3. Confirmation preserves the selected keys and binds them to service principals under their existing verified owners. Service keys are for REST integrations. Move any MCP use of selected keys to OAuth before confirmation. The command refuses to convert MCP-only keys. After confirmation, recovery revokes all keys that still have a human owner, including the remaining `ek_` keys.

### SSO recovery after an account email change

Verify the changed mailbox separately before requesting a password reset. Verification clears earlier passkeys, TOTP secrets and recovery codes. In SSO-only mode, signed email verification keeps the established TOTP of the last password-capable break-glass super-admin. A subsequent password reset preserves enrolled sign-in factors. A deployment administrator can relink a verified account to SSO.

Relink after proving the mailbox through **Account Settings → Security → Link SSO** while signed in with another factor. A deployment administrator relinks an SSO-only account from the configured provider using `php artisan externa:relink-sso`. See [OIDC administration](docs/oidc.md#relinking-an-account-after-its-email-changes).

### Activity log retention and audit schema

Externa now writes the activity log through `qiick/laravel-audit`. `php artisan externa:upgrade` keeps every existing entry and adds the new columns and indexes. [Activity log](docs/activity-log.md) describes the settings, the purge and legal holds.

**What users and operators will notice**

- **Production does not start with the activity log off or buffered.** Remove `ACTIVITYLOG_ENABLED=false` and `ACTIVITYLOG_BUFFER_ENABLED=true` from the environment before the upgrade.
- **AI tool entries are kept for at least 365 days instead of 90.** `AI_TOOLS_AUDIT_RETENTION_DAYS` now applies only to resolved approvals.
- **Account erasure keeps the internal account ID** in the activity log as audit evidence, and replaces personal values with `erased`. 1.5 left these entries unchanged; development builds of 1.6.0 cleared the ID.
- **Some property names of activity entries changed.** Update reports and scripts that read them. Existing entries keep the old names.

| Entries | Before | From 1.6.0 |
| --- | --- | --- |
| AI tool calls | `api_key_id`: internal number of the key that authorised the call | `authorising_key_id`: its public UUID |
| Every entry written through an API key or OAuth connection | – | `api_key_id`: public UUID of the key of the request |
| MCP client authorised or revoked, OAuth client blocked (development builds of 1.6.0 only) | `oauth_client_id` | `client_id` |
| Failed sign-ins | `identifier`: the typed email or username | `identifier_hash`: a keyed hash of it |
| API key and grant imports (development builds of 1.6.0 only) | `api_key_public_id` | `key_public_id` |
| Entries written outside an HTTP request | `ip` and `user_agent` | neither |

- **More entries are kept.** The purge keeps the newest 10,000 entries of each log even past 365 days, and the `auth`, `security`, `access` and `api-keys` logs for at least 730 days. To delete by age only, set **Latest entries kept per log** to 0 in **Settings → General → Activity log retention**.
- **Old entries lose their visitor details, and this cannot be undone.** Entries that **Latest entries kept per log** keeps lose the IP address, user agent and sign-in identifier once older than both the maximum age and 730 days. The first daily purge after the upgrade (03:00 UTC) already does it. Entries under a legal hold are not touched. To keep the details, set `AUDIT_KEEP_VISITOR_DETAILS=true` in the environment before you upgrade (with Docker, in the `.env` of the Compose file). Only a database backup from before that purge brings them back.
- **Entries cannot be edited.** `php artisan audit:verify` reports a row changed by hand. Custom code must not update or delete `activity_log` rows, and must use `App\Models\Activity` instead of Spatie's model.
- **Export.** An activity log export no longer contains its own `activity_exported` entry.

- **Failed sign-ins and account erasure.** Anonymous failed sign-ins carry a typed email or username in older entries and a keyed hash in new ones. These entries have no account reference and stay in the log until the [retention purge](docs/activity-log.md#retention).
- **Dates of email and username.** Two new columns, `users.email_set_at` and `users.username_set_at`, record since when each account has its current values. The database sets them, also for 1.5 processes. The personal data export lists failed sign-ins only after these dates. The database user needs the right to create triggers on `users`: the `TRIGGER` privilege on MySQL and MariaDB, with binary logging also `log_bin_trust_function_creators=1`, and on PostgreSQL also `CREATE` on the schema. Without it the upgrade continues with a warning and exports leave out all failed sign-ins. Grant the right and run `php artisan externa:upgrade` again. An interrupted installation is completed in the same way.

**Before the upgrade**

- **Cache store.** The purge requires a cache store with shared locks. Set `CACHE_STORE` to `redis` or `database`, with the same backend and `CACHE_PREFIX` on every server. With `array`, `null` or an unreachable store, `externa:upgrade` stops before the first migration.
- **Large logs.** The migration adds 24 columns and 24 indexes and fills four columns of every entry, in short steps that commit on their own. Each step waits at most 30 seconds for its lock on PostgreSQL, MySQL and MariaDB, then stops; run the upgrade again to continue.
    - **PostgreSQL:** one step rewrites the table for a generated column and blocks reads and writes of the log meanwhile, about 1.4 seconds for 500,000 entries in our rehearsal. The indexes are built concurrently. Without maintenance mode, a process that stays connected can get one `cached plan must not change result type` error.
    - **MySQL and MariaDB:** reads and writes continue, except in the last step. It widens `description` and copies the table, so every request that logs an event waits until it ends: 85 seconds on MySQL and 46 on MariaDB for 1.9 million entries in our rehearsal. Run the upgrade in a quiet period if the log is large.
    - **SQLite:** other processes can read, but a write can wait for the whole migration, about 6 seconds for 500,000 entries.
    - The first hourly `audit:seal` then writes to every entry once. Check the free disk space of the database first.
- **SQLite.** The time limits of the daily purge are best effort. While another process keeps the database busy, the scheduled purge can take up to about 130 seconds longer to start and 10 seconds longer to end than its 30 seconds. See [Activity log](docs/activity-log.md#sqlite).

**Rolling back to 1.5.** The added columns stay and 1.5 works with them: its new entries join the hash chain after the next upgrade. The 1.5 scheduler deletes every entry older than 365 days and AI tool entries after 90 days. It ignores legal holds and the 730 days of the security logs, and `audit:verify` later reports the missing AI entries. If that matters, do not run the 1.5 scheduler.

### Audit erasures from earlier builds

`qiick/laravel-audit` 1.0.0-rc.12 redacts more secret field names in new activity entries, including custom collection field names such as `license_key` and `tot_price`. Item values and existing log entries keep their stored values. Rotate any credentials you find in old entries.

If you erased people with an earlier audit build, use the [audit upgrade query](https://github.com/qiick-io/laravel-audit/blob/v1.0.0-rc.12/UPGRADING.md#find-erased-entries-that-php-cannot-decode) to find erased rows that still contain JSON PHP cannot decode. For each match from a completed account erasure, repeat the audit erasure with the original identifiers. Matches from retention pruning alone need no action. Externa's account erasure already supplies the person's API key UUIDs to `AuditEraser`, so the package's separate batched API key replay applies only to custom callers of `ActivityAnonymiser::anonymiseBatch()`.

### Account deletion and API clients

Deleting your own account is permanent. Instance administrators can resume an interrupted erasure with `php artisan externa:resume-erasure <case>` using the case ID shown by Externa. Shared chat threads and other participants' messages remain available.

Send at most five GraphQL mutations per request, including requests that use aliases or batches. File attachment uploads now use their dedicated upload flows.

Production application pages use a per-request nonce for inline scripts. If you supply a custom `SECURITY_CSP`, review the policy against the scripts your deployment loads.

### Outbound webhook signatures

Externa adds the Standard Webhooks headers `webhook-id`, `webhook-timestamp` and `webhook-signature` to outbound events. Existing URLs, stored secrets, JSON bodies and legacy headers work through the 1.6 series. Restart the queue workers with the upgrade so they all send the new headers.

`X-Externa-Signature` is deprecated in 1.6.0 and will be removed in 1.7.0. Move receivers to Standard Webhooks verification during the 1.6 series. The [webhook guide](docs/webhooks.md) covers verification, deriving a Standard Webhooks key from an existing secret, and rotating to a random `whsec_` secret with a 24-hour overlap.

Retry intervals now extend over about 76 hours for new deliveries. Externa pauses the webhook on HTTP 410 or after a sustained run of failed responses. Check the delivery log in **Settings → Integrations**. Update the webhook URL or signing secret to resume.

Existing HTTP receiver URLs still work in 1.6.x and produce a deprecation warning in the application log. Move receivers to HTTPS before a later major release makes it mandatory. Set `WEBHOOKS_HTTPS_ONLY=true` to enforce HTTPS when you are ready.

Externa 1.6.0 uses `qiick/laravel-outbound` 1.0.0-rc.8. It requires PHP 8.4 or newer for web, CLI and queue workers, accepts visible ASCII webhook IDs without spaces or dots, and uses the receiver's `Retry-After` when scheduling eligible retries. Externa's existing event IDs satisfy the ASCII requirement. Externa explicitly controls HTTPS policy and the private-host opt-in (`WEBHOOKS_HTTPS_ONLY`, `WEBHOOKS_ALLOW_PRIVATE_HOSTS`) and retains its own HKDF conversion for legacy text and hex secrets.

Externa stores its webhook secrets in project settings and sends deliveries through its own queue job. Every `externa:upgrade` requires a database or Redis cache for the Outbound replay-protection check. On 1.5.x installations with `CACHE_STORE=file` or a custom cache store that uses the file driver, switch to `CACHE_STORE=database` or `CACHE_STORE=redis` in your deployment configuration before upgrading. The 1.5.x installer’s minimal stack uses the database store, and the shipped Compose configurations use Redis.

If you use `APP_MAINTENANCE_DRIVER=cache`, the upgrade preserves its maintenance flag by skipping the general cache flush. Run `php artisan cache:clear` after the app is back up.

If your custom integration has rows in the package's webhook tables from rc.5 or earlier, convert them once during the rc.6 upgrade:

1. Stop web traffic and all queue, scheduler and delivery workers. Back up the database and keep `APP_KEY` available for restores.
2. Deploy the new code and dependencies with workers still stopped. Run `php artisan down`, then `php artisan externa:upgrade --force --reencrypt-legacy-outbound`. Leave `OUTBOUND_ACCEPT_LEGACY_ENCRYPTION` unset.
3. Wait for a zero exit status. Externa commits the conversion and its completion marker together only when `outbound:check` passes with legacy reads disabled. If conversion or verification fails, the transaction restores the previous rows. Fix the reported problem while the app stays down, then retry. For suspected tampering, follow the package's procedure for replacing affected configuration and deliveries.
4. Rebuild the deployment caches, run `php artisan up` and restart the workers. Use the ordinary `externa:upgrade` on future deploys. After the first successful conversion, later upgrades refuse legacy rows even if the option is supplied again.

After a successful conversion, rolling back to rc.5 or earlier requires restoring the pre-conversion database backup and its `APP_KEY` before starting old code or workers. See the [package upgrade notes](https://github.com/qiick-io/laravel-outbound/blob/v1.0.0-rc.6/UPGRADING.md#to-100-rc6) and [GHSA-rhg7-5ff2-679h](https://github.com/qiick-io/laravel-outbound/security/advisories/GHSA-rhg7-5ff2-679h).

With production Compose, block web traffic and stop the worker services with `docker compose -f compose.prod.yaml stop horizon scheduler pulse`. Start the `app` service on the new image while leaving the workers stopped. Run the Artisan commands in that service, for example `docker compose -f compose.prod.yaml exec app php artisan externa:upgrade --force`. After a successful upgrade, restart `app` to rebuild its caches and bring the stopped services back up. Custom integrations follow the one-time maintenance procedure above and run `php artisan up` in `app` before restarting their workers.

### Outbound and access security releases (GHSA-m74w-v24f-9vjr, GHSA-7rvv-w5rp-w6m2)

The security changes shipped in `qiick/laravel-outbound` 1.0.0-rc.7 and `qiick/laravel-access` 1.0.0-rc.10. `externa:upgrade` runs one additive package migration that creates `webhook_encryption_conversions`. On an installation without legacy webhook rows it records the conversion as complete, after which legacy values are refused for good. Installations with legacy rows follow the one-time conversion above; Externa's own completion marker keeps working alongside the package record.

The package's own delivery workers and outbound calls with a total deadline now resolve DNS in a PHP CLI helper, so custom integrations that use them need `proc_open` enabled and a PHP CLI on the `PATH`. The Docker images ship both. Externa's own webhook job does not use the helper. Endpoint `timeout_seconds` and `max_concurrency` are no longer mass assignable: set them explicitly in trusted code.

`config/permission.php` must keep `teams` as a boolean. Run `php artisan access:check` and `php artisan outbound:check` after the upgrade. See the [access](https://github.com/qiick-io/laravel-access/blob/v1.0.0-rc.10/UPGRADING.md#from-100-rc9-to-100-rc10) and [outbound](https://github.com/qiick-io/laravel-outbound/blob/v1.0.0-rc.7/UPGRADING.md#to-100-rc7) upgrade notes.

### Access, OIDC and Outbound package updates

Externa 1.6.0 uses `qiick/laravel-access` 1.0.0-rc.15, `qiick/laravel-oidc` 1.0.0-rc.14 and `qiick/laravel-outbound` 1.0.0-rc.9. The database upgrade steps above also cover these versions: Outbound adds the `webhook_worker_time` table, which `externa:upgrade` creates. Run `php artisan access:check` and `php artisan outbound:check` after upgrading, and `php artisan oidc:check` if you use SSO. If an APM agent, Telescope or a debug bar records outgoing HTTP requests, exclude the identity provider host or redact headers and bodies: the token and userinfo calls carry the client secret and the tokens. See the [Access upgrade notes](https://github.com/qiick-io/laravel-access/blob/v1.0.0-rc.15/UPGRADING.md), [OIDC upgrade notes](https://github.com/qiick-io/laravel-oidc/blob/v1.0.0-rc.14/UPGRADING.md) and [Outbound upgrade notes](https://github.com/qiick-io/laravel-outbound/blob/v1.0.0-rc.9/UPGRADING.md#to-100-rc9).

- **Initial administrator seeding.** The optional seeder warns and skips when a super-admin assignment already exists, including an assignment held by an inactive or soft-deleted account. Use the existing administrator workflow to manage subsequent accounts.
- **First-time SSO sign-in.** Email auto-linking and just-in-time provisioning require an ASCII mailbox name, the part of the address before `@`. Have your identity provider supply a verified email with an ASCII mailbox name for users who rely on either flow. Internationalised domains remain supported. Existing accounts linked by issuer and subject can continue to sign in.
- **Back-channel logout after signing-key rotation.** When discovery is cached, a valid logout can refresh signing keys after its sender reaches the rejection limit, subject to the shared JWKS cooldown. Keep `oidc.cache.jwks_refetch_cooldown_seconds` above zero. The default is 30 seconds. With a zero cooldown, over-budget senders can use cached keys only. Behind a reverse proxy or load balancer, set `TRUSTED_PROXIES` to the addresses or ranges of the proxies you actually use and have the edge replace incoming forwarding headers. Laravel's `TrustProxies` uses that configuration so the rejection limit applies to each sender's IP. See the [OIDC back-channel logout guide](https://github.com/qiick-io/laravel-oidc/blob/v1.0.0-rc.12/README.md#back-channel-logout).

### Audit chain evidence (GHSA-c6mc-4387-6jgj)

Externa 1.6.0 uses `qiick/laravel-audit` 1.0.0-rc.17. `externa:upgrade` runs one additive migration: it adds `retention_digest` to `activity_log`, creates `audit_chain_evidence` and signs the retention date of existing sealed entries without changing their hashes. Its backfill of digests and evidence rows runs in one transaction, so a failed backfill leaves no evidence behind. On MySQL and MariaDB the schema changes commit on their own: after a failed run the new column and table stay in place, empty, and the next upgrade reuses them. If the backfill committed but the upgrade stopped before recording the migration, the next upgrade checks the existing evidence like `audit:verify` and completes without changes. If that check fails, the migration stops: run `php artisan audit:verify --json` and investigate before you upgrade again. Stop the scheduler and queue workers during the upgrade, keep the `APP_KEY` (or `AUDIT_CHAIN_KEY`) that signed retained entries available, and add `audit_chain_evidence` to backups.

`externa:upgrade` then runs `audit:verify`. A break, such as an entry changed after sealing, stops the upgrade with the application still down. Investigate it with `php artisan audit:verify --json` before you bring the application up.

If the activity log was purged before this release, the purge left gaps without retention receipts, and the upgrade cannot tell them from deleted entries. The upgrade finishes and prints a review step for each chain, with the gap's seal positions and a ready-made acknowledgement command. Until the review is done, `audit:verify` exits 1 and the daily purge skips those chains and records a failed run. To complete it:

1. Run `php artisan audit:verify --json` and note the ranges under `reviews`.
2. Compare each range with the backups, exports or purge records from before the upgrade.
3. Record the review once per chain. Start from the command the upgrade printed, which already has the organisation UUID and the first positions. Write your reason between the empty quotes and replace `<your user id>` with your own user id. The call refuses an empty reason, and the placeholder does not run:

   ```bash
   php artisan tinker --execute "Qiick\Audit\Audit::acknowledgeHistoricalGaps('<organisation UUID>', [<first positions>], '', App\Models\User::findOrFail(<your user id>));"
   ```

4. Run `php artisan audit:verify --json` again. It should list no `reviews` and no `breaks`.

The activity log of 1.5.x has no chain evidence yet, so the first signature of each chain is recorded as an initialisation that awaits review. It is recorded by the migration for entries already sealed, or by the first hourly `audit:seal` after the upgrade for entries older than 65 minutes. While one awaits review and nothing else fails, `audit:verify` exits 2 with a warning and the purge skips that chain. When the upgrade sees one, it finishes and prints a review step with a ready-made acknowledgement command. Monitoring that treats every non-zero exit of `audit:verify` the same way reports this state as a failure until the review is done. Within a day of the upgrade:

1. Run `php artisan audit:verify --json` and note each entry under `initialisations` with `"is_acknowledged": false`, with its organisation UUID, `sequence` and `created_at`.
2. Acknowledge only initialisations dated at this upgrade or at the first `audit:seal` after it. Any other one means a chain was signed again: treat it as an incident, compare the chain with protected backups or exports, and check the deploy log and the `migrations` table before acknowledging it.
3. Compare each chain with the backups or exports from before the upgrade, then record the review once per initialisation. Write your reason between the empty quotes and replace `<your user id>` with your own user id:

   ```bash
   php artisan tinker --execute "Qiick\Audit\Audit::acknowledgeChainInitialisation('<organisation UUID>', <sequence>, '', App\Models\User::findOrFail(<your user id>));"
   ```

4. Run `php artisan audit:verify --json` again. It should exit 0 and list no unacknowledged `initialisations`.

Legal holds now go through `Audit::placeLegalHold()`: a `retain_until` written with SQL fails verification. Breaks recorded during the upgrade are described in [Activity log](docs/activity-log.md#hash-chain).

### Email verification

Existing accounts keep access through their current sign-in methods, even if mail delivery is unavailable. Historical email timestamps and administrator provisioning do not establish ownership for automatic SSO linking or password recovery. Existing SSO links remain valid. Newly created accounts must verify their mailbox before using Externa. Configure transactional email before opening registration.

Expect this read-only query to list nearly all accounts immediately after an upgrade from 1.5.x, including accounts verified using a 1.5.24 link. The migration leaves the new mailbox ownership timestamp empty for existing accounts. They can still use their current sign-in methods, and emailed password recovery becomes available once they verify their mailbox in 1.6.

```sql
SELECT id, email, is_active FROM users
WHERE deleted_at IS NULL
  AND (email_verified_at IS NULL OR email_ownership_verified_at IS NULL);
```

Restart all queue workers when you deploy to pick up the verified-address check and mailbox notifications.

A user can sign in locally and request a verification link from their profile. If they cannot sign in to a local account, an administrator can confirm their identity through an independent channel and set a temporary password in **Users**. If SSO-only mode blocks local sign-in and the account has no existing SSO link, an instance super-admin can temporarily allow local sign-in or a server operator can run `php artisan externa:verify-user-email user@example.com` after independently confirming mailbox control. The recovery command clears the account’s earlier passkeys, authenticator enrollment, and recovery codes, and revokes access as described in [API keys after account recovery](#api-keys-after-account-recovery). Keep another break-glass sign-in available before using it on the only break-glass super-admin.

Verify your mailbox before enrolling a passkey or an authenticator app. Verifying a mailbox revokes earlier browser sessions and unproven passkeys. An emailed reset requires a verified address and preserves enrolled sign-in factors. Every emailed password reset revokes access as described in [API keys after account recovery](#api-keys-after-account-recovery). A first automatic SSO link without a prior ownership-proven reset also removes API and MCP credentials. The first automatic link withdraws any password that did not come from an emailed reset and retires passkeys that predate recovery of an unproven password. Outside SSO-only mode this can leave a TOTP-only super-admin without a local password. Verify that a super-admin can still sign in locally before you turn on SSO-only mode. The user can set a new local password through an emailed reset where local sign-in is allowed. See the [email verification guide](docs/email-verification.md).

### Browser sign-out and sensitive exports

Each individual or bulk browser sign-out and each activity log or personal data export requires its own identity confirmation. Signing out another browser invalidates the account's existing **Remember me** cookies on all browsers. The browser performing the sign-out stays signed in until its current session ends, then prompts for sign-in again.

Single sign-on logout visits `/auth/oidc/logout/prepare` and `/auth/oidc/logout/continue` on Externa to clear browser history before leaving for the provider. Allow both paths in any proxy or navigation policy that restricts the logout flow. The provider still returns to `/auth/oidc/logged-out`.

### SSO and outbound hosts

- **Rename `OIDC_ALLOW_PRIVATE_HOSTS` before you upgrade.** Remove the old variable because the OIDC package refuses it. If you need a provider on a private network, set `EXTERNA_OIDC_ALLOW_PRIVATE_HOSTS=true` and rebuild cached configuration. Leave it unset for public HTTPS providers. While the option is on, every provider, including public hosts, can use plain HTTP, which can expose credentials in transit. The Dashboard → Health warning stays visible to instance super-admins. See the [private-network SSO guide](docs/oidc.md). `OIDC_ONLY`, `OIDC_JIT`, `OIDC_SSO_ONLY` and `OIDC_FRONTCHANNEL_LOGOUT` are still refused. Manage SSO switches in **Settings → Authentication & security**.
- **Token endpoint.** The provider must answer with `token_type: Bearer`.
- **Turning SSO off signs people out.** Everyone who signed in through SSO is signed out on their next request, including the administrator who turned it off.
- **Remember me.** If you published `config/oidc.php`, delete the key `remember`. Externa does not start while it is there, and a configuration cache that still holds it has the same effect: run `php artisan config:clear` before you replace the code. If `composer install` or the app already stopped with `oidc.remember was removed`, run `php scripts/clear-config-cache.php`.
- **Roles from the provider.** When a login has no readable role claim, the roles stay as before and the log has one warning.
- **Internationalised domains.** An email address such as `anna@müller.example` can now sign in through SSO. A new account stores the ASCII form, `anna@xn--mller-kva.example`.
- **Webhook, deploy-hook and Slack addresses.** More cloud metadata addresses are always refused, also with `WEBHOOKS_ALLOW_PRIVATE_HOSTS=true`. Without it, special-purpose networks such as the documentation ranges are refused too. Check the saved addresses in **Settings → Integrations**.
- Rebuild the configuration cache and run `php artisan access:check`, `php artisan oidc:check` and `php artisan outbound:check`, then restart every web and queue process. Custom integrations with legacy package rows must first use the one-time upgrade option above.

### Delegated administration

Delegated administrators can assign a role when its effective permissions and resource grants fit within their own access. This includes roles they do not hold directly. A credential reset or email change also requires authority over the target account's current access. An instance super-admin can manage assignments across those limits. Role, permission and group changes check each affected account’s resulting access, including when removing a role would restore organisation-wide collection access.

### Primary keys for managed MySQL

`php artisan migrate` (or `externa:upgrade`) gives `user_group_user`, `user_group_role` and `taggables` a composite primary key in place of their unique index. No rows change. It also runs on a server with `sql_require_primary_key` on, such as Laravel Cloud's MySQL. Fresh installs create the key directly.

- **Plan a short window for large tables.** Adding a primary key rewrites each table. On MySQL and MariaDB InnoDB rebuilds it and needs temporary disk space about the table's size. On PostgreSQL the table is locked for writes and reads while its key index is built. On SQLite the table is copied while the database is locked for writes. On MySQL, MariaDB and PostgreSQL each table waits at most 30 seconds for its lock; SQLite waits for the connection's `busy_timeout`. An open transaction that read the table, such as a long request or a queue worker, holds that lock. If the wait runs out, the migration stops without changing that table, and the tables it already keyed stay keyed. Stop the workers or wait for the long transaction to end, then run the upgrade again.
- **A stopped upgrade is finished by the next run.** Each table changes in one atomic step, and the migration checks the live schema before each step.
- **Generated invisible primary keys** (`my_row_id`, which `sql_generate_invisible_primary_key` adds; Azure Database for MySQL turns it on by default) already satisfy `sql_require_primary_key`: those tables are left as they are, unique index included.
- **Only Externa's own schema is converted.** Before changing anything, the migration checks the three tables for indexes Externa does not create (including its released unique index rebuilt with another definition), for triggers on them (on SQLite also triggers on other tables that reference them), and for views that read them. If it finds any, it stops, lists them, and changes nothing. Drop or move them (and recreate them after the upgrade if you still need them), then run the upgrade again. It also refuses to run inside an open database transaction.
- **Rolling back.** The migration cannot be reversed. A 1.5.x application runs unchanged on the keyed tables, because their columns do not change. To return to the 1.5.x schema itself, restore the backup taken before the upgrade.

### Remote MCP OAuth is on by default

On upgrade, MCP and its OAuth issuer default to on when their environment settings are unset. Existing explicit opt-outs are preserved. `AI_MCP_ENABLED=false` disables the entire MCP endpoint, and `AI_MCP_OAUTH_ENABLED=false` disables OAuth while leaving API-key access available. Review **Settings → Integrations → AI clients** after upgrading. Turn off **Allow AI clients to connect with OAuth** if the instance should accept only API keys. While off, OAuth requests and already-issued tokens are blocked. Existing grants are retained, and unexpired tokens can work again when OAuth is enabled. Revoke a grant in **Connected apps** to remove that client's access permanently.

OAuth requires an HTTPS `APP_URL`. HTTP is allowed only on `localhost`, `127.0.0.1` and `[::1]`. Run `php artisan mcp-oauth:check` to verify the configured issuer and Passport keys.

Keep the current Passport signing keys and the same HTTPS `APP_URL` across upgrade and deploys. Externa's install, upgrade and Docker startup generate a key pair when one is missing. On ephemeral hosts and deployments with multiple replicas, use a shared persistent mount or provide the same `PASSPORT_PRIVATE_KEY` and `PASSPORT_PUBLIC_KEY` to every replica. Retaining those keys preserves existing clients, grants and tokens. Without keys, OAuth routes return 503 and the readiness probe reports `passport_keys: missing`. The CMS and API key endpoints remain ready.

Access tokens follow RFC 9068 (`typ: at+jwt`, `iss`, `aud` `{APP_URL}/mcp`, `client_id`, `scope`). On an install that ran a 1.6.0 development build, access tokens issued before this format are refused once with `401 invalid_token`; connectors refresh them and continue. With several replicas on such a build, cut over in one step: stop every replica of the earlier build before the new one serves `/oauth/token` or `/mcp`. A replica of the earlier build cannot read the new tokens (it looks the client up by the token's `aud`, now the resource URL), and the new one refuses the tokens the earlier one issues, so a mixed fleet makes connectors fail on every other request instead of once. `passport:purge` now runs daily on one server. It keeps a rotated refresh token and its access token until five minutes after the refresh token expires, so replaying it still revokes the whole token family (RFC 9700 §4.14.2). It deletes in chunks of 1,000 rows, and `--dry-run` previews a run. A refresh token without an expiry is never purged and is reported by every run: normal issuance always sets one, so such rows only come from imported data. Revoke their grant in **Connected apps** and delete them by hand. Connectors send the RFC 8707 resource identifier `{APP_URL}/mcp`. Private-use redirect schemes still require `MCP_OAUTH_CUSTOM_SCHEMES`. Unused registrations and blocked redirect hosts still follow their existing retention and enforcement rules.

### MCP OAuth callback issuer

Authorization server discovery advertises `authorization_response_iss_parameter_supported: true`. MCP clients implementing RFC 9207 should keep the expected discovery `issuer` with the authorization request. For every success or error callback, decode the query parameter `iss` and compare it to that issuer with an exact string comparison. Reject a missing or mismatched `iss` before exchanging the code or acting on an error. Clients without RFC 9207 support ignore the extra parameter. See [RFC 9207 §2.4](https://www.rfc-editor.org/rfc/rfc9207.html#section-2.4).

### Password policy and Argon2id

Externa 1.6.0 uses the Argon2id hasher from `qiick/laravel-access`. New passwords need 15 to 128 characters with no composition rules, and a stored `weak` or `medium` setting reads as `strong`. The optional **Check new passwords against known breaches** setting stays on for installations that had saved the 1.5 `strong` policy. Other installations can opt in if they allow calls to `api.pwnedpasswords.com`.

A successful sign-in upgrades a supported bcrypt hash to Argon2id. A user with a legacy bcrypt password of 72 bytes or more must reset it through **Forgot password**. Verify that password-reset mail works before upgrading. No migration rewrites password hashes.

1. Upgrade through [1.5.11](#1511) or a later 1.5 patch before deploying 1.6.0. Stop older processes before any 1.6.0 process serves traffic.
2. Rebuild the configuration cache and restart every web and queue process. Run `php artisan access:check` and check `php artisan config:show hashing` for `driver=argon2id` and `rehash_on_login=true`. Externa no longer ships a product hashing override.
3. For a rolling deployment or rollback with both versions serving, pause password writes until the cutover completes. The 1.5.11 compatibility hasher can read Argon2id while the 1.5 release continues to write bcrypt.

### The AI assistant no longer handles credentials

Releases before 1.6 kept tool call arguments as the model sent them. That included the
`password` argument of the AI user tool, and the `auth_bearer` / `auth_header`
credentials of **ImportRemoteJson** and **ManageAiSyncSources**. They were stored in the
conversation history (`agent_conversation_messages.steps`), both in the stored tool call
and in the provider's raw replay blocks. MCP calls waiting for approval kept them in
`pending_tool_calls.arguments`.

- **No credential arguments.** The AI tools no longer accept a password, Bearer token or
  Authorization header. A call that sends one is refused and nothing runs. The assistant
  imports and syncs **public URLs only**.
- **Existing sync sources keep their token.** A token stored on a sync source
  (`ai_sync_sources.auth_bearer`, encrypted) is still sent by the scheduled
  `ai:run-sync-sources` import, from the server; the assistant never sees it. If the
  assistant changes a source's URL, the stored token is cleared, so it is never sent to
  a host the assistant chose. Externa has no screen for setting a sync source's token
  yet; a source that needs one stays as it is.
- **Sync sources with credentials in the URL stop running.** A source saved by an
  earlier release with `user:password@` or a token or key query parameter in its URL is
  no longer queued. `ai:run-sync-sources` prints `Sync source #<id> skipped: its URL
  contains credentials` and logs a warning with the `source_id`. The source's
  `last_status` reads `blocked: URL contains credentials`, and the assistant lists the
  source without its URL. The same status applies to a URL PHP cannot parse and to a
  URL with more than 100 query and fragment parameters. List the affected sources by ID
  (their URLs are never printed) with `php artisan ai:repair-sync-source`. To repair
  one, run `php artisan ai:repair-sync-source <id>`: it asks for a public URL without
  credentials and then for the Bearer token with a hidden prompt (leave it empty if the
  API needs none). The token never appears in shell arguments, shell or PsySH history or
  logs, and it is stored encrypted and sent as `Authorization: Bearer`. The activity log
  records the repair without the token. An API that only accepts its key in the URL
  cannot be synced; disable or delete that source.
- **Only declared, well-formed arguments are kept, and URLs lose their query.** Externa
  drops an argument the tool does not declare, or a value of the wrong shape (such as an
  object where a string is declared). Every URL argument (`url` or a name ending in
  `_url`) keeps only its scheme, host, port and path: user info, the whole query string
  and the fragment are removed whatever their names, and a value with no scheme and host
  is dropped. This applies when a call is stored, parked for MCP approval, shown,
  streamed, logged, or replayed to the model from stored history, and it does not depend
  on recognising a credential name. The call is then marked with
  `undeclared_arguments_removed: true`. A marked call that waits for approval is refused
  when approved; ask the assistant again. The exception is a call whose only change was a
  cut URL, such as an import from `https://api.example.com/items?page=2`: the full
  arguments it runs with are kept encrypted (with `APP_KEY`) for that approval only. An
  MCP approval keeps them in the new `pending_tool_calls.execution_arguments` column
  (encrypted cast, never serialised), added by the migration
  `2026_12_13_100000_add_execution_arguments_to_pending_tool_calls_table`. A chat approval
  has no row of its own, so they are kept in the cache store under a key bound to the user,
  the conversation, a server-generated id for that pause and the tool call (a later pause
  replaces the earlier one; an empty or repeated provider call id keeps nothing; a resume
  uses and clears only the copies of the pause it was accepted for, and approving or
  rejecting one paused turn is a single decision: a second request for it gets `409`), for `ai.tools.approval_ttl_minutes` (`AI_TOOLS_APPROVAL_TTL`). Either
  copy is used once, only by the same tool and only if cutting it gives exactly the
  approved arguments. It is cleared when the call is rejected, expires or runs. If the
  cache is cleared or the TTL passes before a chat approval, that approval is refused;
  ask again. With several web workers or replicas, chat approvals need the same shared
  cache store (`CACHE_STORE`, prefix and `APP_KEY`) everywhere: an entry in a local-only
  cache on another replica cannot be reached, and that approval is refused. Each copy is
  claimed atomically (`Cache::add`), so two overlapping resumes of one approval run it at
  most once. An MCP approval detaches its copy in the same conditional update that claims
  it, so no approved, interrupted or failed row keeps the ciphertext, and an unreadable
  copy runs nothing. Rolling back the migration drops the outstanding copies (those
  approvals are then refused); the argument cleanup itself cannot be rolled back. An
  import the assistant sends to the queue keeps its full URL in the encrypted job
  command, including retries and failed-job records, until those are pruned. Import and
  sync-source results (create, update and list) show the URL without its query string
  too; the source row keeps the full URL the scheduler fetches. A failed sync-source
  write reports a generic error, never the database message, which would contain the
  URL. If you enable Laravel Pulse's slow outgoing requests recorder, it records request
  URLs with their query strings; group or ignore those URLs in `config/pulse.php` if
  they must stay out of Pulse. A token in a URL's path cannot be recognised and is kept as URL
  data. Within one live turn the model still sees its own calls as it made them; the
  guarantee covers what is recorded.
- **Live calls with a credential-looking URL are refused.** As an extra, best-effort
  check, a live call is refused before it runs if its URL has user info, a token-, key-,
  secret- or signature-named query or fragment parameter, a parameter name with a
  control character, or more than 100 parameters. Stored copies never rely on this check.
- `ai:repair-sync-source` reads the token only with a hidden prompt. On a terminal that
  cannot hide input it stops with an error and changes nothing. Its write, and a URL
  change by the assistant, only apply if the source's URL is still the one they read; if
  the other changed it in between, the command or tool reports it and changes nothing.
- **Diagnostics name no model-chosen keys.** A refusal, and the cleanup's audit entry,
  name only declared arguments and retired ones (`password`, `password_confirmation`,
  `auth_bearer`, `auth_header`). Any other key is counted as "other", because its name
  could itself be a secret.
- `php artisan migrate` (and `externa:upgrade` or the Docker entrypoint) runs
  `php artisan ai:scrub-tool-call-arguments` once. It reads assistant messages and
  pending tool calls in batches of 200 and applies the same rule. Each changed row is
  re-read and written in its own short transaction, and the migration runs outside a
  wrapping transaction, so a large history is never locked as a whole. Only the `steps`
  or `arguments` column of affected rows changes, and `updated_at` is kept. A step that
  lost an argument also loses its provider replay blocks.
- The run writes one `ai_tool_arguments_scrubbed` entry to the activity log. It records
  counts and the names of the removed arguments, limited to known tool names and to
  declared or retired argument names (others count as "other"). Values are never logged. A run that fails part-way
  keeps the rows it already rewrote and records no entry; run it again.
- The command is safe to run again; a second run changes nothing and logs nothing.
- **Plan the cutover.** A process still running 1.5 code keeps storing the old arguments
  until it stops. Run the command again after every 1.5 web and queue process has
  stopped. `externa:upgrade` restarts queue workers, but it does not stop other web
  replicas.
- **Remaining copies are not cleaned.** The cleanup is not reversible, and it covers only
  structured tool arguments. Database backups taken before the upgrade still contain
  the old values, as do queued or failed job payloads and Horizon records written by
  1.5, old log files, and any token a user typed into a chat message (stored as message
  text). Expire them on your normal schedule, and run the command again after restoring
  a backup.
- The audit log redacts credential-named arguments (`password`, `auth_bearer`,
  `auth_header`, `token`, …) even if `ai.tools.redact_keys` leaves them out. A failed
  remote download now logs only the exception class, never the client message.
- Queued imports (`ImportCollectionJob`) are encrypted on the queue, because a scheduled
  sync carries its source's token. Jobs queued before the upgrade still run.

### Public registration (temporary fleet divergence)

Externa keeps Fortify `Features::registration()` so existing installs that turned
`registration_enabled` on keep working. New installs still default that setting
off. The fleet drift check wants registration removed from Fortify; Externa
documents a temporary `fortify-registration` divergence and removes public
registration in favour of invitations in **2.0** (review by 2027-06-01).


### Reverse proxy trust on 1.5.x Docker installations

The 1.5.x production examples suggested `TRUSTED_PROXIES=*`. If clients can
reach the app directly, wildcard trust lets them supply their own forwarded
address. IP-based rate limits and allowlists can then use the wrong address.

1. Check whether Docker publishes the app port with
   `docker compose -f compose.prod.yaml port app 80`. Include your usual
   Compose overlays. With the Quick Deploy file, use `compose.quick.yaml`.
   A binding on `0.0.0.0` or `[::]` listens on every interface. Check firewall
   rules and any other path to the app.
2. If the proxy runs in a container, connect it to the app on a private
   container network, use `app:80` as its upstream and remove the app's host
   port mapping. For a proxy on the Docker host, bind the backend to loopback,
   for example `127.0.0.1:8080:80`, and verify that other hosts cannot reach it.
3. If you use a reverse proxy, replace catch-all trust with the proxy IP addresses
   as seen by Externa, or a CIDR dedicated to trusted proxies. Use a
   comma-separated list for multiple proxies. A proxy on the Docker host
   usually connects from the Docker bridge gateway. Verify the peer address
   seen by the app and trust that address. Configure the edge proxy to
   discard client-supplied forwarding headers before setting its own.
   Leave `TRUSTED_PROXIES` unset for a self-hosted app that serves clients directly.
   Recreate the app container with your usual Compose files after editing its environment.

From 1.6.0 the application refuses to start in every environment when catch-all
entries such as `*`, `0.0.0.0/0` or `::/0` remain configured. Before upgrading, run
`docker compose -f compose.prod.yaml exec app php artisan externa:check-trusted-proxies`,
or run `php artisan externa:check-trusted-proxies` on a non-Docker deployment.

### First-run setup

`externa:install --force` no longer overrides the refusal on production or
environment-managed hosts. Scripts that relied on it now exit with status 1.
Configure the deployment and run `php artisan migrate --force` for a fresh
installation. Use `php artisan externa:upgrade --force` when upgrading an existing deployment.

`RUN_SEED=true` no longer creates an admin, even if `INITIAL_SUPER_ADMIN_*` is
set. It seeds permissions and roles. New installations create the first owner
with `php artisan externa:setup-link`. Installations that already have an account
continue to use their existing sign-in flow.

When you upgrade from 1.5.x, Externa creates an organisation named **Default**.
An administrator can rename it under **Settings → General**.

For a fresh Docker Quick Deploy installation using the 1.6 image:

1. Run `cp .env.docker.quick.example .env`. Set `APP_KEY`, a strong `DB_PASSWORD`
   and the browser-facing `APP_URL`. Keep `RUN_MIGRATIONS=true` for first boot.
   If you use a reverse proxy, have it forward the client IP in `X-Forwarded-For`
   and set `TRUSTED_PROXIES` to a comma-separated list of the proxy IP addresses
   or CIDRs. The setup rate limit uses the forwarded client address from trusted proxies.
2. Run `docker compose -f compose.quick.yaml up -d`. Use
   `docker compose -f compose.quick.yaml ps app` to check that the app is healthy.
3. Run `docker compose -f compose.quick.yaml exec app php artisan externa:setup-link`.
4. Open the printed link within one hour and enter the first owner's credentials.
   The optional organisation name is prefilled with the app name. If you clear the
   field, setup uses the same default.

See [First-run setup](docs/installation.md) for other installation methods.

### API key IP allowlist refusals are now `401 invalid_token`

1.5.x answered an API key used from an address outside its `ip_allowlist` with
`403` and `{"message": "API key is not allowed from this IP address.", "error": "ip_not_allowed"}`
(1.4.x and earlier: `401` with that message and no `error`). 1.5.x checked the
allowlist last: only after the current or in-grace secret matched and the key,
its owner and its role were usable. The `403` therefore told a caller from
outside the allowlist that the token it held was valid and active. 1.6 checks the
allowlist first, before any secret comparison or state check, so the refusal can
no longer depend on the secret or the key state. Because the check now runs
before the secret, a distinct `403` would tell any caller whether the token's
public prefix exists. 1.6 therefore answers such a request exactly like an
unknown key:

| Surface | 1.5.x | 1.6 |
| --- | --- | --- |
| REST and GraphQL | `403`, `error: ip_not_allowed`, no `WWW-Authenticate` | `401`, `{"message": "The API key is not valid.", "error": "invalid_token"}`, `WWW-Authenticate: Bearer error="invalid_token"` |
| MCP | `403`, `error: ip_not_allowed` | `401`, same body, `WWW-Authenticate: Bearer realm="mcp", error="invalid_token"` (plus `resource_metadata` when remote MCP OAuth is on) |
| Public API origin gate, token without `Origin` | `403 ip_not_allowed` | `403 "Origin required or API key."`, as for an unknown key |

A request from an allowed address is unaffected. The allowlist check on a grant
reached through a verified OAuth access token is unchanged.

**What clients should do.** A client that branched on `403 ip_not_allowed` (for
example, to show "wrong network" instead of "bad key") can no longer tell the two
apart from the response. On a `401 invalid_token` for a key that is known to be
valid, check both the key and the address the request leaves from (proxy, NAT,
IPv4 or IPv6 egress) against the key's IP allowlist under **Settings → API keys**.
Do not rotate the key on this response alone. Monitoring that alerted on
`ip_not_allowed` should alert on repeated `401` from a known client instead.
MCP counts these `401`s against its failed-attempt limit, as it counted the `403`s.

### Behaviour changes

**MCP access for API keys.** Existing keys that were issued for the public API
alone retain that restriction after upgrading. Existing MCP keys retain their
read-only or write setting within their recorded resource scopes. Issue a new
key to enable MCP access for a client that previously used a public-API-only
key. Rotating that key's secret keeps its original access. Both an API key
and an OAuth grant require their owner to hold **Can use AI** to connect to
MCP. The public API continues to use the key's resource scopes and owner
permissions. A key's IP allowlist is checked before its secret, MCP access and
every other rule: a request from an address outside it gets `401`
`invalid_token` ("The API key is not valid."), the answer for an unknown key (see
[API key IP allowlist refusals](#api-key-ip-allowlist-refusals-are-now-401-invalid_token)).

A 1.5.x key with an owner whose only scopes are `mcp:read` and `mcp:write` keeps
exactly its 1.5.x access. 1.5.x let such a key connect to MCP, offered it the
same tools and resources, and refused every collection, file and schema action
because it held no `collections` or `files` scope. `list_collections` and the
`externa://collections` resource answer with an empty list. Its owner
needs **Can use AI**, as for every MCP key. The upgrade marks it **MCP only (migrated)** and records one
`legacy_mcp_only_marked` entry per key in the `api-keys` activity log. Its stored
scopes are not changed and it gains no access. The public REST and GraphQL API
refuse it as 1.5.x did. To give such a client real access, issue a new key with
the scopes it needs under Settings → API keys and revoke the old one. Ownerless
`mcp:*` keys stay refused, as they were on 1.5.x.

On a rollback to 1.5.9, retain the added credential column. Keys issued by
1.6 can use the public API on 1.5.9. Their MCP access resumes when 1.6 is
restored.

**Usernames and Account → Sessions for SSO-only accounts.** Profile, Admin → Users and the
`ManageUsers` AI tool share the same username rules (3–32 characters of `[a-z0-9._-]`,
case-insensitive uniqueness). A username stored before this release that does not match the
new format still works: format and unique checks run only when the username itself changes,
so a person can still save their name or email. New or changed usernames are stored
lower-cased. Released installs on SQLite or PostgreSQL may already hold case-variant pairs
(`alice` and `Alice`). Editing one of those rows no longer rewrites its casing on an
unrelated save; changing a username to a value that collides case-insensitively with another
row returns a validation error instead of a 500. Before upgrading, find collisions with:

```sql
SELECT LOWER(username) AS normalised, COUNT(*) AS copies
FROM users
WHERE username IS NOT NULL
GROUP BY LOWER(username)
HAVING COUNT(*) > 1;
```

Rename or clear the extras so each normalised username is unique. Account → Sessions and
Security still require a recent confirmation for password accounts. SSO-only accounts
(`password` null) use a recent IdP round trip (`auth.sso_authenticated_at`, stamped only
by the OIDC callback) instead of the password form; that stamp never unlocks Fortify's
2FA or passkey routes. After the confirmation timeout they are sent through SSO again
without being logged out on a plain GET.

**SSO step-up needs `auth_time` in ID tokens.** Account → Sessions / Security for
SSO-only users re-authenticates through an authenticated OIDC step-up (`prompt=login`,
`max_age=0`). The callback fails closed unless the ID token includes an `auth_time`
claim that is at least as recent as the step-up start (120 seconds of clock skew is
allowed). Configure the IdP to always emit `auth_time` (OIDC Core when `max_age` is
requested; Keycloak does by default). If the claim is missing or older than the
step-up, the user stays signed in but cannot open Sessions or Security until a
fresh IdP login returns a usable `auth_time`.

**Owned API keys must satisfy both collection item filters.** Through 1.5.8, an owned key
with an item filter on both its role and its owner's roles used the owner's effective
filter alone. In 1.6, both filters must match.

With the 1.6 code available, run `php artisan externa:report-api-key-upgrade` against
your current 1.5.8 database before running migrations. It prints the affected key's public ID,
collection slug, both filters, and the affected list and detail row IDs by locale.
Role conditions are evaluated consistently across list and detail. The report does not write
to the database or print token secrets. The filters themselves may contain private values.
Review the report privately and deliberately widen the key role's filter if those clients
should retain access.

**Writes are now checked against item filters.** A filtered API key's proposed values
must match its effective filter on create. On update or move, the current and proposed
values must both match. Review the preflight's `checkProposedValues` entries for the
affected key UUID, action, collection slug, and filter before upgrading. An `update`
entry also covers moves that use that grant. The report lists any lost write action
under `checkWriteAction`, including delete.

If the legacy installation has active ownerless keys and no eligible active, verified
administrator for the default organisation, the report exits with an error. Verify an
eligible administrator before attempting the API-key migration. The report proposes the
first eligible human whose grants cover the affected keys' actions, fields, and rows,
including file access. It considers
the organisation owner first, followed by active administrators in seniority order. If no
one covers all access, it reports the fallback root and the actions, fields, filters,
and row IDs affected for each key. Review the report and adjust that person's grants before upgrading
if those clients need to retain access. In 2.0, service accounts must always keep an active
human root.

The import gives each active ownerless key a service principal and a separate resource
ceiling. It preserves the token, revocation state, expiry, translated file scopes, read-only
limit and collection allowlist. Each key commits with its ceiling and audit entry.
You can resume an interrupted import with `php artisan externa:backfill-ownerless-api-keys`
while the upgrade writer fence is held. A partially imported organisation keeps its
originally selected root, and the command skips keys that already committed.

Settings → API keys identifies imported credentials and their responsible administrator.
To change the responsible administrator, choose an eligible person and review the affected
actions, fields, and rows before confirming. Externa replaces the service and its root-bound ceiling identities
in one audited transaction. Existing tokens retain the copied limits intersected with the new
administrator's permissions. If a key or its ceiling changes during review, run the preview
again. The activity log records both service IDs and the old and new ceiling IDs for each key.
Reissue a key to a human owner if the existing service account has lost its active root.

Existing keys whose active owner has an unverified email retain their token, role, scopes,
and resource limits. The preflight lists them as `bindUnverifiedOwner` and the API keys
screen flags the owner. Until verification, the owner's principal can act through their
existing keys. It has no session or delegation authority. Verification enables the
normal principal on the same identity. Disabling the owner disables the principal and
revokes their keys. New keys require an owner with a verified email address.

#### Existing keys with Spatie-only collection owners

Preflight lists the key UUID, collection slug, and action for each
`preserveSpatieCollectionAccess` entry. The migration preserves those key-role grants
within the key's existing scopes, collection allowlist, item conditions and field limits.
The activity log records the imported grant IDs under `externa-1.6-spatie-fallback`.
Only the original credential can use these grants. New keys and browser sessions need
explicit collection grants.

After upgrading to 1.6, run `php artisan externa:revoke-api-key-compatibility <key-uuid> --dry-run`
to review the grant IDs. Run the same command without `--dry-run` to revoke those grants
and record the revocation in the activity log. The key retains its other grants and
its existing token.

#### Staged resource grant rollout

1.6 is the expansion release. Run the preflight on the old database, fence web nodes
and workers during the schema upgrade, then deploy 1.6 with its teams-aware schema,
imported grants, and denial mirror. The live policy stays in compatibility mode.
Run `php artisan externa:report-api-key-upgrade --shadow` after migrating. It reports
differences between the compatibility reader and the staged evaluator for collection
items, with counts per key, collection, and locale. It leaves access and key usage
unchanged and exits with an error when the live role or file ACLs have changed since
staging.

1.6 role and file ACL edits continue to write the compatibility tables. The later
activation release must fence writers, re-derive the role, file, and dependent
compatibility grants from the live 1.6 state, and record denials for superseded
grants. Preserve existing revocations. That release must diff the resulting grants,
record their live ACL digest, and check that digest under the same lock as the
cutover epoch update. The synchronous narrowing mirror must also be available for
every principal and grant transition before activation.

After that later activation, use the deployed 1.6 build as the rollback target.
Keep the forward database and its cutover epoch. The guarded REST and GraphQL readers
intersect the compatibility reader with live grants. Keep other readers, application
writes, queue workers, and scheduled jobs fenced during the rollback. If the evaluator
or registry cannot authorize an intended row, restore access through the audited
grant path on the activation release and validate it before reopening the affected
interface.

#### Super-admin groups and restoration

Run `php artisan externa:report-api-key-upgrade` before migrating. Review the
`protectGroup` rows for each group that will be protected, including each planned split,
and the `archiveAssignment` rows for the affected user, group or direct role IDs.

A mixed group retains its ID, name, regular roles and member records. The migration
copies its members to a protected `<original name> (super-admin)` group with the
super-admin role and records the original group ID. The report shows the final name
if the original name needs shortening or the suffix is already used. A super-admin-only
group becomes protected in place. Super-admins retain the same effective permissions.
Their competing memberships are expired in place and competing direct roles are moved
to the archive. The activity log records each split and archive operation.

To reinstate regular access for an active former super-admin, remove all of that user's
direct and group super-admin assignments first. Review the former assignments in the activity
log and run `php artisan externa:restore-access-assignments <user-id>`. The command
restores the recorded membership windows and direct role rows and logs each restore.
If the group or role was removed or the membership changed, the command rolls back;
review the current group permissions and reassign manually. Keep the forward schema
to preserve the archives and provenance.

#### Spatie organisation team keys

Fence application nodes, queue workers, and scheduled writers while upgrading.
The migrations add stable role UUIDs and assign legacy roles and direct assignments
to the default organisation. The global super-admin role stays global and its direct
assignments carry the default organisation's team UUID. The rebuild preserves the
original identifiers, assignment tuples, permission records, and database references.
Keep the forward schema and use the deployed 1.6 build for rollback after the later
activation. Older builds cannot write the required team keys.

Existing users and activity records are assigned to the default organisation. User
administration and the activity log and its exports use the caller's organisation.
Super-admins retain installation-wide access.

**Activity log export column values (from v1.5.9).** Admin → Activity log CSV/JSON export
and the Inertia index props now use public UUIDs for `causer_id` / `causer.id` and
`subject_id` / `subject.id` (User `public_id`; File and ApiKey `uuid`) instead of integer
primary keys, and `subject_type` is the short class name. Soft-deleted or other-organisation
causers are null. If you pipe exports into a SIEM or spreadsheet that expected integers or
FQCN morph types from 1.5.9, update those parsers. The export is audited as
`activity_exported` when the download response is built (before the body streams), so a
client that disconnects mid-download still leaves an audit row.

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

**Standalone direct and group chats are deprecated and removed in 2.0.** Item comment threads
and the AI assistant are not affected. What 1.6 changes:

- `EXTERNA_CHAT_STANDALONE` (config `externa.chat.standalone`) switches the `/chat` hub. Off,
  the hub leaves the navigation, nobody can start a direct or group chat or add people to one
  (403), the people directory closes, and joining a group no longer adds its members to the
  group's direct chats (leaving one still removes them). Existing chats stay readable by link. Upgraded installs that already have users
  keep it **on** (the migration `2026_12_02_100000_keep_standalone_chat_on_for_existing_installs`
  stores `chat.standalone = true`); fresh installs start **off**. Set the variable to `true` or
  `false` to override the stored value.
- Hub and direct-chat responses carry `Deprecation`, `Sunset` and `Link rel=deprecation` headers.
- Keep the data before 2.0: `php artisan chat:export-direct --all` (or `--user=<id|public id|email>`,
  optional `--path=`) writes every direct and group chat to JSON, deleted messages included.
  The command is for operators: it applies no application permission, and `--user` includes
  every peer's messages in that user's chats. The file is created owner-only (0600) under
  `storage/app/private/chat-exports/` by default, is published only once complete, and never
  replaces an existing file. Protect it like a backup. Attachment files are listed by disk and
  path, not copied. The migration is forward-only: a rollback keeps the stored setting.

The 2.0 plan: the hub, the direct-chat routes and UI, and `EXTERNA_CHAT_STANDALONE` are removed.
The direct-chat rows stay in the database through 2.0 (no destructive migration in that
release), so an export can still be taken after upgrading; a later release drops them only
after its own notice.

## 1.5.24

From 1.5.23, deploy the patch, run `php artisan externa:upgrade --force`, and restart the queue workers so they load the updated recovery and verification jobs. Use `php artisan queue:restart` for plain workers or `php artisan horizon:terminate` under a process monitor for Horizon. This patch adds no migration.

### Accounts with unverified email addresses

**Forgot password** gives the usual response but sends no reset link while the account's current email is unverified. This includes administrator-created accounts that never verified their address and accounts with a pending email change. To find the affected accounts, run this read-only query on the Externa database and prioritise active accounts:

```sql
SELECT id, email, is_active FROM users
WHERE email_verified_at IS NULL AND deleted_at IS NULL
ORDER BY id;
```

- People who can still sign in can open `/email/verify`, choose **Resend verification email**, and confirm their address from the email before using **Forgot password**.
- If a person cannot sign in to a local account, verify their identity through an independent channel, then set a temporary password in **Users** and share it securely. They can sign in and verify their address. For an SSO-only account, restore access through the identity provider or follow the [account recovery runbook](docs/runbooks/account-recovery.md). A factor reset alone does not make an unverified address eligible for a reset link.
- New administrator-created accounts receive a verification email. When a person changes their address in their profile or an administrator changes it for them, the new mailbox receives a verification link and the previous mailbox receives a notice.

When registration email verification is disabled, sign-up addresses are marked verified without separate mailbox proof and are eligible for password recovery. Enable registration email verification to require proof for new sign-ups. Changing the setting does not reverify existing addresses.

### Browser history

Externa requires history encryption on signed-in pages even if `INERTIA_ENCRYPT_HISTORY=false`. Serve Externa over HTTPS on non-loopback hosts. On an insecure origin, Inertia stores page history in plaintext even though Back and Forward still recheck access on the server. Returning to a private entry reloads the page to check the session, so browser-only state such as scroll position and unsaved form state can be lost.

## 1.5.23

This patch updates `spomky-labs/cbor-php` to 3.4.5 for GHSA-g5f9-xc77-6mhq, used by passkey registration and sign-in, `nette/utils` to 4.1.7 for GHSA-hccp-p4jh-xqp3, `league/commonmark` to 2.12.0 for GHSA-5gh6-chcf-gvwv and `nesbot/carbon` to 3.17.0 for GHSA-5cvh-686p-h46c and GHSA-3hfg-7jjg-93f8. If you changed the published email templates (`resources/views/vendor/mail`), send a test email: the CommonMark parser fixes can change the HTML of unusual Markdown. Otherwise no action is needed: it has no migration and no configuration change. From 1.5.22, deploy it, run `php artisan externa:upgrade --force` as usual and restart the queue workers.

## 1.5.22

This patch adds one nullable column, `legacy_review_key_hash`, to `api_keys`, and adds the `externa:review-legacy-api-keys` and `externa:check-trusted-proxies` commands. It makes no configuration or dependency changes. From 1.5.21, deploy it, run `php artisan externa:upgrade --force` as usual, which runs the migration, and restart the queue workers. Then follow the two steps below.

### API keys after account recovery in 1.5.22

Account recovery now ends every browser session of the account and revokes the person's own API keys, in the same transaction, with an `account_recovered` entry in the activity log. This covers a sign-in with a recovery code, a password reset through the emailed link, a password set by an administrator in **Users** or through the assistant, `php artisan externa:reset-factors` and `php artisan externa:relink-sso`. People reissue the personal keys they still need and update the integrations that used them. Keys of other people and keys without an owner do not change.

Externa 1.4 gave keys without an owner to a person, usually their creator or the first administrator, and did not record which keys it changed, so a key of a shared integration can look personal. The migration records the active keys from before 1.5.0 (prefix `ek_`) that have an owner. Pause key changes in **API keys** while the migration runs. Until the review below is complete, recovery keeps those keys while they still use the recorded secret, and logs a warning when it keeps any. A key issued by 1.5, or a recorded key after a rotation or any change of its owner, role, scopes, collections or IP allowlist, is revoked on recovery.

1. After the upgrade, run `php artisan externa:review-legacy-api-keys --dry-run`. Check each listed key UUID, prefix, owner, creator and date against your integration records or a backup from before 1.4.
2. If no listed key belongs to a shared integration, confirm the review: `php artisan externa:review-legacy-api-keys --confirm --operator="name and evidence reference"`. From then on, recovery revokes every key that has a human owner. The decision is recorded in the activity log, also when the activity log is switched off.
3. If a listed key belongs to a shared integration, leave the review pending. Externa 1.6.0 turns confirmed shared keys into service keys with `--shared=<uuid>`; 1.5.x refuses that option. Until then, recovery keeps the listed keys. To make one listed key personal, rotate it in **API keys**.

### Catch-all TRUSTED_PROXIES

In production, Externa now warns when `TRUSTED_PROXIES` trusts every address: `*`, `**`, `0.0.0.0/0`, `::/0`, or any list that covers public addresses. With such a value, any client that reaches the app directly can choose the IP address that rate limits, IP allowlists and the activity log see. The app logs a warning when it starts, at most once an hour, `php artisan externa:check-trusted-proxies` prints it, and **Settings → Authentication & security** shows it to administrators. Nothing is blocked in 1.5.x.

**Externa 1.6.0 will refuse to start with a catch-all `TRUSTED_PROXIES` in every environment.** Before you upgrade to 1.6.0:

1. Keep the app port private: put the reverse proxy and the app on a private network, or bind the app to loopback, and check that other hosts cannot reach it directly.
2. Set `TRUSTED_PROXIES` to the addresses of your reverse proxy as Externa sees them, or a CIDR dedicated to your proxies, as a comma-separated list. Leave it unset when clients connect to the app directly.
3. Restart the app (with Docker, recreate the app container) and run `php artisan externa:check-trusted-proxies`: it prints nothing when the setting is safe.

## 1.5.16

This patch makes no schema or configuration changes. It updates two PHP packages: when you deploy from source, run `composer install --no-dev` first. From 1.5.15, deploy it, run `php artisan externa:upgrade --force` as usual and restart the queue workers.

**Password reset mails are now queued.** Check three things:

- **A queue worker must be running** (Horizon or `php artisan queue:work`), otherwise no reset mail is sent. With `QUEUE_CONNECTION=sync` the mail is still sent during the request, and the response time can again tell whether an address has an account: use `redis` or `database`.
- **`APP_URL` must be the public address of the app.** The link in the mail is built from it, no longer from the address of the request.
- **Delivery errors no longer reach the form.** The job tries three times and then appears among the failed jobs.

The form now gives the same answer for every address: "If an account exists for this email address, we have sent it a password reset link." People who mistype their address no longer see an error.

**Webhooks, Slack and SSO.** Requests to these URLs connect to the address that was checked, so a changed DNS answer can no longer send them to an internal host (DNS rebinding, GHSA-mh7j-m248-pwj5). You do not have to change anything, but note:

- **One address is used per request**, IPv4 first. If a host name has several addresses and the first does not answer, the others are not tried in that request.
- **Token and user info requests to the SSO provider are now checked each time**, not only when its configuration is read. If your provider has an internal address, `OIDC_ALLOW_PRIVATE_HOSTS=true` must be set, as before. Requests to `OIDC_SERVER_ORIGIN` are not checked, because you set that address yourself.

**MCP clients:** `columns` in the answer of `list_items` lists only the fields the role of the key and its owner may read.

## 1.5.15

This patch makes no schema, configuration or dependency changes. If you keep private files on the local disk, block the public path **before** you deploy it: the steps below start with that.

**Until you deploy it, do not permanently delete files, empty the trash, move files to another disk or change who can see them.** When the same content is uploaded more than once, the files share one stored copy. Earlier releases removed that copy as soon as one of the files was permanently deleted or moved between disks, which also happens when a file or its folder becomes private or public. The others then failed to open or download.

The patch prevents new losses and does not bring back bytes that are already gone. Follow these steps in order.

**1. Block the public path, before deploying.** If you have, or ever had, private files on the local disk, block `/storage/assets` at the web server. Keep it blocked until step 5. Direct links of public files do not work during that time.

**2. Deploy.** From 1.5.14, deploy the patch and run `php artisan externa:upgrade --force` as usual. Restart web and queue workers after deploying, because the "Empty trash" job runs in a queue worker.

**3. Find and restore missing bytes.** Run this read-only check in `php artisan tinker`. It covers files, the trash and earlier versions. On a remote disk it makes one request per row:

```php
foreach ([App\Models\File::withTrashed(), App\Models\FileVersion::whereNotNull('file_id')] as $rows) {
    $rows->whereNotNull('storage_path')->lazyById()
        ->reject(fn ($row) => Storage::disk($row->disk)->exists($row->storage_path))
        ->each(fn ($row) => print(class_basename($row)." {$row->id} file ".($row->file_id ?? $row->id)." {$row->disk}:{$row->storage_path}\n"));
}
```

Each line ends with the disk and the storage path. Restore the bytes from a storage backup under that storage path. **Restore a private file that is listed on `assets` to the private disk instead** (`storage/app/private/assets/<storage path>`), so that nobody can read it during the recovery; the next step finds it there. If you have no backup, open the file and replace it with the original. An earlier version without a backup stays lost.

**4. Take private files off the public disk.** Earlier releases could keep a private file on the public `assets` disk, where anyone with its direct `/storage/assets` link can read it. This happened when

- a public file with the same content already existed,
- a file was copied from a public folder into a private one,
- a folder became private during a chunked upload,
- a private file had earlier versions from when it was public, or was in the trash when its folder became private, or
- the copy to the private disk or the removal of the public one failed.

Copying such a file left the copy on the public disk as well. Cached images of a private file could stay there too, and the parts of a chunked upload were stored there until it ended.

Only installs that serve the local `assets` disk are affected. Files on S3, GCS or Azure stay on their disk whatever their visibility is: their access depends on how you configured the bucket.

Run the command while nobody uploads files:

```bash
php artisan files:migrate-private-disk
```

The command moves private files and their earlier versions, also in the trash. It removes cached images, unfinished uploads and stored bytes that no file or version uses any more from the public disk; images are made again when needed, and unfinished uploads can still be completed. It never makes a file public.

- **It succeeds** when nothing it knows to be private or obsolete is left on the public disk, and no unknown object either.
- **It ends with an error** when something could not be moved or removed, and may still be public. The log names the file or version, the disk and the path. Fix the cause, usually permissions or disk space, and run it again until it succeeds.
- **It warns about missing bytes** only for private files and versions that are still recorded on the public disk. The check in step 3 covers all of them.
- **It also ends with an error when it finds unknown objects** on the public disk, for example after a process was killed during an upload. Their paths are in the log. It does not delete them, because they may belong to something else.

**5. Review the unknown objects, then open the public path again.** Look at every path the command logged as unknown. Remove each object that may hold private content, or move it out of `storage/app/public/assets`. If some have to stay public, run the command once more to confirm that you checked them:

```bash
php artisan files:migrate-private-disk --unknown-reviewed
```

Open `/storage/assets` again only after this review and a run that succeeds. Success with `--unknown-reviewed` relies on your review: the command cannot tell what those objects contain.

If a link may have been shared, treat the content as disclosed.

**What changes for users.** A copy of a private file or folder is now private, also in a public folder. If the bytes cannot be copied for a change of visibility or place, nothing changes and the request ends with an error. The old public bytes are removed right after the change. If that fails, they stay readable by direct link: the log says so, and the command above removes them. A file whose bytes are missing can no longer be copied.

**Public copies.** If a public file has the same content as a file you make private, the public file keeps its copy and its link still works. The same applies while such a file is in the trash. To take the content offline, make every copy private or delete it permanently.

## 1.5.12

From 1.5.11, deploy the new code and run `php artisan externa:upgrade --force` as usual. Rebuild any configuration cache and restart the web and queue workers as part of the rollout. This patch makes no schema changes. The [changelog](CHANGELOG.md#1512---2026-12-22) lists the security updates to dependencies.

- **Recent confirmation.** Externa asks for a password or an enrolled passkey before sensitive actions. Confirmation lasts five minutes. After confirming, return to the original page and retry a pending change. SSO sign-in by itself does not satisfy this prompt. Before deploying, ensure each administrator has a supported confirmation method or another instance administrator can perform the operation.
- **Delegated administration.** Use an instance administrator to change authentication settings, role and permission definitions, or group membership. The same role is required to permanently delete collections or to create or edit users through AI tools. Delegated user editors may still assign roles and groups within their effective access. Review role assignments and existing API key ownership before the change. Delegated key managers may issue keys for themselves within their own access and may rotate keys they own.
- **Sessions and data visibility.** Deactivated accounts lose browser access. Password changes end other database-backed sessions and invalidate previously tracked sessions. The relation picker, item list labels and AI approval inbox apply the viewer's access rules.

## 1.5.11

1.5.11 is the required step before 1.6.0. Externa 1.6.0 hashes passwords with Argon2id, and a
release before 1.5.11 cannot read those hashes: Laravel's default makes the bcrypt hasher throw
on them, so those users could not sign in.

- **What changes.** 1.5.11 registers its own bcrypt-driver hasher. It writes bcrypt as before,
  reads bcrypt and Argon2id hashes (an Argon2id hash is checked against the NFKC form of the
  password first, then the raw bytes, as 1.6.0 does), and refuses every other hash format.
  `config/hashing.php` turns off rehashing at sign-in, so no sign-in rewrites a hash and an
  Argon2id hash written by 1.6.0 stays Argon2id. `BCRYPT_ROUNDS` and `BCRYPT_LIMIT` still apply
  to new hashes. A failed sign-in is held for at least `AUTH_TIMEBOX_DURATION` microseconds (default 500000) because a password that NFKC changes can cost two Argon2id checks. This is a floor that depends on the host, not a guarantee: a host where two checks take longer than the floor still answers more slowly, so raise it above twice the time of one check on your hardware. No schema change. Do not set `HASH_DRIVER`; this release ignores it.
  Releases before 1.5.11 reject Argon2id hashes because of Laravel's own default
  (`bcrypt.verify` on, so the bcrypt hasher throws on them); an install that overrides
  `HASH_DRIVER` or `HASH_VERIFY` may behave differently, but must not be relied on.
- **Required path.** 1.5.x, then 1.5.11, then 1.6.0. A release older than 1.5.11 must never run
  next to 1.6.0, and a rollback from 1.6.0 goes to 1.5.11 and no further.
- **Cut over every process before 1.6.0.** After deploying 1.5.11, rebuild the configuration
  cache (`php artisan config:cache`, or your pipeline's `optimize` step) and check it with
  `php artisan config:show hashing`: `driver` is `bcrypt` and `rehash_on_login` is `false`. Restart every web and queue process: PHP-FPM or the web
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
