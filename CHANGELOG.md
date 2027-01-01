# Changelog

All notable changes to **Externa Core** are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

Version source of truth: `composer.json` `version` (mirrored in `package.json`).

## [Unreleased]

### Changed

- The README no longer copies the develop working version. The published version is the GitHub release badge, and a pin example uses `qiick/externa-core:^1.5`.

### Fixed

- Every settings page starts its breadcrumb at a linked Settings crumb.

- Sidebar unread badges sit on the same centre line as the nav label, and in the icon-only sidebar they sit on the icon corner (#1016).

- Expired SSO logout revocations are pruned hourly while SSO is on. The schedule ignored the setting in **Settings → Authentication & security** and never ran.

- On phones the breadcrumb is a single link back to the parent page. It was squeezed to a few letters or to bare separators. The header keeps room for it, and the page actions scroll.

- Account erasure is resumable and keeps shared chat threads and other participants’ messages. API request limits also account for GraphQL operations and failed token authentication.

- **`queue:work` stays up through a MySQL restart** (#1005). When the database queue or cache option is in use, the daemon no longer exits when MySQL drops while it reads the restart key or maintenance state, including server shutdown (1053). It keeps the last readable restart signal, waits while maintenance status is unreadable, backs off, checks SIGTERM and `queue:restart` immediately before every reservation and after every restart-key lookup, resets the failure count after a healthy poll, and exits after eight failed iterations so the supervisor can replace the process. Schema errors still surface. Horizon on Redis is unchanged. Delivery stays at-least-once.

### Added

- **Activity log retention settings.** Settings → General sets the newest entries kept per log, the maximum age and an optional maximum number of entries. It also shows the fixed security and legal limits, the result of the last purge and whether the purge is ready to run. The activity log now uses `qiick/laravel-audit` 1.0.0-rc.7, with a hash chain that shows later changes and support for legal holds.

    **Upgrade.** Existing entries are kept. The purge requires `CACHE_STORE=redis` or `database`, and production does not start with `ACTIVITYLOG_ENABLED=false` or `ACTIVITYLOG_BUFFER_ENABLED=true`. See [UPGRADING](UPGRADING.md#activity-log-retention-and-audit-schema).

- Operators can opt in to SSO providers on a private network. The admin instance health card and Health tab show a warning while the option is enabled. See the [private-network SSO guide](docs/oidc.md).

- Dashboard overview: admin-only **instance health** card (#998). Current queue, scheduler, database, cache, disk, version and build, aligned with the shared app-ui card. The Health tab is unchanged. Only an instance super-admin receives the snapshot, including a grant that comes from an instance group. A failed-jobs count that hits the cap shows as `999+`.

### Security

- Revoke SSO links tied to the previous address after an account email change or mailbox recovery. Keep existing links tied to the current address and clear stale factors on proof of a pending change. Relink through Account Settings or deployment administration (GHSA-xpm8-52gv-f6xj).

- The personal data export lists the times of failed sign-ins, only after the account got its current email or username, so a person who takes over a freed one does not see earlier attempts on it. The new columns `users.email_set_at` and `users.username_set_at` record these dates.

- Failed sign-ins store a keyed hash of the typed email or username in the activity log instead of the value.

- Require email ownership proof for new accounts and automatic SSO linking, and revoke unproven credentials during account recovery (GHSA-98xm-x8fg-3772). See [the upgrade guide](UPGRADING.md#email-verification).

- Require a verified mailbox before enrolling an authenticator app or passkey and clear earlier factors during operator-assisted verification (#1029).

- User creation and editing reject deleted group assignments. Credential changes and account restores also check the access an account would regain if its archived groups were restored.

- Updated qiick packages include the fixes for GHSA-8x9w-22g5-6xwx (`laravel-access`) and GHSA-72jm-hh6w-4m54 (`laravel-oidc`). Laravel, Lighthouse, graphql-php, Livewire, Pulse, CommonMark, Symfony Mailer and Symfony Routing move past their December advisories.

- A deactivated or deleted account has no effective permissions. Managing one is still limited by the access it regains: delegated administrators cannot change the credentials of, restore or grant roles to an inactive account beyond their own access, and an inactive super-admin stays reserved to super-admins.

- Confirming identity through SSO requires the provider to return a Bearer token, as SSO sign-in does.

### Changed

- AI tool entries in the activity log follow the activity log retention. `AI_TOOLS_AUDIT_RETENTION_DAYS` now applies only to resolved approvals.

- **qiick package release candidates.** `qiick/laravel-access` 1.0.0-rc.7, `qiick/laravel-oidc` 1.0.0-rc.5 and `qiick/laravel-outbound` 1.0.0-rc.4. Replace `OIDC_ALLOW_PRIVATE_HOSTS` with `EXTERNA_OIDC_ALLOW_PRIVATE_HOSTS` if you use a private-network provider. See [the upgrade note](UPGRADING.md#sso-and-outbound-hosts).

- **Queue `retry_after` defaults sit above the Docker worker timeout.** `DB_QUEUE_RETRY_AFTER` and `REDIS_QUEUE_RETRY_AFTER` now default to 120 seconds, above the Docker `queue` role `--timeout=90`. Installs that already set those variables keep their values. A job class `$timeout` overrides the worker `--timeout`: `ImportCollectionJob` and `ConvertCollectionFieldJob` allow 600 seconds, and `EmptyFilesTrashJob` allows 3600. Keep `retry_after` above both the worker timeout and the longest job timeout that worker will run.

- **Laravel Boost fleet standard** (Team Leader item, 2026-12-16). `laravel/boost` `^2.10` in `require-dev` with shared `boost.json` (`guidelines: false`, `mcp: true`), skills under `.github/skills`, and `docs/agents/laravel-boost.md` linked from `AGENTS.md`. Production installs stay `--no-dev`.


- **Externa 1.6.0 dependency baseline.** Align Laravel Horizon, Spatie permissions and activity logging, Tailwind CSS, Lucide, the Vite React plugin, React types, and the Pest toolchain with the shared fleet versions. This dependency update requires no operator action or data migration.
- **Create API key drawer uses the shared sections; dates follow the user's regional locale; example placeholders read “e.g. …”** (Team Leader item 248, UI only). The drawer now has the shared section titles (Key details, Permissions, Expiry, Restrictions) with dividers between them, and no longer shows an extra expiry description below the date field. `appLocale()` and `DatePicker` take the browser region of the app language (app-ui#447), so an English UI in a British browser shows 24/11/2026, and dictation asks for the regional language (app-ui#449). Example placeholders (IP allowlist, webhook, OIDC, Slack and Telegram, MCP client, transform presets, collection and field settings, project URLs, file types and sign-in email) read “e.g. …” through one `common.examplePlaceholder` key (“es. …”, “z. B. …”). The `@qiick` registry pin moves to app-ui#447 (`data-table`, `apiKeys.*` and `datePicker.*` keys).
- **Every table has a primary key, so Externa installs and upgrades on managed MySQL.** Laravel Cloud's MySQL (and DigitalOcean's) sets `sql_require_primary_key`, which refuses `user_group_user`, `user_group_role` and `taggables` (error 3750): they had only a unique index. The new migration `2026_12_03_113723_key_group_pivots_and_taggables_with_primary_keys` turns each unique index into a primary key on the same columns, without touching rows (every key column is NOT NULL, so no duplicates can exist). **Released-migration exception:** the create migrations `2026_08_01_000002` and `2026_08_01_000013` now declare `primary()` instead of `unique()`, the only change to them, because a fresh install on such a server fails before any later migration runs. Installs that already ran them are unaffected; the new migration keys their tables and skips a table that already has the key. Each table changes in one atomic step that a stopped run resumes: one ALTER on MySQL and MariaDB, one transaction per table on PostgreSQL, and a single-transaction rebuild on SQLite. Tables with a MySQL generated invisible primary key (`my_row_id`) are left as they are. The migration only converts Externa's own schema: a custom index, trigger or view on these tables, or an open transaction, stops it before anything changes. On MySQL, MariaDB and PostgreSQL each table waits at most 30 seconds for its lock. See [the upgrade note](UPGRADING.md#primary-keys-for-managed-mysql) for the deployment window and rollback.
- **Dashboard key numbers use the shared KPI tile.** The overview and Health tabs use the app-ui `KpiTile` instead of `StatCard` (app-ui pin `0f39b97`). Files opens the file manager and Pending jobs and Failed jobs open the job monitor, each only for viewers who may open it; Pending jobs links only on the database queue, the one the job monitor lists. Queue, broadcast, Redis and Horizon statuses move to a Services card with status badges. The tiles show no trend, because Externa keeps no previous period for these counts.
- **Organisation name at setup** (#938). Setup prefills the optional name with the app name and uses that default when the field is blank. Administrators can rename the organisation under **Settings → General**.
- **Shared selection controls** (#931): fixed choices use Select and searchable lists use Combobox. The app-ui #414 pin enables F50 and adds trailing selection checks.
- **API key create uses a right drawer** (#929, qiick-io/app-ui#408): sticky header / scrolling body / sticky footer; secret still once after save. Shared `FormFooterActions` for create and settings Save. Dialog/drawer sticky overlay layout (full height on phones).

### Added

- **Standard Webhooks signatures for outbound events.** Externa 1.6.0 sends `webhook-id`, `webhook-timestamp` and `webhook-signature` alongside the existing headers. `qiick/laravel-outbound` signs the original JSON bytes, validates and pins the destination, and supplies retry backoff. **Generate** creates a 32-byte `whsec_` key. Replacing the signing secret for the same URL gives Standard Webhooks receivers a 24-hour overlap. HTTP 410 or a sustained failure streak pauses the endpoint. See the [webhook guide](docs/webhooks.md).
- **Product blueprint adoption** (#922): registry items for shell (`NavUser` version line `vX.Y.Z · sha`, Report a Bug in the user menu), setup-closed, invitation-flow, command palette (Cmd/Ctrl+K), keyboard shortcuts (`?`), route progress, shared theme (`qiick-theme.css` / Ottanio), and the remaining blueprint required items. Light, dark and 390px screenshots live under `docs/screenshots/blueprint-922/`.

### Behaviour changes

- **An API key used from an address outside its IP allowlist is answered like an unknown key.** REST, GraphQL and MCP now return `401` with `{"message": "The API key is not valid.", "error": "invalid_token"}` instead of `403` `ip_not_allowed`. The challenge is `WWW-Authenticate: Bearer error="invalid_token"` on REST and GraphQL; on MCP it also carries `realm="mcp"` and, with remote MCP OAuth on, `resource_metadata`. 1.5.x checked the allowlist only after the secret matched and the key, owner and role were usable, so its `403` confirmed to an outside caller that the token was valid and active. 1.6 checks the allowlist before any secret comparison or state check, and answers like an unknown key so that the earlier check does not reveal whether the 8-character key prefix exists. Where the public API origin gate is on, a token-only request from such an address gets the gate's `403` "Origin required or API key.", as an unknown key does. The allowlist check on a grant reached through a verified OAuth access token is unchanged. A client that read `403` `ip_not_allowed` as "wrong network" now sees `401` and should check its address as well as the key.
- **Password policy follows NIST SP 800-63B-4.** New passwords need at least 15 characters and no mix of character types; the weak (6), medium and composition-based strong policies are gone, and a stored weak or medium choice reads as the new policy. New passwords use Argon2id. A supported bcrypt password is rehashed on the next successful sign-in. The Have I Been Pwned check is a new **Settings → Authentication & security** option, off by default; an installation that had saved the 1.5 `strong` policy, which included it, keeps it on, and the activity log records each change of the option. The AI assistant's `ManageUsers` tool no longer takes passwords and sends no email: a user it creates sets a password with Forgot password, or an administrator sets one. Every AI tool refuses a call that carries an argument its schema does not declare, including when an approval resumes it. Stored AI conversation history keeps only declared arguments, so an argument the model invents (such as a password) is not stored or replayed from history, including in rows written by earlier releases. A create or update whose role list is rejected is rolled back. Users with a legacy bcrypt password of 72 bytes or more must reset it. See [the upgrade note](UPGRADING.md#password-policy-and-argon2id).
- **Remote MCP OAuth is on by default** (#802). Use Settings → Integrations → AI clients to control access and copy the MCP URL. See [the upgrade note](UPGRADING.md#remote-mcp-oauth-is-on-by-default).

- **First-run owner setup** (#914). `externa:install --force` no longer overrides the refusal on production or environment-managed hosts. Docker's `RUN_SEED=true` no longer creates an admin, even when `INITIAL_SUPER_ADMIN_*` is set. New installs create the first owner in the browser with `php artisan externa:setup-link`. For a fresh Docker Quick Deploy, run `cp .env.docker.quick.example .env`, set `APP_KEY`, `DB_PASSWORD` and `APP_URL`, and start with `docker compose -f compose.quick.yaml up -d`. Once the app is healthy, run `docker compose -f compose.quick.yaml exec app php artisan externa:setup-link` and open the printed link within one hour. See [First-run setup](UPGRADING.md#first-run-setup).
- **Collection item filters for owned API keys** now require each row to match both the key role's filter and the owner's effective filter. Through 1.5.8, the owner's filter took precedence when both were configured. Before upgrading, run `php artisan externa:report-api-key-upgrade` against your current 1.5.8 database. The report lists affected filters and keys, and identifies whether the default organisation has active ownerless keys and lacks an eligible human administrator. See [the upgrade guide](UPGRADING.md#behaviour-changes).
- **Writes are now checked against item filters.** Filtered API keys must match the proposed values on create and both the current and proposed values on update or move. Preflight lists the affected keys, actions, collections and filters.
- **Root selection for migrated ownerless keys.** The upgrade report identifies the first eligible organisation owner or administrator who covers the keys' existing collection actions, fields, rows, and file access. If no candidate covers all access, it lists the fallback root and the proposed restrictions so administrators can review grants before migrating.
- **Ownership for active legacy API keys.** The migration preserves their tokens and binds each key to a service account with its own ceiling. Administrators can review the row impact before replacing the service principal and its root-bound ceilings. The operation retains token material and records both sets of identities in the activity log.
- **Existing keys with Spatie-only collection owners.** The migration preserves their collection access through explicit grants tied to the original key, with the same scopes and filters. Preflight lists the affected keys and the activity log records the grants.
- **Verified owners for new API keys.** Existing keys with active unverified owners retain their limits and are flagged in the preflight and API keys list.
- Role conditions are evaluated consistently across list and detail. The upgrade report includes affected row IDs by locale.
- **Super-admin group assignments.** The upgrade protects super-admin-only groups in place and splits mixed groups into an ordinary group and a protected group. Competing assignments are archived with an activity-log record and can be restored after demotion. The pre-upgrade report lists each group and assignment involved. See [the upgrade guide](UPGRADING.md#super-admin-groups-and-restoration).
- **Planned for 2.0:** service accounts must always keep an active human root.

### Deprecated

- **`X-Externa-Signature` on outbound webhooks.** Move receivers to Standard Webhooks verification before this header is removed in 1.7.0. See the [upgrade note](UPGRADING.md#outbound-webhook-signatures).
- **Standalone direct and group chats** (the `/chat` hub, starting direct and group chats, adding participants) are deprecated in 1.6 and **removed in 2.0**. Item comment threads and the AI assistant stay. A new `externa.chat.standalone` flag (`EXTERNA_CHAT_STANDALONE`) turns the hub off: it leaves the navigation and nobody can start a direct chat, add people to one or list the people directory, and joining a group no longer opens the group's direct chats to the new member, while existing chats stay readable by link and exportable. New installs start with it off; the migration `2026_12_02_100000_keep_standalone_chat_on_for_existing_installs` keeps it on for installs that already have users (a `chat.standalone` project setting; the environment value wins when set). The hub shows a deprecation notice, and hub and direct-chat responses carry `Deprecation` (RFC 9745), `Sunset` (RFC 8594, the same date as the other 1.6 deprecations) and `Link rel=deprecation` headers; item thread responses do not. `php artisan chat:export-direct --user=<id|public id|email>` or `--all` writes every direct and group chat (soft-deleted messages and chats, participants, reactions and attachment metadata included) to an owner-only JSON file (published only when complete, never over an existing file) so the data can be kept before 2.0. See `UPGRADING.md`.

### Security

- **MCP OAuth authorization callbacks identify their issuer** ([RFC 9207](https://www.rfc-editor.org/rfc/rfc9207.html)). Success and error redirects include `iss`, and authorization server discovery advertises support. See [the upgrade note](UPGRADING.md#mcp-oauth-callback-issuer) for client validation.
- **Production HTTPS web responses now send `Strict-Transport-Security: max-age=31536000` by default** ([fleet rule F56](https://github.com/qiick-io/app-ui/pull/462)). If your reverse proxy terminates TLS, configure `TRUSTED_PROXIES` so Laravel recognises HTTPS. If the proxy already sets HSTS, use the same value and configure it to replace the upstream header, or set `SECURITY_HSTS_ENABLED=false` and let the proxy supply the fleet value.

- **The AI assistant no longer handles credentials** (Team Leader item 241). `ImportRemoteJson` and `ManageAiSyncSources` drop their `auth_bearer`/`auth_header` arguments and work on public URLs only. A sync source's stored, encrypted token is still sent by the scheduled import from the server, and it is cleared when the assistant changes the source's URL. Every stored, parked, shown, streamed or history-replayed tool call keeps only declared arguments with values of their declared type. Every URL argument keeps only its scheme, host, port and path in those copies (user info, query string and fragment removed whatever their names), and a live call whose URL looks like it carries a credential is refused before it runs. A call that lost an argument is marked `undeclared_arguments_removed: true`; the marker holds no model data, and a marked call is refused if approved, unless only a URL was cut: the full arguments for that approval are kept encrypted (`pending_tool_calls.execution_arguments` for MCP, the cache for chat), used once and cleared when it is decided or expires. Refusals and audit entries name only declared or retired arguments and count any other key. Every activity entry for a tool call (chat approvals, MCP parking and decisions, direct calls) applies the same filter. An approved MCP call that the tool refuses, or that lost an argument, is marked failed and the approver sees the reason. A sync source whose stored URL holds credentials is hidden from the assistant and skipped by `ai:run-sync-sources` with a `blocked: URL contains credentials` status and a log warning naming its id. `ai:repair-sync-source` lists those sources by id and repairs one with a clean URL and a token read from a hidden prompt that never falls back to echoed input; its write and the assistant's URL edit are compare-and-set on the URL. `ai:scrub-tool-call-arguments`, run once by the migration `2026_12_12_120000_scrub_undeclared_ai_tool_call_arguments`, applies this to rows written by earlier releases: the `ManageUsers` password, these credentials and their provider replay blocks in `agent_conversation_messages.steps`, and `pending_tool_calls.arguments`. It works in per-row transactions outside a migration transaction, never binds an old value, is safe to run again, and records declared or retired argument names only (never values) in the activity log. The live chat stream drops `tool_input_delta` and empties the `input` of `tool_input_error`. The audit log always redacts credential-named keys, failed remote downloads log no client message, and `ImportCollectionJob` is encrypted on the queue. See [the upgrade note](UPGRADING.md#the-ai-assistant-no-longer-handles-credentials).
- **RFC 9068 access tokens for remote MCP clients** (Team Leader item 229). Access tokens are JWTs with header `typ: at+jwt`, `iss` (`APP_URL`), `aud` the MCP resource (`{APP_URL}/mcp`), `client_id` and a space-separated `scope`. `/mcp` checks `typ`, `iss`, `aud`, `exp` and `iat` and the claim types, and answers `401 invalid_token` (never a 500) for a token without that profile. A token issued by an earlier 1.6.0 development build is refused once; the client refreshes it and gets the new format. The signed `scope`, the `scopes` list and the token row must all name exactly `mcp:use`. `passport:purge` runs daily on one server, deletes in chunks and has `--dry-run`. It keeps a rotated refresh token and its access token until five minutes after the refresh token expires, so replaying it after a purge still revokes the whole family. Revoking a client (disconnect, administrator block, refresh-token replay) updates its tokens in set-based statements, so a long token history cannot exceed the database's parameter limit and roll the revocation back.

- Production Docker samples direct operators to explicit proxy addresses or CIDRs. The app container warns at startup when catch-all trust such as `*`, `0.0.0.0/0` or `::/0` is configured. Check whether your 1.5.x app port is published and restrict direct access before relying on forwarded client addresses. See [the upgrade checklist](UPGRADING.md#reverse-proxy-trust-on-15x-docker-installations).
- **Chat and AI assistant hardening** (follow-up to the 2026-12-02 chat security review): one user can stream at most `AI_MAX_CONCURRENT_STREAMS_PER_USER` assistant responses at once (default 2, `0` = off; one more answers 429), because each stream holds a PHP worker for the whole tool loop and the per-minute limiter alone let one user occupy up to 30. Each slot is a five-minute lease renewed after every stream event (a stream whose lease lapsed stops rather than exceed the cap) and released, owner-checked, when the stream ends or fails, after any other response, and on a client disconnect or fatal error; only a killed worker waits for the lease to expire. `chat:cleanup-attachments` runs hourly instead of daily, so unposted chat uploads leave the disk within about an hour of their 24-hour expiry. The `chat` activity log now also records message edits (`chat_message_edited`: which fields changed and the body lengths, never the text), pins and unpins, and people added to or leaving a direct chat; an edit or pin is saved together with its entry before the realtime broadcast, so a broadcast failure cannot leave one unaudited. The activity log filter lists the new events.
- **One account per email, whatever its case** (#874, fleet users standard qiick-io/app-ui#346): the admin forms did not lower-case email addresses, so on PostgreSQL and SQLite `Mario@x.it` and `mario@x.it` could be two accounts and an SSO login linked by email could reach the wrong one. The `User` model now stores every email lower-cased and trimmed (`NormalisesUserEmailTrait`, synced from app-ui), the admin and profile forms validate the normalised address, and the database refuses a case variant on every engine (a `lower(email)` unique index on PostgreSQL and SQLite, added without rebuilding the table; MySQL and MariaDB already compared case-insensitively, and the upgrade refuses a case-sensitive `users.email` collation). The upgrade migration stops before any change when existing accounts, soft-deleted ones included, would share an address, naming them by id instead of merging them (see `UPGRADING.md`); password reset links sent to a rewritten address must be requested again. The explicit super-admin seeder, first-run wizard and AI user tool look the email up in canonical form, trashed accounts included. The standards pack moves to the users standard (C1, C78; C79 declared as a divergence: the users date columns stay `TIMESTAMP` on MySQL and MariaDB until a UTC-safe backfill).

### Fixed

- **Transactional mail falls back to a public PNG logo** (#999). When no usable logo is stored, including after a settings reset or when the media record outlives the file, the header now shows the shipped `apple-touch-icon.png` instead of a broken image. An uploaded PNG or JPEG is served from the public HTTPS `APP_URL`, including when that URL has a path prefix, and the image keeps its aspect ratio. WebP and SVG stay in the UI. A new SVG branding assignment is rejected, and an assigned branding file cannot be replaced with SVG; an already stored legacy SVG id may stay selected.

- **Collapsible group and form sections use one trigger with a rotating chevron** (app-ui #430 pattern). `group_detail` no longer exposes two tab stops (label and chevron), and form-layout collapsible sections rotate the chevron when open. Collapsed fields stay force-mounted so Save still posts their values, stay out of the tab order via `inert`, and the existing item-form focus-first-invalid reveal path opens a closed `group_detail` before focusing a required field after a failed Save. Full `CollapsibleSection` adoption waits on optional `forceMount` and `headerAction` in app-ui.
- Forms: adopt `@qiick/use-focus-first-invalid` on long drawers and settings forms so server validation errors scroll into view and receive focus (WCAG 3.3.1; app-ui #459).
- **An IPv4-mapped IPv6 allowlist entry matches its IPv4 client.** An API key allowlist entry written as `::ffff:203.0.113.5`, or a mapped range longer than /96 such as `::ffff:203.0.113.0/120`, now also matches a client that connects as `203.0.113.5`; before, only a client that itself arrived as `::ffff:…` matched it, so a dual-stack change refused the key. A mapped client still matches an IPv4 entry, and every address allowed before is still allowed. The whole mapped block (`::ffff:0:0/96`) is not unwrapped, so it never admits every native IPv4 client; a mapped range of /96 or shorter and the deprecated IPv4-compatible form (`::203.0.113.5`) keep only their IPv6 match.
- **1.5.x MCP-only API keys keep exactly their released access.** After #934, a key with an owner whose only scopes are `mcp:read` / `mcp:write` was refused at the door with "The API key holds no scopes." The migration `2026_12_03_114011_mark_legacy_mcp_only_api_keys` marks these keys and logs one `legacy_mcp_only_marked` entry per key, committed together. It leaves `scopes` untouched. A marked key is admitted where 1.5.x admitted it, is offered the tools 1.5.x offered, and holds no resource scope, so each MCP tool, REST route and GraphQL query gives the 1.5.x outcome. The upgrade gate calls all 16 MCP tools with the released and the upgraded code to check this. Settings → API keys shows it as **MCP only (migrated)**. To grant access, issue a new key. See [UPGRADING](UPGRADING.md#behaviour-changes).
- **GraphQL denials show the policy message** (#910). With `APP_DEBUG=false`, 1.5.x answered a denied `items` or `item` query with `Internal server error`. It now returns the policy message, for example `This action is unauthorized for the collection.`, with the same `null` data. An `item` outside the API key's read filter now returns `item: null` without an error, as REST already answers `404`. No denied read returns data.
- Restore the 40px minimum row height in dashboard chart summary tables after #904.
- **VPAT known-issues KI-01–KI-08 (and KI-09 mitigated)** (#903): item-edit CodeMirror, slider, multiselect, markdown and colour inputs get accessible names; map fields expose editable lat/lng; sortable field layout, kanban, calendar and appearance sidebar gain Move up / Move down beside drag handles; dashboard bar charts include a textual data table; TipTap gets a labelled textbox role. KI-10 (in-app text size / font) stays open until app-ui supports it. Browser axe smoke covers item edit with every non-layout field type in light and dark.
- **SQLite upgrades never reuse a deleted user's id** (#876): the unreleased `users.public_id` migration made the column NOT NULL through a SQLite table rebuild that ran as separate statements, restarted the AUTOINCREMENT counter at the highest surviving id (so the next user got the id of a permanently deleted newest user, and activity log causers or sessions pointed at them), and could lose a concurrent write or the table itself on an interruption. The rebuild now runs in one transaction with foreign keys off and checked before commit, and puts the counter back to the previous high-water mark. The release upgrade rehearsal deletes the newest user on SQLite to prove it.
- **The filter bar never disappears on an empty list** (#866, qiick-io/app-ui#333): users, collections and collection items no longer hide the bar while the list is empty, so nothing jumps when the first record arrives and the trash stays reachable from Filters. A search or filter that matches nothing keeps every control enabled and shows "No results for these filters" with **Clear all filters** (collection fields too). Before the first field the fields search stays in place, disabled (`aria-disabled`). The `@qiick` registry pin moves to app-ui#333.

### Changed

- **Passkeys security section** (Team Leader item): Account → Security uses `@qiick/manage-passkeys` (one-line empty state, list + delete, always-visible name + Add). Replaces the inlined `Item` list and `toLocaleString` date formatting. Fortify WebAuthn options unchanged. See [app-ui ADR 0015](https://github.com/qiick-io/app-ui/blob/develop/docs/adr/0015-manage-passkeys-security-section.md).

- **Activity log export and index identifiers** (#928): CSV/JSON export and the admin index now expose causer and subject ids as public UUIDs (`users.public_id`, or `uuid` on File and ApiKey) instead of integer primary keys; `subject_type` is the short class basename (for example `User`, `File`) instead of a fully qualified class name. Soft-deleted or organisation-perimeter-hidden causers stay null. v1.5.9 exported integer ids and FQCNs — update SIEM ingest and any scripts that parse those columns. The filter query still accepts FQCN + integer id. Each export writes an `activity_exported` audit row before the download stream starts (`row_count` is filled when the stream finishes; `ignore_user_abort` keeps that update running if the client disconnects).
- **Settings map v2** (#917): Account → Instance → Access → System → AI → CMS. Account gains Sessions and keeps Connected apps / API keys; System is its own group (Jobs + System readiness); AI is Models and Tools only (write tools and approvals on Tools; no General); Instance gains Mail (env-configured empty state until a product SMTP UI exists); CMS stays Content, Files & Media and API. MCP OAuth client administration moves to an admin Clients tab on Connected apps (not Integrations). Closed first-run setup renders `auth/setup-closed` instead of a generic 403. Standards pin follows app-ui #395 so the stricter settings-ui drift check accepts the map without a temporary `settings-navigation` divergence.
- **`laravel/ai` 1.4 and `laravel/mcp` 1.3** (#881): `laravel/ai` 1.3.0 → 1.4.3 (`^1.4.2`), `laravel/mcp` 1.2.1 → 1.3.0 (`^1.3`). No application changes; the AI and MCP suites pass unchanged.
- **Filter bar priority+ overflow** (#863, qiick-io/app-ui#328): the search sits left, Filters is always last, and controls move into the Filters menu as the bar narrows. The menu shows chevrons on fields with a list, checkboxes for booleans, values only while a field filters, and ends with **Clear all filters**; Clear all resets the filters and the search in one visit on Users, Groups, Collections, Items, Activity log and the chat hub (`lib/filter-bar-reset.ts`). Merges `filter-bar` from the registry while keeping externa's `custom` field (the overrides still apply), takes the registry's new filter bar tests, adds the `filterBar.clearAllFilters`, `cleared` and `defaultValue` locale keys, and pins `@qiick` to `71f30d52240a88345dc6929bb6206c9828f81070` (app-ui develop after #328). Row actions were already always visible here, now the app-ui standard.
- **`externa:upgrade` clear-first configuration cache (F35 / app-ui #301):** the command never trusts a build-time `config:cache` this process did not build. It clears the on-disk cache first (verified), re-checks immediately before migrate, runs its steps, then `queue:restart`. It never rebuilds `config:cache` / route / event / view caches — leave that to the deploy pipeline (`docker/entrypoint.sh`, Forge `optimize`, Laravel Cloud build) with a real process `APP_ENV`. Operator script: `scripts/clear-config-cache.php`. Runbook: `docs/runbooks/deploy.md`. Standards pin moves to app-ui `bb41916b62ac332147a2f8c24f8a788e1f2af396`. No breaking change for self-hosters: same migrate / permissions / cache-clear behaviour, plus a safer clear and an explicit final queue restart.

### Upgrade notes

- **Access resource grants.** 1.6 expands the schema and stages the grants and rollback mirror. Live activation is a later release. The deployed 1.6 build can roll back on the forward database while its guarded readers intersect the legacy decision with the live grants. See [the staged rollout](UPGRADING.md#staged-resource-grant-rollout).

- **`qiick/laravel-oidc` 1.0.0-beta.6** (from beta.5). Package schema changes edit or add `create_…` migrations (pre-1.0): enriched `user_identities` columns and a new `oidc_logout_revocations` table for durable logout `jti` storage. Recreate beta databases that already ran an older package create migration (`php artisan migrate:fresh` locally, or restore from backup then upgrade). Fresh installs / a plain `migrate` on a database that never ran the old create pick up both tables. This app loads the package migrations (not published) and now also requires `qiick/laravel-outbound` for IdP SSRF. Package also adds `at_hash` checks when present, versioned SSO session payloads, optional front-channel logout, and `oidc.routes.except`.

- **`users.public_id` UUID v7 (#827):** run `php artisan migrate` (or `externa:upgrade`). `externa:upgrade` now runs `down` → `queue:restart` → `migrate` → `queue:restart` (and `horizon:terminate` when Horizon is installed) → `up`; if migrate fails the app stays in maintenance mode. That adds nullable `users.public_id`, backfills every row with a UUID v7 (`users:backfill-public-id`, idempotent; `--dry-run` prints the missing count even before the column exists), then makes the column unique and NOT NULL. New users get `public_id` on create (writes are skipped when the column is still missing). The bigint primary key stays. Mid-upgrade API loads tolerate a missing `public_id` column. **API:** REST `MiniUser` (`?include=users`) and item payloads expose `public_id` / `user_created_public_id` / `user_updated_public_id`; the bigint `id` / `user_created_id` / `user_updated_id` stay for one deprecation window (OpenAPI `deprecated: true`, GraphQL `@deprecated`, plus response headers `Deprecation: @<unix>` (RFC 9745), `Sunset` ≥ 2027-11-20, and `Link rel=deprecation` on every authenticated Public CMS v1 response). Prefer the public UUID in new clients. Route parameters that bind a `User` accept either the bigint id (admin / Inertia) or the UUID. **Rolling back** after migrate: restore the pre-upgrade database backup (and the previous app version). `migrate:rollback` is refused in production, and 1.5 code on an upgraded schema cannot create users (`public_id` is NOT NULL). Drop the deprecated bigint fields from the public API in a **later release**.

- **Settings `scope_ref` closes the NULL unique hole (#827):** run `php artisan migrate` (or `externa:upgrade`). That adds `settings.scope_ref` string(36) NOT NULL default `''` (instance / null `scope_id` → `''`), backfills from `scope_id` with one `UPDATE`, and deterministically drops duplicate instance rows. **Keeper rule (same on every engine):** latest non-null `updated_at` wins; a NULL `updated_at` loses to any timestamp; ties break on highest `id`. 1.5 installs that ordered NULL differently may have kept another row for the same key — review `settings_dedupe_archive` after upgrade if you relied on a NULL-timestamp winner. Every dropped row is archived in full (`settings_dedupe_archive`: all settings columns + `reason` + `migrated_at`) before delete; `settings:backfill-scope-ref` without `--dry-run` refuses when that archive table is missing, and a non-production `migrate:rollback` keeps the archive (it is the only copy of deleted rows). `settings:backfill-scope-ref --dry-run` works *before* the migration (no crash when `scope_ref` is missing) and lists each row it would drop. A new unique index on `(scope, scope_ref, group, key)` refuses duplicate instance keys on PostgreSQL, MySQL and MariaDB. The repository (and chat unread subscribers) read and write through `scope_ref` when the column exists and fall back to `scope_id` during the deploy window; the repository dual-writes `scope_id` for this release. **Rolling back** after migrate: restore the pre-upgrade database backup (and the previous app version); `migrate:rollback` is refused in production. Drop `scope_id` (and the old unique) in a **later release**.

- **SSO moves onto `qiick/laravel-oidc` with `user_identities` (#827):** run `php artisan migrate` (or `externa:upgrade`). That creates `user_identities`, then copies every non-empty `users.oidc_sub` into it for the issuer saved in Settings → Authentication & Security (`oidc:import-legacy-subjects`, idempotent; `--dry-run` prints counts without writing). Installs that already had an issuer keep auto-link on so verified-email linking still works as before. `users.oidc_sub` stays for this release and is still read on login if an identity row is missing (an identity row wins; exact byte match only, and only for the saved issuer). Drop `oidc_sub` in the **next release**. Operator checklist:
    - **IdP-side:** `/auth/oidc/redirect` and `/auth/oidc/callback` keep the same paths. Optionally register the new back-channel logout URI `/auth/oidc/backchannel-logout`. **Register the post-logout redirect URI** (`{APP_URL}/auth/oidc/logged-out`) at the IdP — Keycloak (and most IdPs) reject unregistered ones, so RP-initiated logout after SSO will fail until it is listed. Token endpoint auth stays `client_secret_post` (1.5 behaviour). Accepted `id_token` algorithms are `RS256`, `PS256`, `ES256`, `ES384`. Before upgrading, check that the saved issuer matches the IdP discovery document character by character (no trailing-slash drift).
    - **Remember-me:** SSO logins no longer set Laravel's remember-me cookie, as they did in 1.5. A session restored from that cookie could outlive a back-channel logout. The upgrade ends the existing cookies of accounts linked to SSO, which 1.5 set for 400 days.
    - **Legacy dual-read:** the import stores the issuer it used (`oidc_legacy_import_issuer`). Bridging `users.oidc_sub` only runs when the login issuer equals that stored value, so switching IdP after upgrade does not promote old subjects under the new issuer.
    - **TOTP after SSO:** when the project requires two-factor and the IdP does not prove MFA (`amr`/`acr`), Fortify's TOTP challenge runs after SSO.
    - **Throttle:** `/auth/oidc/redirect` is limited to 60 requests/minute per IP; the callback is not throttled.
    - **Re-import:** if you configure SSO later, or change the saved issuer string, re-run `php artisan oidc:import-legacy-subjects --issuer=<that-issuer>` (`--issuer` is **required** in Externa; the command does not fall back to Settings, so a failed re-import after an IdP switch cannot retarget the dual-read bridge). Identities already linked to another user are reported and skipped; the import issuer setting is updated only when the run succeeds without `--dry-run`.
    - **Past IdP switch:** `users.oidc_sub` has no issuer. After a historical IdP change, a leftover `oidc_sub` from the old IdP can be imported under the *current* issuer. Review leftovers before upgrading, or clear `oidc_sub` for users who moved IdPs.

- **No default super-admin password outside local/testing (#821):** `config/super_admin.php` no longer defaults `INITIAL_SUPER_ADMIN_PASSWORD` to `password`. In `local`/`testing`, `CreateSuperAdminSeeder` still creates the admin when that password is set (`.env.example` keeps `password`). Outside those environments it creates the admin only when the password is set, is not the literal `password` (case-insensitive), and passes `Password::defaults()` — so Docker `RUN_SEED=true` with a strong `INITIAL_SUPER_ADMIN_*` still boots an admin; the known default is refused. An existing user with the configured email is never updated on re-seed. **Existing admins are untouched on upgrade** (`externa:upgrade` does not re-seed users). `externa:install` prompts when credentials are missing or not allowed; `--no-interaction` fails closed. After bootstrap set `RUN_SEED=false`.
- **GraphQL depth, complexity and introspection defaults are now secure (#819):** when `GRAPHQL_MAX_DEPTH` / `GRAPHQL_MAX_COMPLEXITY` are unset, Lighthouse uses **depth 15** and **complexity 2000** (previously unlimited). Introspection is **disabled when `APP_ENV=production`** and enabled in other environments (previously always on). To restore the old unlimited behaviour: set `GRAPHQL_MAX_DEPTH=0`, `GRAPHQL_MAX_COMPLEXITY=0`, and in production `LIGHTHOUSE_SECURITY_DISABLE_INTROSPECTION=false`. The heaviest legitimate query against today's schema (collection + items at `API_MAX_PER_PAGE` 100 with every Item scalar) scores depth 1 / complexity 20; `perPage` does not multiply complexity unless `@paginate` / `@complexity` is added later.
- **Outbound URL SSRF pin (#817):** every authorised outbound request (AI remote import, file import from URL, project webhooks, Slack notifier, deploy hooks, OIDC discovery) is now pinned to one address the guard checked (`CURLOPT_CONNECT_TO`), so a DNS rebinding answer after the check is never used. What now gets refused that used to work (or could slip through):
    - **Non-dotted-decimal IPv4 URLs.** Forms such as `http://127.1/…`, `http://012.0.0.1/…`, hex (`0x7f.1`), a bare integer (`2130706433`), or a trailing-dot address (`93.184.216.34.`) are refused as invalid. Curl and `inet_aton` still read them as addresses; the guard no longer treats them as DNS names. Use ordinary dotted decimal (`127.0.0.1`, `10.0.0.5`).
    - **Hostnames that do not resolve.** A name with no A/AAAA (and no hosts-file answer the process can see) is refused, because there is nothing checked to pin. A hosts-file-only name that the PHP process cannot resolve will fail; point webhook, deploy-hook and OIDC issuer URLs at a name DNS answers, or at a dotted-decimal literal.
    - **`OIDC_ALLOW_PRIVATE_HOSTS` and `WEBHOOKS_ALLOW_PRIVATE_HOSTS` still mean the same for private destinations.** When either is `true`, a private dotted-decimal literal (`http://10.0.0.5/…`) or a hostname that resolves to a private address is still allowed; metadata addresses (including non-canonical and IPv4-mapped spellings) stay blocked. The new refusals above apply regardless of those flags. Check saved webhook, Slack, deploy-hook and OIDC issuer URLs for short/octal/hex/integer IPv4 forms or names that only exist in a hosts file the app cannot see.

- **Remote MCP OAuth** (#802 / #815). The upgrade adds Passport's tables and native grant and audience columns for installs migrating from 1.5. Remote OAuth is now enabled by default. Keep the existing signing keys and review [the OAuth upgrade note](UPGRADING.md#remote-mcp-oauth-is-on-by-default).

### Security

- SSO now validates the signed `id_token` (issuer, audience, nonce, PKCE S256); with `two_factor_required`, an SSO login counts only when the IdP proves MFA (`amr`/`acr`), otherwise Fortify's TOTP challenge runs (#827). SSO logins do not set the remember-me cookie.

- API key `ip_allowlist` matching uses Symfony `IpUtils::checkIp` so IPv6 single addresses and CIDRs (for example `2001:db8::/32`) match; the previous `ip2long` path never matched an IPv6 client or entry. Empty allowlist still allows every address; a malformed entry still never matches (fail closed). An IPv4-mapped IPv6 client (`::ffff:203.0.113.5`) matches an IPv4 allowlist entry — the same host as presented by dual-stack reverse proxies. Creating a key refuses a malformed CIDR at input (`StoreApiKeyRequest`).
- Outbound SSRF: the Alibaba Cloud (`100.100.100.200`) and Oracle Cloud (`192.0.0.192`) instance metadata addresses stay blocked with `allowPrivateHosts=true` (webhooks / OIDC opt-in). Both fall in ranges the guard already blocks by default; opting into private hosts made them reachable. Every spelling the guard canonicalises is covered (decimal, octal, hex, short, trailing-dot, IPv4-mapped and IPv4-compatible). Mirrors qiick-io/signaculum-core#196. The same Alibaba/Oracle block for OIDC discovery is in `qiick/laravel-oidc` 1.0.0-beta.4 (package #45).
- Soft-deleted user groups no longer grant their roles' permissions: `EffectivePermissionResolverService` joins `user_groups` and filters `deleted_at` when resolving group permissions, matching the SoftDeletes scope already applied to role names (#823).

### Fixed

- Deleting a role no longer cascades away every API key that still holds it: the admin (and AI) delete paths refuse while any key — active or revoked — references the role, with a translated count; bulk delete skips those roles and reports how many; an additive migration switches `api_keys.role_id` to `restrictOnDelete` (#833).
- Rolling back the `owner_id` API-key migration is refused (it would erase every recorded owner); restore a pre-upgrade backup instead. The restrict-on-delete migration is re-runnable after a partial failure (#833).
- API key IP allowlists accept and match IPv6 addresses and CIDRs; malformed entries are refused when creating a key.
- Install / seed: no default super-admin password outside `local` and `testing`; outside those envs the seeder creates an admin only with a strong non-default `INITIAL_SUPER_ADMIN_PASSWORD`; `externa:install` prompts or fails closed under `--no-interaction` instead of creating `superadmin@example.com` / `password` (#821).
- GraphQL: enable default max query depth (15) and max query complexity (2000), and disable introspection in production by default; all three remain overridable via `GRAPHQL_MAX_DEPTH`, `GRAPHQL_MAX_COMPLEXITY` and `LIGHTHOUSE_SECURITY_DISABLE_INTROSPECTION` (#819).
- Outbound SSRF: parse IPv4 the way curl does, refuse non-canonical spellings and invalid bracketed IPv6, unwrap/canonicalise IPv6 (including IPv4-mapped and IPv4-compatible forms), and pin every authorised request with `CURLOPT_CONNECT_TO` (`::ADDRESS:PORT`) instead of `CURLOPT_RESOLVE` — covering the AI fetcher, file import from URL, previously unpinned outbound webhooks and Slack notifier, deploy hooks, and OIDC discovery (#817, GHSA-mh7j-m248-pwj5).

### Added

- OAuth for remote MCP clients (#802 / #815): discovery and dynamic registration follow laravel/mcp (`Mcp::oauthRoutes()`, wire scope `mcp:use`). A connector registers at `/oauth/register` (governed: per-IP / IPv6-/64 rate limit, global cap, https/loopback redirects, blocked hosts, no URI fragments, dangerous schemes denylisted), finds the server through the `WWW-Authenticate` challenge of `/mcp` and the well-known documents, and gets a short-lived access token (1 hour, refresh tokens 30 days, rotated on use with RFC 9700 reuse detection) through the authorization code grant with PKCE `S256`. Consent maps `mcp:use` to a narrowed grant (role, API-key scopes, explicit collections) stored as an `api_keys` row; both doors share the same authorizer and re-check the owner's role and scopes at use time. Tokens carry audience (RFC 8707, `resource` required) and RFC 6750 errors. Admins can list, bulk-block and prune clients, and block a redirect host under Settings → MCP OAuth clients.
- Settings → Connected apps (#802 / #816), beside the API keys: the MCP clients you authorized, with their scopes, role, collections and last use, and Revoke. Revoking (and an admin block of the client) takes effect on the client's next call (`401 invalid_token`) and its next refresh (`invalid_grant`), withdraws codes it has not exchanged yet, and is logged (`oauth_revoked` / `oauth_client_blocked` in the `api-keys` log). Every user revokes their own clients, even after their AI access was removed; deactivating or deleting a user withdraws their clients' tokens along with their keys. The page stays reachable while OAuth is off so users can still revoke leftover grants.
- `users.public_id` UUID v7 (additive migration + `users:backfill-public-id`): exposed on REST MiniUser and GraphQL item user fields; bigint `id` kept deprecated for one window (#827).
- `settings.scope_ref` (additive migration + `settings:backfill-scope-ref`): instance rows use `''` so uniqueness never relies on NULL; `scope_id` dual-written for one release (#827).

### Changed

- Replace the local Socialite OIDC client with `qiick/laravel-oidc` `^1.0@beta` (1.0.0-beta.4): settings-backed provider, JIT, auto-link, SSO-only + break-glass, domain allowlist, button label; identity key is `(issuer, subject)` in `user_identities` (#827).
- `laravel/mcp` 1.1.2 → 1.2.1, ahead of OAuth for remote MCP clients (#802). Two effects on the `/mcp` endpoint: a request whose `Origin` header is neither `APP_URL` nor `localhost` is refused with `403` before authentication (DNS-rebinding protection; requests without an `Origin` header, which is what server-side clients send, are unaffected), and `ping` is answered only for clients on the legacy `initialize` handshake, so a 2026-07-28 client probes with `server/discover` instead. API keys, scopes and tools are unchanged.

## [1.5.24] - 2027-01-01

### Security

- **Browser sessions.** Improves browser session privacy for authenticated pages. [GHSA-33h8-jg62-6xh6](https://github.com/qiick-io/externa-core/security/advisories/GHSA-33h8-jg62-6xh6)
- **Account recovery.** Requires verified recovery addresses, sends verification for administrator-created accounts, and notifies both mailboxes when an address changes. [GHSA-9xfm-2fx6-7j8x](https://github.com/qiick-io/externa-core/security/advisories/GHSA-9xfm-2fx6-7j8x)

### Upgrade notes

- This patch adds no migration. Run `php artisan externa:upgrade --force` and restart the queue workers. See [the upgrade guide](UPGRADING.md#1524).

[1.5.24]: https://github.com/qiick-io/externa-core/compare/v1.5.23...v1.5.24

## [1.5.23] - 2026-12-31

### Security

- **CBOR decoding.** `spomky-labs/cbor-php` is updated from 3.4.3 to 3.4.5 for [GHSA-g5f9-xc77-6mhq](https://github.com/Spomky-Labs/cbor-php/security/advisories/GHSA-g5f9-xc77-6mhq) (PKSA-mrw2-86qh-r9n4, medium): maps nested through their keys made `decode()` take seconds and exhaust memory. Externa decodes CBOR from the browser during passkey registration and sign-in, through `web-auth/webauthn-lib`.
- **String helpers.** `nette/utils` is updated from 4.1.6 to 4.1.7 for [GHSA-hccp-p4jh-xqp3](https://github.com/nette/utils/security/advisories/GHSA-hccp-p4jh-xqp3) (PKSA-n1cr-865k-z8y6, low): `Strings::toAscii()` and `webalize()` took quadratic time on long input.
- **Markdown.** `league/commonmark` is updated from 2.11.1 to 2.12.0 for [GHSA-5gh6-chcf-gvwv](https://github.com/thephpleague/commonmark/security/advisories/GHSA-5gh6-chcf-gvwv) (PKSA-xfng-ksst-nh51): the Embed extension fetched an unlimited number of URLs per document. Externa does not use the Embed extension. On the server it renders Markdown only for emails, through Laravel's mail Markdown (CommonMark core and tables). The 2.11.2 to 2.12.0 parser fixes can change the HTML of unusual input in custom email templates, such as emphasis after rare Unicode whitespace, tabs inside inline links, or long runs of backticks.
- **Dates.** `nesbot/carbon` is updated from 3.16.0 to 3.17.0 for [GHSA-5cvh-686p-h46c](https://github.com/CarbonPHP/carbon/security/advisories/GHSA-5cvh-686p-h46c) (PKSA-b3p7-s4gx-q5h5) and [GHSA-3hfg-7jjg-93f8](https://github.com/CarbonPHP/carbon/security/advisories/GHSA-3hfg-7jjg-93f8) (PKSA-nd2j-dhbc-377c): parsing long localized dates and interval formats took quadratic CPU time. 3.17.0 also fixes [GHSA-wmq3-qcp5-6wrg](https://github.com/CarbonPHP/carbon/security/advisories/GHSA-wmq3-qcp5-6wrg) (`CarbonPeriod::__unserialize()`). Its other changes are locale and microsecond fixes in APIs that Externa does not call.

### Upgrade notes

- Dependency updates only (`spomky-labs/cbor-php`, `nette/utils`, `league/commonmark`, `nesbot/carbon`): no migration and no configuration change. See [the upgrade guide](UPGRADING.md#1523).

[1.5.23]: https://github.com/qiick-io/externa-core/compare/v1.5.22...v1.5.23

## [1.5.22] - 2026-12-31

### Security

- **Account recovery.** A sign-in with a recovery code, a password reset through the emailed link, a password set by an administrator (also through the assistant), `externa:reset-factors` and `externa:relink-sso` now end every browser session of the account and revoke the person's own API keys, with an `account_recovered` activity log entry. Keys from before 1.5.0 that Externa 1.4 may have given to a person from a shared integration stay active until an operator completes `php artisan externa:review-legacy-api-keys`. See [the upgrade guide](UPGRADING.md#api-keys-after-account-recovery).
- **Trusted proxies.** In production, a catch-all `TRUSTED_PROXIES` (`*`, `**`, `0.0.0.0/0`, `::/0` or any list covering public addresses) is reported at startup in the log, by `php artisan externa:check-trusted-proxies` and on the authentication and security settings page. Externa 1.6.0 will refuse to start with it. See [the upgrade guide](UPGRADING.md#catch-all-trusted_proxies).

### Added

- **`php artisan externa:review-legacy-api-keys`.** Lists the legacy API keys that account recovery keeps and records the operator's confirmation that none belongs to a shared integration.
- **`php artisan externa:check-trusted-proxies`.** Warns about catch-all proxy trust in production without blocking the deployment.

### Upgrade notes

- One additive migration: a nullable `legacy_review_key_hash` column on `api_keys`, filled for the active owned keys from before 1.5.0. No configuration or dependency changes. After the upgrade, review the legacy API keys and check `TRUSTED_PROXIES`, as described in [the upgrade guide](UPGRADING.md#1522).

[1.5.22]: https://github.com/qiick-io/externa-core/compare/v1.5.21...v1.5.22

## [1.5.21] - 2026-12-29

### Security

- Updated `livewire/livewire` to 4.4.14 to incorporate the fix for [GHSA-cj62-77f8-5j8p](https://github.com/livewire/livewire/security/advisories/GHSA-cj62-77f8-5j8p).

### Upgrade notes

- Deploy the release and run `php artisan externa:upgrade --force` as usual. This patch needs no additional upgrade steps.

[1.5.21]: https://github.com/qiick-io/externa-core/compare/v1.5.20...v1.5.21

## [1.5.12] - 2026-12-22

### Security

- Security: fixes GHSA-7r2f-jxr6-q53x
- Update `mtdowling/jmespath.php` to 2.11.0 and `phpseclib/phpseclib` to 4.0.5 for upstream security fixes. Update `hast-util-from-html` to 2.1.0 and `hast-util-raw` to 9.2.2 so the frontend resolves `parse5` 8.1.1 (GHSA-wp8c-jm64-5g84).

### Upgrade notes

- Sensitive administrative actions and account email changes now ask for recent password or passkey confirmation. Review delegated administrator roles and API key owners before upgrading. See [the upgrade guide](UPGRADING.md#1512).

[1.5.12]: https://github.com/qiick-io/externa-core/compare/v1.5.11...v1.5.12

## [1.5.11] - 2026-12-20

### Security

- Update the Composer packages that have security advisories, within the existing version constraints, so `composer audit` reports none: `amphp/http-server` 3.4.10, `guzzlehttp/guzzle` 7.19.1 (with `guzzlehttp/psr7` 2.13.8), `laravel/framework` 13.48.0, `laravel/mcp` 1.4.0, `laravel/pint` 1.33.0, `laravel/pulse` 1.12.0, `livewire/livewire` 4.4.13, `nesbot/carbon` 3.16.0, `nuwave/lighthouse` 6.79.0, `phpseclib/phpseclib` 4.0.4, `smalot/pdfparser` 2.15.0, `webonyx/graphql-php` 15.54.6 and the Symfony components (`html-sanitizer`, `http-foundation`, `http-kernel`, `mailer`, `mime`, `routing`, `serializer`, `error-handler` and the rest of the 8.2 line, 8.2.2). `npm audit` reports no vulnerabilities.

### Changed

- **Prepares the move to Argon2id password hashes.** Externa 1.6.0 hashes passwords with Argon2id. Laravel's default makes the bcrypt hasher throw on such a hash, so 1.5.10 and older cannot sign those users in. This patch registers a bcrypt-driver hasher that reads bcrypt and Argon2id hashes (an Argon2id hash is checked against the NFKC form of the password first and then the raw bytes, as 1.6.0 does) and refuses every other format, and `config/hashing.php` turns off rehashing at sign-in, so a hash is never rewritten. A password that NFKC changes can cost two Argon2id checks, so `auth.timebox_duration` (env `AUTH_TIMEBOX_DURATION`, default 500000 µs, up from Laravel's 200000) now holds every failed sign-in for at least that long, so timing does not show which accounts exist on typical hosts. It is a host-dependent floor, not a guarantee: on a slower host two checks can exceed it, so operators raise `AUTH_TIMEBOX_DURATION`. New passwords stay bcrypt and `BCRYPT_LIMIT` still applies. There is no schema change. Upgrade 1.5.x to 1.5.11 before 1.6.0, and roll 1.6.0 back to 1.5.11 only. See [the upgrade note](UPGRADING.md#1511).
- **MCP clients on protocol 2026-07-28 can no longer call `ping`.** `laravel/mcp` 1.4 follows the protocol (SEP-2575) and answers `ping` with 404 on that version; clients on earlier protocol versions are unaffected. The MCP endpoint also answers `403` to a request with an `Origin` header that is neither `APP_URL` nor listed in `mcp.allowed_origins`; `localhost`, `127.0.0.1` and `::1` origins are always allowed, whatever `APP_URL` and `mcp.allowed_origins` say, and requests without an `Origin` header (most non-browser clients) are not affected. Guzzle 7.19 and Laravel 13.48 tighten some defaults too (stricter redirect and URL handling); check the integrations that call outside services after upgrading.

## [1.5.10] - 2026-12-08

### Security

- Update Vite+ from 1.4.0 to 1.5.1 to fix GHSA-5qr3-w62x-jmwx (project-configured registry code execution).
- Update `spomky-labs/cbor-php`, `spomky-labs/pki-framework` and `web-auth/webauthn-lib` to patched releases to resolve passkey security advisories.

## [1.5.9] - 2026-12-04

### Security

- GHSA-vj65-r3fj-9943

## [1.5.8] - 2026-12-03

### Security

- GHSA-955g-rj4h-xhvj

## [1.5.7] - 2026-12-03

### Security

- GHSA-7rvj-q8x5-37h6: 1.5.7 is the installable release of the 1.5.6 fix.

### Fixed

- The package version in `composer.json` and `package.json` now matches the tag, so Packagist publishes the release (1.5.6 was skipped).

## [1.5.6] - 2026-12-03

### Security

- GHSA-7rvj-q8x5-37h6

## [1.5.5] - 2026-12-02

### Security

- Chat notifications and mentions on item threads only reach users who can read the item: collection subscribers outside the role's item filter or whose access was revoked no longer receive message excerpts, and a user outside the item filter can no longer be mentioned or offered in the mention autocomplete (GHSA-xpwj-q693-pc5w).
- The realtime chat channel of a direct thread requires the `can-show-chat` permission, as the HTTP routes do.

### Upgrade notes

- No migrations and no configuration changes. Run `php artisan externa:upgrade` as usual.

## [1.5.4] - 2026-12-02

### Security

- **Laravel security updates** (#877): `laravel/framework` 13.40.0 → 13.45.0 (GHSA-c25c-x5r7-2v5m and 15 more advisories, fixed in 13.44.1), `laravel/reverb` 1.12.0 → 1.14.0 (GHSA-7h55-x58f-7jm7 and 3 more), `laravel/fortify` 1.41.0 → 1.44.0 (GHSA-72pr-vgpx-x986).
- **PHP 8.4.28 required** (the 19 Nov 2026 security release): `composer.json` requires `^8.4.28` and the Docker image is based on `php:8.4.28-fpm-bookworm`.

### Fixed

- The activity log CSV / JSON export reads rows in chunks keyed on the id (`lazyByIdDesc()`), so `causer` and `subject` are eager-loaded (with the updated framework the old `cursor()` loop failed on lazy loading) and an activity logged while the export streams neither duplicates a row nor pushes one past the row limit.

### Upgrade notes

- No migrations and no configuration changes. Self-hosted installs on PHP below 8.4.28 must upgrade PHP first, because `composer install` refuses the update otherwise. Docker images pick it up from the new base image. Then run `php artisan externa:upgrade` as usual.
- **PHP 8.5:** `^8.4.28` also accepts PHP 8.5.12, but the matching security release on the 8.5 line is **8.5.13**; installs running PHP 8.5 should upgrade to 8.5.13 or later.
- **Multi-hop proxies:** with `TRUSTED_PROXIES=*`, Laravel 13.40 trusted every proxy address in `X-Forwarded-For`; Laravel 13.45 trusts only the immediate peer again (as the sample configuration assumes). Deployments behind more than one proxy hop should list their proxy IPs or CIDRs in `TRUSTED_PROXIES` explicitly, then check that client-IP-dependent rate limits and allowlists still see the real client address.

## [1.5.3] - 2026-11-29

### Security

- Read-only rich-text fields render stored HTML through the editor schema only.
- The public API returns user e-mail addresses only to callers (and API key owners) allowed to list users; notifier jobs keep their webhook URL and bot token out of logs and failed jobs.
- The Files API checks access to private files on update and delete, applies the project upload cap, and refuses images above 50 megapixels before decoding them.
- Item filters on a field the caller cannot read match nothing, and filters treat `%`, `_` and `!` in `_contains` literally, on REST, GraphQL, AI tools and admin exports.
- Adding a chat attachment to an item field requires the edit and file-create permissions and checks the field grant before creating the file.

## [1.5.2] - 2026-11-27

### Security

Backport the Composer advisory fixes from [#848](https://github.com/qiick-io/externa-core/pull/848). The lockfile also updates `symfony/http-foundation` to 8.1.13, as required by the patched HTTP Kernel. No functional changes.

| Package | Advisory | First fixed version | Locked version |
| --- | --- | --- | --- |
| `symfony/html-sanitizer` | [CVE-2026-133756](https://symfony.com/cve-2026-133756) / `PKSA-8dv1-1nwm-344v` | 8.1.12 | 8.1.13 |
| `symfony/http-kernel` | [CVE-2026-133743](https://symfony.com/cve-2026-133743) / `PKSA-k1tg-4k6j-w4xf` | 8.1.12 | 8.1.13 |
| `symfony/mailer` | [CVE-2026-133751](https://symfony.com/cve-2026-133751) / `PKSA-vqxj-j8fm-1q3k` | 8.1.12 | 8.1.12 |
| `symfony/mailer` | [CVE-2026-133755](https://symfony.com/cve-2026-133755) / `PKSA-9r8k-3vgs-8f3v` | 8.1.12 | 8.1.12 |
| `symfony/routing` | [CVE-2026-133746](https://symfony.com/cve-2026-133746) / `PKSA-pbtx-4qgh-mmkh` | 8.1.12 | 8.1.12 |
| `symfony/routing` | [CVE-2026-133754](https://symfony.com/cve-2026-133754) / `PKSA-2vy6-qchn-f13r` | 8.1.12 | 8.1.12 |
| `symfony/serializer` | [CVE-2026-133761](https://symfony.com/cve-2026-133761) / `PKSA-1b51-1qqv-synq` | 8.1.12 | 8.1.13 |
| `symfony/serializer` | [CVE-2026-133752](https://symfony.com/cve-2026-133752) / `PKSA-8kyx-1yw4-pbyj` | 8.1.12 | 8.1.13 |
| `web-auth/webauthn-lib` | [GHSA-rxc4-cg58-jrpw](https://github.com/web-auth/webauthn-framework/security/advisories/GHSA-rxc4-cg58-jrpw) / `PKSA-mstn-ywch-n48d` | 5.3.13 | 5.3.17 |
| `web-auth/webauthn-lib` | [GHSA-8gvp-8vj9-p3q7](https://github.com/web-auth/webauthn-framework/security/advisories/GHSA-8gvp-8vj9-p3q7) / `PKSA-cc3j-tk8g-4j9v` | 5.3.13 | 5.3.17 |
| `web-auth/webauthn-lib` | [GHSA-p8cj-mmjr-5c2m](https://github.com/web-auth/webauthn-framework/security/advisories/GHSA-p8cj-mmjr-5c2m) / `PKSA-2h5m-mtv3-857q` | 5.3.13 | 5.3.17 |
| `web-auth/webauthn-lib` | [GHSA-c9p6-r72h-rp3x](https://github.com/web-auth/webauthn-framework/security/advisories/GHSA-c9p6-r72h-rp3x) / `PKSA-ktqk-pv7f-ynkv` | 5.3.13 | 5.3.17 |
| `web-auth/webauthn-lib` | [GHSA-2jv3-c2vg-rhc4](https://github.com/web-auth/webauthn-framework/security/advisories/GHSA-2jv3-c2vg-rhc4) / `PKSA-f652-rtjq-ksry` | 5.3.13 | 5.3.17 |
| `web-auth/webauthn-lib` | [GHSA-p653-gg6c-rrjw](https://github.com/web-auth/webauthn-framework/security/advisories/GHSA-p653-gg6c-rrjw) / `PKSA-3yvx-trwt-wx7f` | 5.3.13 | 5.3.17 |

### Upgrade notes

- Follow the standard upgrade procedure. This patch requires no database migrations or configuration changes.

## [1.5.1] - 2026-11-22

### Upgrade notes

- Run `php artisan externa:upgrade` (or `php artisan migrate`) so `api_keys.role_id` switches from `cascadeOnDelete` to `restrictOnDelete`. No row data changes. Rolling back the older `owner_id` migration is refused: restore a pre-upgrade backup instead.

### Fixed

- Deleting a role no longer cascades away every API key that still holds it: the admin (and AI) delete paths refuse while any key — active or revoked — references the role, with a translated count; bulk delete skips those roles and reports how many; an additive migration switches `api_keys.role_id` to `restrictOnDelete` (#833).

## [1.5.0] - 2026-11-18

### Upgrade notes

- **AI write tools are on by default (#766):** after the upgrade, the in-app assistant can create and change collections, fields, items and files (each write still asks the user to approve it in the chat), and an API key with the `mcp:write` scope writes over MCP without in-app approval, once `AI_MCP_ENABLED=true`; for a read-only AI, add `AI_TOOLS_WRITE_ENABLED=false` to `.env`. What else to check before upgrading:
    - **Your `.env` may keep the old behaviour by itself.** An `.env` copied from the 1.4.0 `.env.example` has `AI_WRITE_TOOLS=false` and `AI_MCP_WRITE_ENABLED=false`, and those lines still win: such an install stays read-only until you delete them or set them to `true`. `AI_WRITE_TOOLS`, when present, takes precedence over `AI_TOOLS_WRITE_ENABLED`, as in 1.4.0.
    - **MCP writes no longer wait for approval.** In 1.4.0 every MCP write became a pending call in the "AI tool approvals" inbox. Now an `mcp:write` key is the consent and the write runs at once. An MCP client such as a chat connector asks before each call; an agent that drives a key headlessly does not. To keep the 1.4.0 approval gate, add `AI_MCP_WRITE_REQUIRES_APPROVAL=true`. `AI_MCP_WRITE_ENABLED=false` instead turns MCP writes off entirely.
    - **Destructive actions are off, even where 1.4.0 allowed them.** Deleting items, collections, fields or files, emptying the trash, rolling back an AI turn, and every change to users, roles or groups are now refused until you add `AI_TOOLS_DESTRUCTIVE_ENABLED=true`; then each one is approved one call at a time. An assistant that deleted items with approval in 1.4.0 now answers that it cannot. Changes to users, roles and groups never reach MCP.
    - **The allowlist now defaults to every write tool.** An empty `AI_TOOLS_WRITE_ALLOW` with no saved selection on Settings → AI write tools now allows every write tool (it allowed none). A list in `AI_TOOLS_WRITE_ALLOW` or a selection saved on that page still limits writes to exactly those tools, as before.
- **Breaking (API key IP allowlist):** a request from an address outside a key's `ip_allowlist` is now refused with **`403`** and `{"message": "API key is not allowed from this IP address.", "error": "ip_not_allowed"}`; it used to be `401`. A client that treats `401` as "the key is bad" and `403` as "the key may not do this" now sees the second. Unknown, expired and revoked keys stay `401`, now with `WWW-Authenticate: Bearer error="invalid_token"` and `{"message", "error": "invalid_token"}`, the message saying which of the three it is; a missing scope is `403` with `"error": "insufficient_scope"` and the `scope` it needed (#781).
- **MCP calls awaiting approval from before the upgrade are refused, not run:** a call an agent parked on 1.4.0 has no API key on record, so approving it after the upgrade returns "This MCP call has no API key on record…" and leaves it pending until it expires (`AI_TOOLS_APPROVAL_TTL`, default 15 minutes) or someone rejects it. Nothing is executed or dropped silently. Approve or reject open calls in Settings → AI tool approvals before upgrading, or ask the agent to send them again afterwards (#441).
- **API key permissions are migrated, not reset:** `php artisan externa:upgrade` (or `migrate`) rewrites every key's `read_only`, `files_scope` and MCP `scopes` into the new `<resource>:(read|write)` scopes and drops the two old columns (see Changed). Each key keeps exactly what it could do in 1.4.0, never more, so existing integrations keep working; revoked and expired keys stay revoked and expired. The migration is forward-only (#781).

### Added

- MCP schema tools (#766): `create_collection` (list or singleton), `create_field` and `update_field` (name, type, per-locale flag, settings such as required, validation and relations) and `reorder_fields`, so an agent can build a collection and then fill it with `create_item`. They run on the collection builder's own requests and actions, with the same validation as the UI. They need an `mcp:write` key with `collections:write`, and also the permission on the key's role and the collection inside the key's `collection_slugs`: the owner's permissions alone are not enough. The assistant's `ManageCollections` gains `reorder_fields`, and its create and field actions now use the same requests and actions; a collection whose slug is taken is refused instead of returning the existing one. A key's role has no grant on a collection created after the role was set up: grant it in Roles before the key writes items there.
- AI drafts in the item editor: an "AI draft" button turns a short brief into proposed values for the collection's text fields (structured output, checked against each field's rules; invalid values are left out and listed), previewed before they fill the unsaved form. Off by default (`AI_ITEM_DRAFTS`, `AI_ITEM_DRAFTS_MODEL`, `AI_ITEM_DRAFTS_MAX_TOKENS`); needs `can-use-ai`, the new `ai.draft` permission and create or update on the collection. Each draft is logged as an `ai_prompt` (surface `item_draft`, token usage, no content) and counts towards the daily prompt cap and token budget (#210).
- Opt-in structured logging: `LOG_CHANNEL=structured` (or `structured` in `LOG_STACK`) writes one JSON object per line to stderr with `request_id`, `user_id` / `api_key_id`, route, queued job class and attempt, environment and app version, and redacts authorization headers, cookies, tokens, passwords and secrets. Every response now carries an `X-Request-Id` header (a valid incoming id is kept, otherwise one is generated); the default `stack` output is unchanged (#209).
- AI model catalog (`config/ai-models.php`): curated models per provider with capabilities and a recommended / supported / deprecated status. The AI settings page lists the configured models and the catalog with status badges (models outside the catalog, such as `LOCAL_AI_MODEL`, stay allowed as "unverified"), saving the page while a configured model is deprecated adds a non-blocking warning, and `php artisan ai:models` prints the same overview (#370).
- Live Preview on the create form: the unsaved form state is validated, stripped by the field ACL and stashed for the preview token TTL (5 minutes) without creating an item; `GET /api/v1/preview` returns it like a draft item (`data.id` null, `meta.unsaved` true), and saving or leaving the form revokes the token (#368).
- API key tokens have a fleet-wide, scannable shape: new keys are issued as `ext_<live|test>_<id><secret>` (`live` in production, `test` elsewhere; an 8-character public id and a 32-character secret, base62). The list and the logs show only the public `ext_<env>_<id>` part, and only the SHA-256 of the whole token is stored. Keys issued before this release keep their `ek_` + 40 characters token and keep working unchanged; a secret scanner must look for both shapes, `^ext_(live|test)_[A-Za-z0-9]{40,}$` and `^ek_[A-Za-z0-9]{40}$`. Token-shaped values are redacted in the structured log, keeping the public prefix (#781).
- API key rotation (`POST /settings/api-keys/{apiKey}/rotate`): a new secret for the same key (same id, prefix, scopes and audit trail), shown once. The old secret keeps working for 24 hours (`API_KEY_ROTATION_GRACE_HOURS`) so the integration can switch without downtime; revoking the key ends that window at once, for both secrets. A `ek_` key rotates within its `ek_` shape; to move an integration to the new format, issue a new key (#781).
- API key expiry notice: seven days before a key expires (`API_KEY_EXPIRY_NOTICE_DAYS`), its owner, and its issuer when that is someone else, get a bell notification and a mail, once, from the daily `api-keys:notify-expiring` command. Keys also record the address they were last used from (`last_used_ip`), and every AI tool entry in the activity log names the API key that authorised it (`api_key_id`), including calls a human approved later. Creating, rotating and revoking a key is logged in the `api-keys` activity log (#781).

### Security

- AI tool approvals: two concurrent approve or reject clicks can no longer both decide (and run) the same call; the decision is one conditional update (#441).
- An approved MCP call runs under the API key that asked for it (new `pending_tool_calls.api_key_id`), so the key's role, `collection_slugs`, read-only and files scope still apply, and a key revoked or narrowed while the call waited cannot run it. An MCP call with no key on record (parked before the upgrade, or whose key row was deleted) is refused instead of running with the requester's full permissions (#441).
- Rejecting a pending tool call needs the same tool permission as approving it; the requester can still withdraw their own call (#441).
- AI tool approvals stay open to the requester on purpose: the requester is the human who owns the agent's API key, and a key cannot approve (approval is a signed-in, CSRF-protected admin action), so blocking it would leave a single-admin install unable to approve anything. Instead, the activity log entry of an approved call names the requester (causer), the `approver_id` and, new, `is_self_approval` (#441).
- Public API cost budget: a batch create, update or delete is charged once per entry (`API_COST_MUTATION` × the number of `items` / `ids`), so a 100-item batch costs like 100 writes, not one (#441).
- Deploy hooks: the delivery is pinned to the address the SSRF guard resolved (`CURLOPT_RESOLVE`), so a DNS change between the check and the request cannot reach a private host; publish-triggered builds wait 30 s and queue one delivery per hook, so a scheduled publish of N items no longer queues N builds per hook (#441).
- MCP: `/mcp` accepts only an owned API key (Bearer). The session-user path is gone: `/mcp` is outside the `web` group and exempt from CSRF, so it was unreachable and would have been unsafe to wire. Failed authentications are limited per IP (`AI_MCP_AUTH_FAILURES_PER_MINUTE`, default 20) before the per-key `throttle:mcp` (#441).
- Collections: restoring a revision needs the collection Update grant (a Read grant was enough), and restoring a trashed item, alone or in bulk, needs the item inside the actor's write filter (#710).
- AI daily budget: an optional per-user daily token budget (`AI_DAILY_TOKEN_BUDGET`, default 0 = off) next to the prompt cap (`AI_DAILY_PROMPT_LIMIT`); both now also cover field translation, which is logged as an AI prompt (field keys only) with its token usage, and today's usage shows under the AI composer when a limit is set. The chat route uses a named `ai` limiter (`AI_RATE_LIMIT_PER_MINUTE`, default 30; `AI_RATE_LIMIT_PER_DAY`, default 0 = off) (#275).
- Chat: a user with a collection grant on some collections no longer sees the others in the chat pickers and mention lists, and can no longer be mentioned in their item chats; chat now uses the collection policy's Read rule, like the item list (#703).
- Collections: "Save as copy" checks the create permission like creating an item: a `can-create-collections` inherited from a user group now counts (it gave a 403), and a role with collection grants needs the Create grant on the collection (an Update grant was enough) (#704).
- Roles and groups: the AI `ManageRoles` tool now follows the role policy like the admin UI, so it can no longer delete or rename locked system roles (`is_system`, `public`), also for a super-admin; restoring a trashed group that grants super-admin needs a super-admin on the web too, as it already did through AI. An update of the super-admin role that keeps its name (permissions or matrices only) is no longer refused with a 403 (#707).

### Changed

- AI tool defaults (#766): `AI_TOOLS_WRITE_ENABLED` and `AI_MCP_WRITE_ENABLED` default to `true`, the write allowlist defaults to every write tool, and destructive actions have their own switch, `AI_TOOLS_DESTRUCTIVE_ENABLED` (default `false`). The executor gates each call by the kind of its action (read, write or destructive) rather than by the tool as a whole. MCP writes run directly, destructive MCP calls park for approval, and `AI_MCP_WRITE_REQUIRES_APPROVAL=true` parks every MCP write. A tool refusal over MCP (`Error: …`) is now returned as an MCP error, not as a success. Saving Settings → AI write tools with every tool ticked stores "all", so tools added later are allowed too.
- API key permissions use the shared `<resource>:(read|write)` vocabulary: `collections`, `files` and `mcp`, where `write` implies `read`. The `read_only` flag and the `files_scope` setting are gone. The upgrade translates each key: `read_only` off becomes `collections:write`, on becomes `collections:read` and turns every other scope into its `:read` form; `files_scope` `all` becomes `files:write`, `read` becomes `files:read`, `none` (or any other value) gives no files access; `mcp:read` stays, `mcp:read` with `mcp:write` becomes `mcp:write`. Two edge cases resolve to the narrower reading, as 1.4.0 already enforced them: `read_only` with `files_scope` `all` becomes `files:read`, and `mcp:write` without `mcp:read` (which 1.4.0 refused at `/mcp`) gives no MCP access. A key left with no scopes is kept and refused on every request. New keys need at least one scope, and only scopes their creator holds; `collection_slugs` still narrows which collections a key reaches (#781).
- app-ui upgraded from v0.4.0 to v0.9.0 (#776): the synced qiick standards follow (local development no longer tied to one tool, AI writes on by default, the PHP quality floor), and the registry fixes come in.
    - List pagination stays compact at large page counts: first, last and the current page with its neighbours, gaps as ellipses; below `sm` it reads "Page 3 of 120". Page numbers and the row counter follow the UI language's number format.
    - Wide tables on small screens fade out on the side that hides columns, and their scroller is a named, keyboard-focusable region ("Scrollable table").
    - Dark mode status badges (`success`, `warning`) meet WCAG AA on popovers and muted rows.
- Local setup no longer assumes Laravel Herd: Vite's Wayfinder step runs `PHP_BINARY` or the `php` on PATH, Vite HTTPS uses laravel-vite-plugin's `VITE_DEV_SERVER_KEY` / `VITE_DEV_SERVER_CERT` instead of `HERD_SITE`, and `.env.example` / README describe Reverb via `php artisan reverb:start` with a neutral example key (#774).
- Larastan baseline down from 152 to 64 errors with type and annotation fixes only: Larastan now reads `Model::casts()` (`parseModelCastsMethod`), so `datetime` columns are typed as `CarbonImmutable` instead of string; model timestamps are documented as `CarbonImmutable`; a stub types the laravel/ai `Conversation` columns; the field-settings rules and normalization move into `App\Traits\NormalizesCollectionFieldSettingsTrait` so the AI settings pipeline no longer inherits request-only methods (#601).
- qiick standards pack and `@qiick` registry pinned to app-ui v0.4.0 (core and optional UI patterns; none adopted yet); the `confirmation` and `reasoning` overrides are gone, as both files match the registry again (#666).
- `.env.example` now documents every Externa setting read by `config/` (first super-admin, CORS origins, security headers, activity log, Git export author, hosted AI provider keys, …), and CI checks that new `env()` keys are documented (`npm run lint:env`) (#291).
- The frontend toolchain is Vite+ (`vite-plus` 1.4.0): `vp dev` / `vp build`, Oxlint for lint (the same rules as before, including jsx-a11y and externa's own rules for hard-coded UI text and admin paths) and Oxfmt for formatting, replacing ESLint and Prettier (#609). The qiick ratcheted rules run in Oxlint (`npm run lint:standards`, new `qiick-lint-baseline.json`). Contributors: run `npm ci` after pulling; editors use the Oxc extension instead of the ESLint and Prettier ones.
- `spatie/laravel-permission` 8 (from 7.4). Its only breaking change is that the `Role` and `Permission` contracts accept a `BackedEnum` in `findByName()` / `findOrCreate()`; externa's `Role` model does not override them, and the migrations and config are unchanged (#667). Run `composer install` after pulling.
- Tests run on Pest 5 (PHPUnit 13), with the Laravel and browser plugins at 5. Contributors: `composer install` after pulling (#611).
- Inertia 3 (`inertiajs/inertia-laravel` 3, `@inertiajs/react` 3). `config/inertia.php` follows the v3 layout (page settings under `pages`); the root template marks the title with `data-inertia`. `php artisan externa:upgrade` already clears the compiled views the new `@inertia` output needs. If you customised `config/inertia.php` or `resources/views/app.blade.php`, re-apply your changes on the new files (#611).
- TypeScript 7 (the Go-native compiler); `npm run types:check` is about ten times faster. Contributors: `npm ci` after pulling (#611).

### Fixed

- Sidebar toggle: its hover background and focus ring are no longer cut at the header's left edge, and its tooltip says what a click does ("Collapse sidebar" / "Expand sidebar") with the ⌘B / Ctrl+B shortcut; the header gains app-ui's `leading` slot for icon controls after the toggle (#776).
- Field list: a field dragged from a group up to the root list is restored to its pre-drag position before React reconciles, so the drop no longer fails with a `removeChild` `NotFoundError` (#762).
- Frontend build: the React Compiler now actually runs (`@vitejs/plugin-react` 6 ignores its old `babel` option; it now goes through `@rolldown/plugin-babel` with `reactCompilerPreset()`, like excubia-app), and the rich text toolbar reads its active marks with TipTap's `useEditorState`, so the Bold / Italic / … toggles follow the selection under memoization (#751).
- File manager: saving or replacing a file no longer empties its "where used" list in the detail panel (#758).
- `externa:upgrade --sync-upstream` works on a `composer create-project` install in its own repository: when the repository shares no history with upstream, the first sync links it at the installed version's tag (`git merge -s ours`, no file changes) before the normal merge, `--dry-run` shows that step, and a version without a tag stops with the manual command (#768).
- Field settings drawer: the duplicate-key error and the "Update settings for …" subtitle are translated (en, it, de), and the duplicate-key check no longer waits again from zero each time the drawer re-renders; the unreachable key-format message is gone, since the key is checked as its slug (#744).
- Preview as role: the "Preview failed" message is translated (en, it, de) and the request URL comes from the generated route helper (#744).
- Field forms, item table cells and field conditions no longer turn an object-valued setting or option into the text "[object Object]": non-scalar values fall back to the field's default (#671).
- Converting a field type on a large collection keeps only ids and values between the read and write phases, and writes chunk by chunk, instead of holding every item with its relations in memory (#441).
- The AI import status poll retries a failed check with backoff (4 s up to 30 s, five attempts) instead of stopping for good at the first network error (#441).
- The TypeScript SDK package builds itself on `npm pack` / `npm publish` (`prepack`) and declares its repository, so it can no longer be published without `dist/` (#441).
- Chat: deleting a message logs the chat's UUID as `chat_id` in the activity log instead of an integer cast of it (`0` or its leading digits) (#723).
- Item chat drawer: deleting your own message lowers the message count once with realtime on (the delete reply and its echo no longer both count it); a reaction toggled in another tab of the same user now shows in this one (the reaction request sends `X-Socket-ID` and the server skips only the tab that sent it); edit, add-to-field and attachments no longer assume a thread scope; the reset-on-open state is derived during render instead of in effects (#726).
- The Lucide icon picker test renders a small mocked catalog instead of all ~1,700 icons (about 0.1 s instead of up to 26 s under load) and checks the real catalog's names without rendering it (#734).
- Item editor: the activity log honours only the list page sizes (10, 20, 50, 100; default 10), so `?per_page=100000` no longer loads the whole log, and "Preview as…" without a role answers with a translated message (#738).
- Item editor: the stale-save guard keeps catching saves over a peer's newer version after the form remounts (discard, or fields → activity → fields), the published read-only banner and the revision toasts are translated, and the schedule requests use the Wayfinder route (#741).
- Collection form layouts: a tab or section label sent as a plain string is stored under the project's default content locale instead of failing with an error (the normalizer called a resolver method that does not exist) (#755).

## [1.4.0] - 2026-11-10

### Upgrade notes
- **Docker workers as www-data (#320):** existing bind-mounted `storage/` / `bootstrap/cache` volumes that were created as root may need a one-time `chown -R www-data:www-data storage bootstrap/cache` (or recreate the volume). The entrypoint still `chown`s when it starts as root.
- **Run `php artisan externa:upgrade`** (or `migrate` + `permissions:sync`). It now computes `files.effective_access` for existing files (no manual backfill), re-owns API keys created by deactivated users to the first active super-admin, and grants the built-in `admin` role the new `deploy.trigger` and `ai.prompts.manage` permissions (#434, #439).
- **AI write tools are denied by default** (#203): chat keeps the read actions of `Manage*` tools; writes need `AI_WRITE_TOOLS=true` plus the per-tool allowlist and human approval (#439).
- **Security headers are on by default** (#187): review `SECURITY_*` if you embed the admin in a frame or need a custom CSP.
- **PostgreSQL 15 or later** is required for the `collections_items_values` null-locale unique index (`NULLS NOT DISTINCT`, #278).
- **AI reasoning settings (#570):** the assistant asks real providers for medium reasoning effort. Tune or turn it off with `OPENAI_REASONING_EFFORT`, `ANTHROPIC_REASONING_EFFORT`, `GEMINI_REASONING_EFFORT` and `LOCAL_AI_REASONING_EFFORT` (unset = none). `AI_ASSISTANT_PROVIDER` picks the assistant's provider (default `local`) and `*_CONTEXT_WINDOW` sets the context size shown in the chat.
- **Removed packages (#520, #568):** `laravel/sail`, `@headlessui/react`, the unused Radix packages and the Wayfinder Vite plugin are gone; run `composer install` and `npm ci` after pulling.

### Security
- Symfony components updated to 8.1.11 for the 2026-11-04 advisories: HtmlSanitizer host-allowlist bypass (CVE-2026-118517) and `srcset` sanitising, Filesystem path-root handling, HttpFoundation, HttpKernel, Serializer, Routing and a YAML parse-time DoS. Composer and npm packages are refreshed within their ranges; dev tooling moves to Vitest 5 and jsdom 29 (#516).
- Secure-by-default install: registration off for fresh installs, IP throttle (5/min) on register/forgot/reset, passkeys limiter keyed on IP, Docker entrypoint refuses `change-me` DB passwords in production, safer `.env.example` (`APP_DEBUG=false`, webhook token guidance) (#272).
- Outbound webhooks send `X-Externa-Signature-V2` over `"{timestamp}.{body}"` (legacy `X-Externa-Signature` kept for one minor); inbound collection-import requires `X-AI-Webhook-Timestamp` within 300s, signs `"{timestamp}.{body}"`, and rejects replayed signatures (#273).
- Harden `SafeRemoteUrlValidator`: explicit CIDR denylist (CGNAT 100.64/10), DNS pin via `CURLOPT_RESOLVE`, DNS-pinned byte-capped downloads, generic user errors, OIDC discovery/endpoint SSRF checks (`OIDC_ALLOW_PRIVATE_HOSTS`) (#274).
- Run Horizon, Reverb, scheduler, Pulse and queue workers as `www-data` (via `setpriv`) instead of root in the production image entrypoint (#320).
- Bind API keys to an optional owner (`owner_id`) so effective access is key role ∩ scopes ∩ owner ACL; revoke keys when the owner is deactivated or deleted (#215).
- Add per-key `files_scope` (`none`|`read`|`all`) so scoped API keys can opt out of Files API access; migration defaults existing keys to `all`; response cache factors include the setting (#322).
- Add project Files upload allowlist (extensions/MIME) with SVG opt-in; hard floor still blocks executables/HTML/SSI even if listed (#327).
- Bump production npm deps for `follow-redirects` / `qs` audit findings (#341).
- **Files API:** on installs upgraded from 1.3.0, `GET /api/v1/files` no longer lists private files, or files in private folders, to roles without `read_private`; a file whose `effective_access` is not computed yet is hidden instead of treated as public (#434).
- **MCP authorization parity:** MCP resources and tools enforce the same collection, item, field and file permissions as the chat tools, plus the API key's `collection_slugs`, `files_scope` and `read_only`. `publish_item` and `tag_file` run through the AI tool executor (kill switch, allowlist, human approval) and the admin publish checks, so publishing no longer fires deploy hooks without approval (#435).
- **Security headers for the admin UI** (#187): `X-Content-Type-Options`, `X-Frame-Options`, `Referrer-Policy`, `Permissions-Policy` and a default `Content-Security-Policy` on web/Inertia responses (API, GraphQL and responses with their own CSP are skipped). Env keys: `SECURITY_HEADERS_ENABLED` (default `true`), `SECURITY_CSP`, `SECURITY_X_FRAME_OPTIONS` (default `DENY`), `SECURITY_REFERRER_POLICY` (default `strict-origin-when-cross-origin`), `SECURITY_PERMISSIONS_POLICY` (default `camera=(), microphone=(self), geolocation=(), payment=(), usb=()`).

### Added
- Optional first-party MCP server (`/mcp`, `laravel/mcp`): `AI_MCP_ENABLED` / `AI_MCP_WRITE_ENABLED`, owned API keys with `mcp:read`/`mcp:write` scopes, permission-aware tools/resources over the shared AI tool registry, dedicated `mcp` rate limiter; OAuth/Passport deferred (#121).
- Consistent admin empty states via shadcn `Empty` (`PageEmptyState`): icon, title, description, primary CTA, optional docs link; hide list chrome for no-records vs Clear filters for no-results (#234).
- Safe field type / translatable conversion for fields with existing content: documented conversion matrix (string↔textarea↔markdown, string→select, translatable flips), dry-run preview, chunked `externa:field-convert` artisan command, admin convert dialog, AI `convert_field` (approval-gated), activity log + `source=convert` revisions; historical revisions stay snapshots and restore adapts or rejects incompatible values (#220).
- Six built-in appearance theme presets (Teal default, Blue, Indigo, Violet, Rose, Slate) alongside optional custom brand hex, with AI-role override when the Violet preset or a violet-ish custom hex is selected (#243).
- Public CMS API batch item create/update/delete (`POST|PATCH|DELETE /api/v1/collections/{slug}/items/batch`) with `API_MAX_BATCH_SIZE` (default 100), atomic-per-item results, shared #269 write Actions, per-item activity log and existing `item.*` webhooks (no batch event types) (#125).
- Public REST/GraphQL system-column filters on items (`filter[id]`, `filter[created_at]`, `filter[updated_at]`, `filter[published_at]`) with typed operators and ISO-8601 datetime validation (#333).
- Public REST/GraphQL depth-1 relational filters (`filter[author.name][_eq]=…`); hard cap on join depth (422 above), related-collection readability gate (same as `?include=`), OpenAPI notes, and `API_COST_FILTER_RELATION` cost-budget interaction (#124).
- AppAssistant Agent Skills (`HasSkills` + `resources/skills/{collection-operations,collection-import,approvals}/SKILL.md`) loaded on demand via `LoadSkill` for CMS/operator playbooks; playbook texts are drafts for maintainer review (#181).
- File manager Flysystem disks for Google Cloud Storage (`FILES_DISK=gcs`) and Azure Blob (`FILES_DISK=azure`) via `spatie/laravel-google-cloud-storage` and `azure-oss/storage-blob-laravel`, with env keys, README notes, and Pest smoke coverage (#188).
- AppAssistant conversation context attachments: permission-filtered item/file picker, project-level saved prompts CRUD (`ai.prompts.manage`), and send-time AuthZ re-check so revoked access cannot leak into the model prompt (#195).
- Live Preview optional `as_of` token claim (max 90 days ahead): point-in-time overlay of scheduled `publish_at` drafts / hide after `unpublish_at`, admin “Preview at…” picker, and `GET /api/v1/preview` meta (`as_of`, `source`) (#222).
- Project deploy hooks (Vercel / Netlify / Cloudflare Pages / Forge): encrypted named URLs, `deploy.trigger` permission, admin Deploy button, optional deploy-on-publish, activity log, and last-run status (#196).
- Admin a11y phase 3: overlay focus restore (Sheet/Drawer/Dialog + file detail panel), Inertia `#main-content` focus after navigation, polite/assertive live announcements (toasts, notifications, AI final answer, empty-table status), targeted reduced-motion rules that keep Radix/vaul overlays unmounting, and scroll-padding for sticky toolbar/FAB (#254).
- Admin a11y phase 4 automation: `eslint-plugin-jsx-a11y` (errors on shared React, warnings on pages), Pest Browser axe smoke on key routes (required `browser` gate on code PRs), `npm run a11y:contrast` theme-token CI check, screen reader checklist, and third-party limits doc (#255).
- Server-side i18n: `lang/it.json` / `lang/de.json` for `__()` flash and validation strings, with Pest key parity coverage (#282).
- Prompt-injection and denied-permission Pest suite for chat + MCP (`tests/Feature/Ai/Security/*`) with scripted compromised-LLM driver, ≥20 payloads × roles × surfaces, audit/approval assertions, and SECURITY checklist link (#204).
- Human approval + audit log for AI tool calls: write/destructive tools denied by default (`AI_WRITE_TOOLS` kill switch + per-tool allowlist), chat `Approvable` for write actions, MCP `PendingToolCall` admin inbox (15m TTL), redacted `ai_tool` audit trail with retention prune (`ai:prune-tool-audit`) (#203).
- Shared permission-aware AI tool registry (`AiToolRegistryService` / `AiToolExecutorService`) with chat + MCP adapters, config gates (`ai.tools.*`), and AuthZ parity tests (#202).
- Admin a11y phase 2 controls: `html lang` sync on locale change, content-locale `lang` + flag text alternatives, native field-row button, required-field text marker, and expanded `a11y.*` icon-only labels (en/de/it) (#253).
- Admin a11y phase 2 foundations: `Icon` decorative-by-default semantics, translated dialog/sheet Close + sidebar toggle, unread/notifications names, and new `a11y.*` keys with locale parity coverage (#253).
- Add `@qiick/externa-sdk` TypeScript Public CMS client under `packages/sdk` (OpenAPI-generated types + CI freshness check); initial package version `0.1.0` (#119).
- Public CMS `sort` query param (REST CSV / GraphQL `[String!]`, max 3 keys, `-` = desc) for system `id`/`created_at`/`updated_at`/`published_at` and sortable fields; expose `published_at` on item payloads; indexes on `(collection_id, published_at|created_at|updated_at)` (#224).
- Add Vitest frontend unit runner and CI step for `resources/js` lib/hook tests (#285).
- Add Pest coverage for GraphQL write AuthZ, chat ownership routes, cleanup commands, and embedding job (#286).
- AI tool actions `ManageCollectionItems` `publish` and `ManageFiles` `tag` (write actions, approval required) (#435).
- File manager "Empty trash": a queued job permanently deletes every trashed file and folder and notifies the requester when done (`DELETE /files/trash`, `can-force-delete-files`) (#497).
- Files selection bar select-all (loaded files), Assistant conversation search by title (`GET /ai/conversations?q=`), and a rows-per-page select on admin lists (10 / 20 / 50 / 100, kept in `per_page`) (#480, #492, #505).
- The AI assistant opens as a side panel on the current page from the sidebar Assistant hover action or ⌘J / Ctrl+J; the floating button is removed and the panel links to the full page (#499, #503).
- Blue theme preset (Excubia's brand blue) (#508).
- AI answers show the model's reasoning (collapsed, "Thought for N s"), every tool call with its input, result or error, the sources it cited and the tokens used, live while streaming and again after a reload (#565, #566, #570, #572).
- Chat: a user card on author names and mentions (avatar, role, online status), reactions with a tooltip of who reacted, and pinned messages and reply quotes as clickable rows (#575, #576).
- Admin lists (users, groups, roles, API keys, permissions, activity log, jobs, pending tool calls) are server-driven data tables with sortable columns, faceted filters and row actions (#523, #526–#528, #530, #533, #535, #537, #561).
- Deleting a chat, a saved prompt or a message asks for confirmation (#522).

### Changed
- Shared UI helpers: `lib/http` (`parseError`/`assertOk`/`requestJson`), `lib/format` (bytes/initials/datetime-local), `useDebouncedServerSearch`; admin pages use Wayfinder instead of `lib/admin-routes`; shared `FieldDef`/`ItemRow`/`EchoInstance` types; re-enable `no-explicit-any` and lint against hard-coded admin paths (#284).
- Self-host Geist / Geist Mono via `@fontsource-variable/*` (Vite-bundled); drop Instrument Sans and `fonts.bunny.net` from the admin shell; apply `font-mono` to obvious slugs, IDs, API paths, and versions (#228).
- Replace hand-styled native `<select>` with shadcn `NativeSelect` (activity-log filters, role form, item filters, field settings, layout editor, blocks/m2a, chat drawer) (#232).
- Sidebar brand active state uses teal `--sidebar-accent*` tokens with de-emphasized inactive items (`ink-600`), a 3px teal left bar on `data-[active=true]`, and settings secondary nav aligned to `SidebarMenu` / `SidebarGroupLabel` styling (#238).
- Lucide-only icon cleanup: replace hand-drawn multi-select chevron with `ChevronsUpDown`, switch the icon picker to `lucide-react/dynamic` (`DynamicIcon`, no full `icons` map), upgrade `lucide-react` to ^1.61, and replace `react-file-icon` with Lucide `File*` glyphs on a muted tile (#241).
- Unified violet `ai` theme tokens (`--ai` / `--ai-hover` / `--ai-foreground` / `--ai-bg` / `--ai-text` / `--ai-border`) for all AI surfaces; Button/Badge `ai` variants; replace orange/rose/amber AI accents on sidebar Assistant, FAB, translate beam, and Sparkles icons (#242).
- Admin table conventions: muted uppercase `TableHead`, shadcn `Pagination` for Laravel link rows, `TablePanel` without extra border, combined name+slug cells, `tabular-nums` on numeric columns, and remaining raw tables migrated to `Table*` (#236).
- Item-edit form column capped at `max-w-3xl`; short inputs (number, color, date, slug) default to half-width / content-sized controls; section titles use small muted semibold; published readonly fields use a distinct muted style (not 50% opacity); API key creation opens in a Dialog from the header primary button (#237).
- Replace hand-rolled appearance tabs, color+hex fields, sidebar unread pills, and password strength bar with shadcn `ToggleGroup`, `InputGroup`, `SidebarMenuBadge`/`Badge`, and `Progress`; drop `@headlessui/react` Transition in favour of `tw-animate-css`; auth split panel uses `bg-ink-950`; delete unused starter `welcome.tsx` (#239).
- Replace arbitrary sub-12px / rem font sizes with `text-xs` (and scale tokens) in page code; tighten off-scale spacing toward 2/3/4/6/8/12; add `scripts/check-ui-tokens.mjs` guardrail for arbitrary `text-[…]`, raw palette classes, and `#hex` in `className` outside `components/ui` (#240).
- Wrap remaining `withMessages` / `abort` user-facing literals in `__()`; AI/admin UI `t()` coverage, locale-aware dates/numbers, speech + `document.documentElement.lang` follow app locale (#282).
- Boolean ("Toggle") item fields and appearance sidebar module toggles use shadcn `Switch`; `radio_group` item fields use shadcn `RadioGroup` instead of native radios (#233).
- Destructive and unsaved-changes confirms use shadcn `AlertDialog` (overlay `--overlay` token); irreversible collection force-delete requires typing the collection name (#230).
- Collection create/edit drawer, field settings form, and dynamic item fields use shadcn `Field*` / `FieldError` with `aria-invalid` / `aria-describedby` (#231).
- Admin users/groups drawers, API keys, and roles form use shadcn `Field*` with `aria-invalid` / `aria-describedby`; role permission groups use `FieldSet` (#231).
- Remaining settings forms (appearance, project tabs, delete-user, two-factor setup) use shadcn `Field*` with `aria-invalid` / `aria-describedby` (#231).
- Bump `laravel/mcp` to `^1.1.2` (GHSA-m25c-38v7-94p8), `laravel/boost` to 2.10.4, `laravel/framework` to 13.39.0, and `laravel/wayfinder` to 0.1.23 (#375).
- Calm destructive row/bulk actions (outline/ghost), shared collections/items row menu pattern, and button size scale (`sm`/`default`/`lg`/`icon`/`icon-sm`) (#229).
- Settings profile and security password forms use shadcn `Field*` with `aria-invalid` / `aria-describedby` (#231).
- Admin a11y foundations: CONTRIBUTING rules, contrast pair table, zoom-safe viewport guard, skip/`main` on auth card+split layouts, light `--ring` teal-500 for 3:1 (#252).
- Admin a11y landmarks polish: real `<nav aria-label>` in sidebar (desktop + mobile Sheet) and header variant, labelled file-detail/chat asides, translated breadcrumb + item-chat drawer names (#252).
- Auth forms use shadcn `Field` / `FieldLabel` / `FieldError` with `aria-invalid` + `aria-describedby` and `noValidate` (#231).
- Semantic status Badge/Alert variants (`success`/`warning`/`info`/`muted`) and replace hardcoded green/emerald/amber/red status surfaces with theme tokens (#235).
- Faster PR → `develop` CI: path-aware stubs for required checks; Pest PHP 8.4-only + Vitest on code PRs; full matrix + browser on push/`main`/nightly (#381).
- Scale chat hub and file transforms: shared `FileTransformUrlBuilder`, SQL-scoped/paginated hub listing with eager item labels, queued chat notifications with JSON-contains subscriber lookup, bulk `collections_items_values` inserts (#280).
- Extract shared `MiniUserMapper` for Public API `user_created` / `user_updated` payloads (#338).
- Move job-monitor and AI conversation DB access out of controllers into `JobMonitorQueryService` / `AiConversationMutationService` (#334).
- Rename legacy `App\Services` classes to `*Service` suffix; empty Arch Services ignore list (#336).
- Stream SHA-256 hashing for file uploads and chunk finalize (`hash_file` / `hash_update`) so large files are not loaded into a PHP string for hashing (#189).
- Denormalize `files.effective_access` (with backfill command) so file list AuthZ no longer loads the full tree (#186).
- Route web, REST, GraphQL, AI, import, chat, revision restore, and publish through shared `CreateCollectionItemAction` / `UpdateCollectionItemAction` so validation and draft versioning stay in parity (#269).
- Bump `laravel/ai` constraint to `^1.1` (resolved v1.3.0) (#180).
- Harden CI: parallel Pest, shared Vite artifact, caches, concurrency/timeouts, SHA-pinned actions, Dependabot, hard browser gate (#289).
- `check-ui-tokens` fails on stale baseline entries, so allowances for fixed raw palette and hex usage cannot hide a later regression (#452).
- New `--primary-hover` token for primary button and link-badge hover (AA in light and dark) (#449).
- Theme presets now only define brand colours over one shared base in `config/theme-presets.php`; the appearance preview reads them from the server (no client copy); the dark shell is two-tone again (sidebar `ink-900` over `ink-950` content) and the `app.css` fallbacks match the default preset (#506–#509).
- Admin layout pass: framed content panel with flat tables (lists, dashboard cards, chat and assistant hubs), sticky table headers, a three-area list footer (range, pages, rows per page), dashboard tabs as a header segmented control, and the chat and assistant pages on one shared layout with one composer (#484–#487, #493–#505).
- Controls follow one size scale (24 / 32 / 40) and one field focus style; selection bars show count and select-all on the left and icon actions on the right; activity log date filters use one range picker; settings group the AI pages under "AI" (#462, #472, #489–#492, #508).
- Sidebar and settings nav: full-height active bar with square left corners and a theme-primary Assistant item; groups list shows an initials avatar and member avatars; activity log filters use one responsive grid with the export menu in the header (#463, #466, #473, #478, #479, #481).
- The files grid loads more files automatically while scrolling, 48 per page; the Load more button stays as a fallback (#514).
- The admin UI is rebuilt on standard shadcn/ui and AI Elements: pickers and autocompletes on Command, lists on Item, forms on Field, toggles on Toggle, loaders on Spinner/Skeleton/Empty, chats on Message, Bubble, Message Scroller and Attachment; nine primitives re-pulled from current shadcn (#517–#580).
- Success messages appear as a short message at the top centre; errors, warnings and info as top-right notifications; form validation errors show under their fields (#519).
- Avatars: per-user colours on the shadcn avatar, presence as a badge at the bottom right everywhere (green online, grey offline, red only when the realtime connection is lost), groups show three members and +N (#545, #560).
- Dashboard views are routed tabs with stat cards and chart containers (#517, #542).
- File and folder cards are square: the preview fills the card edge to edge on the image's focal point, with one row below for the name, a tags hover card and a ⋮ menu with the same actions as right-click; the grid shows two columns on phones and cards of at least 15rem elsewhere. The details panel sets an image's focal point by clicking its preview (arrow keys nudge it); the unused Translate X / Translate Y / Scale fields are gone from the panel (#583, #584, #592, #596).
- Every admin table uses one 41px row height with small avatars and row actions, and sortable column headers match the plain ones (#585, #586).
- Every remaining hard-coded admin string is translated (en/it/de), and colours come only from theme tokens: folders and favourites use their own amber tokens, and the light-mode success, warning and info colours are one step darker so status badges meet WCAG AA (#593, #595).
- Contributor rules come from the qiick standards pack (agent files, architecture tests, strict Eloquent models outside production, knip, and ratchets for Larastan, untranslated strings and raw colours), checked in CI together with the app-ui registry drift check (#588, #594).
- The AI assistant and chat pages render through the shared @qiick registry components (chat layout, answer parts, mentions), and hand-built controls (emoji grid, icon picker, pagination, conversation rows, markdown tables, empty and loading states, native tooltips) use the standard shadcn components (#603, #606, #607).
- Assistant answers show each tool call as one line with a sentence ("List collections", "Searched the web") and the record it works on, never its JSON; several calls fold into "Done in N steps", and reasoning and sources are lines of the same trace (#615).
- The assistant's reasoning opens while the model thinks and closes to "Thought for N seconds" when it finishes; once you open or close it, your choice stays (#621).
- A write the assistant wants to make waits on one approval card with the call in words: Approve takes the brand colour for a write and turns red only when the call deletes data, and no follow-up suggestions show until you decide (#619).

### Fixed
- AI import-job polling cancels on unmount/new job and pauses while the tab is hidden; theme prefers-color-scheme listener binds once and can be torn down (#284).
- Axe smoke: Playwright `inDarkMode`/`inLightMode` first paint + sync `color-scheme` with `.dark` (CSS + boot script); underline uses `decoration-muted-foreground`; dashboard overflow panels are named `region` landmarks with `tabIndex={0}` (scrollable-region-focusable) (#255).
- Dark primary button AA: `.dark` `--primary-foreground` uses dark brand fg / ink-950 (not light `#fff`); placeholder opacity 1; darker dark `--muted-foreground` (ink-200) for axe smoke (#255).
- Visible focus ring (offset, full-opacity `--ring` teal-600/teal-400) and 3:1 `--input` (ink-400/500) borders on shadcn UI controls, item-form chrome, and password affordances (WCAG 1.4.11 / 2.4.7) (#227).
- Wrap chat message create, direct-chat create, bulk item actions, kanban rank shifts, and AI collection duplicate in transactions/`lockForUpdate`; authorize bulk items before mutate; report (not 500) broadcast failures after a saved write; Postgres `collections_items_values` unique uses `NULLS NOT DISTINCT` with dedupe (#278).
- Stabilize Browser Pest suite waits/selectors and clear ProjectSettings memo between tests (#345).
- Add job timeouts/retries/`failed()` notifications and `report()` on soft-fail catches; make embedding job unique (#279).
- Make scheduled publish atomic (`lockForUpdate` + transaction) and prevent schedule command overlap (#270).
- Fix flaky `ImportRemoteJsonTest` on PostgreSQL by selecting the imported item by slug (#331).
- Security headers allow AI chat voice input (`microphone=(self)`) and image/video previews from the configured files disk (S3 / GCS / Azure / CDN origin in `media-src` and `img-src`); in local dev the Vite origin, including Herd HTTPS, is read from `public/hot` (#440).
- AI chat: `Manage*` tools are available again for their read actions while AI write tools are off (#439).
- API keys: the `owner_id` backfill no longer assigns a key to a deactivated creator, so existing keys keep working after the upgrade (#439).
- Relational API filters (`filter[relation.field]`) work on PostgreSQL and MySQL/MariaDB: many-to-one no longer fails with `text = bigint`; many-to-many and one-to-many match the exact related id and check every linked item (#436).
- Appearance settings: the theme preset picker and live preview are back, saving keeps the selected preset, a custom brand colour is stored only when set, and the preview keeps the dark palette in dark mode (#437).
- Focus ring and focused input border stay at least 3:1 when the custom brand colour has low contrast; otherwise the teal ring is used (#453).
- Restored work that stale squash merges had reverted (#449, #452, #457): sidebar `<nav aria-label>` landmark and violet AI accent on the Assistant item; shared empty states (collections, users, API keys, roles, items, file grid); collections table name/slug cell; settings save bar status announcements; full-opacity focus ring on colour fields; appearance `ToggleGroup` and `ink-950` auth panel; Assistant context picker; item form field sizing and read-only style; translated a11y labels; `lucide-react` ^1.61 without `react-file-icon`; `is/has/can` boolean method names (guarded by an Arch test).
- Collection row menu: "Delete" opens the confirm dialog instead of navigating into the collection (#438).
- CI: the full browser suite completes (no silent 20-minute hang), a failing `assets` job fails the required checks, and `resources/skills/**` changes run the full gate (#438).
- Select menus flip upward near the window edge and drop the dark tinted trigger background; file thumbnails that fail to load fall back to the type icon; user menu labels, the deploy-on-publish switch and AI tools checkboxes are aligned (#482, #483, #495, #496, #508).
- Files multi-select keeps every ticked file; Ask AI entry points are disabled while AI is offline, with provider-neutral copy; the item edit sub-header stays steady; the collections list shows name, slug and description columns again (#464, #465, #476, #477, #488).
- `externa:upgrade` also clears the cached GraphQL schema (`lighthouse:clear-cache`), so the new GraphQL sort and filter arguments work right after an in-place upgrade (#510).
- Items can be created from the admin on collections with versioning enabled; the create form was read-only with no Save button (#512).
- GraphQL `item`, `createItem` and `updateItem` return `created_at` / `updated_at` instead of a DateTime error (#511).
- The files grid scrolls on short windows instead of clipping the last rows, and uploading, moving or deleting files keeps the loaded files instead of resetting to the first page (#514).
- Form field controls fill their field width (#555); item form tabs keep every field mounted, so switching tabs no longer loses input (#540).
- The 404 page gets the app props and renders inside the app shell; the error boundary uses the shared empty state (#544).
- The selected file's outline is no longer cut by the files grid (#574).
- Chat photos fill their bubble and the caption wraps inside it; reactions under the last message are no longer cut off (#582).
- The user and group pickers have an accessible name (#586).
- The dashboard's storage-per-disk card no longer fails with a server error (#589).
- On a phone the chat shows either the conversation list or the open thread, not both squeezed side by side (#590).
- Accessibility sweep fixes: sidebar label contrast, 24px checkbox targets, matching accessible names on collection rows and date-range pickers, focusable scroll regions; list filters wrap on phones and input groups are transparent in dark mode (#591).
- Breadcrumbs, page titles, placeholders, confirm buttons, item filter operators and other labels are translated in Italian and German; a lint rule now catches untranslated UI props (#602, #605).
- Recomputing file access no longer queries each file one by one (#604).
- The Chat hub's Private tab no longer fails when you have two or more direct chats (#623).
- The Chat hub's Collection badge counts only chats of collections you can read, so it never shows a number over an empty list (#625).

## [1.3.0] - 2026-10-24

### Security

- Public API key scopes (`collection_slugs`, `read_only`) are enforced in `CollectionPermissionEnforcer` (including relation `?include=` hydration) and partition REST/GraphQL response cache keys so scoped keys cannot reuse a wider key’s cached payload; `read_only` also blocks Files API writes via the shared `ApiKey::allowsAction()` gate
- Raise `laravel/framework` Composer floor to `^13.29` (GHSA-f9x3-7vq9-cph6; lock already on 13.33.x) (#217)
- Bump `livewire/livewire` 4.4.5 → 4.4.8 (GHSA-mhf7-xp6r-6qrc, via `laravel/pulse`), dev-only `zod` 4.6.7 and `fast-uri` 3.1.9; resync `composer.lock` content-hash (#276)
- SSRF guard on outbound webhook / Slack notifier URLs (save + delivery, no redirects); opt-in `WEBHOOKS_ALLOW_PRIVATE_HOSTS` (default false). Upload MIME allowlist + magic-byte checks via `MimeTypeValidator` on file manager, chunked upload, Public API, chat, and AI attachments (#118)
- Optional Public API cost budget (`API_COST_LIMIT`, default off), GraphQL depth/complexity env caps (`GRAPHQL_MAX_DEPTH` / `GRAPHQL_MAX_COMPLEXITY`, default off), and payload caps (`API_MAX_BODY_BYTES`, `API_MAX_PER_PAGE`) stacked with existing `throttle:api` + per-key limits (#113)
- `php artisan ai:rotate-webhook-token` with optional grace window (`AI_WEBHOOK_TOKEN_PREVIOUS` / `AI_WEBHOOK_TOKEN_PREVIOUS_EXPIRES_AT`); collection-import webhook HMAC fails closed when no token is configured (no local unsigned bypass) (#207)
- Only super-admins can grant the super-admin role/groups or edit, delete and restore super-admin users and groups (web, bulk and AI tools) (GHSA-j87m-4qvv-5qgg)
- Admin collection item actions require a matching per-collection grant when the actor already has any collection permission grants; Spatie-only admins unchanged (GHSA-j7vc-w5wj-mx3x)
- Deny SSI/markup upload extensions (`.shtml`, `.shtm`, `.xml`, `.xhtml`, `.xht`, `.mht`, `.xsl`, `.svgz`); sandbox CSP on Docker nginx `/storage/` (GHSA-2mwj-jgfg-c694)

### Fixed

- Scheduled publish failures (approval invalidated after schedule, promote errors) persist on the item, notify editors/approvers, emit `item.publish_failed`, and warn when editing an approved scheduled draft resets approval (#221)
- Public API `PATCH /items/{id}` and GraphQL `updateItem` keep omitted fields and locales instead of wiping them; item value sync is now atomic (#268)
- `TRUSTED_PROXIES` is now applied (`config/trustedproxy.php`): client IP, HTTPS detection, rate limits and API key IP allowlists work behind a reverse proxy (#271)
- Reject `type` / `translatable` changes on fields that already have stored values (admin + AI); lock Translatable checkbox in the field form (#219)

### Added
- Community profile: Code of Conduct, PR template, and feature-request issue form (#332).

- Optional API key scopes: collection slug allowlist + `read_only` (effective access = role ACL ∩ key scopes; null/empty scopes keep legacy behaviour) for REST + GraphQL; admin create form fields (#116)
- Table-driven AuthZ regression Pest datasets for collection CRUD × actors, published/draft item filters, file public/private/inherited access, `include=files`, GraphQL read, and `EffectivePermissionResolver` / `FilePermissionGuard` matrices (#114)

### Changed

- Split project settings into dedicated sections (General, Localization, Authentication & Security, Content, Files & Media, API, Integrations, Sidebar) with per-section routes and saves; CORS cache cleared only on API save (#201)
- Weekly scheduled + manual `workflow_dispatch` runs for dependency audits (`audit.yml`); document thresholds in `SECURITY.md` (#184)
- Codice Perfetto naming: custom Enums/Events/Traits use explicit role suffixes (`*Enum`, `*Event`, `*Trait`); Pest `NamingArchitectureTest` + streamlined `.cursor/` rules pack; `AGENTS.md` / `CLAUDE.md` documentation standard (#260)
- Externa mark v3 (bow-tie) assets and admin colour defaults: primary `#0E7C86` (light) / `#1A95A2` (dark), focus rings and chart accents from the v3 teal scale; favicon links cache-busted with `?v=3` (#258)
- Public REST item lists batch-prewarm `?include=` relation targets once per response (`RelationIncludeHydrator::prewarm`) so depth-1 query count stays flat as parent N grows (#112)
- Memoize `ProjectSettings::raw()` for the request (singleton binding) so admin/Public item lists stop re-querying the `settings` table once per parent row (#117)
- Audit raw SQL call sites (`whereRaw` / `selectRaw` / `DB::select` / …); inline `// raw-sql: reviewed` markers; PHPStan disallow via `spaze/phpstan-disallowed-calls` with a reviewed-file allowlist (#208)
- Public API response cache: env `PUBLIC_API_CACHE_TTL` (default 120), per-epoch hit/miss counters, last-flush actor/time on Performance settings (#115)

### Upgrade notes

- **Breaking (`AI_WEBHOOK_TOKEN` required):** `POST /ai/webhooks/collection-import` fails closed when no token is configured (including local — the previous unsigned local bypass is gone). Set a non-empty `AI_WEBHOOK_TOKEN` in every environment that receives collection-import webhooks before upgrading. Rotate with `php artisan ai:rotate-webhook-token --grace=24h [--write-env] [--show]`; optional grace uses `AI_WEBHOOK_TOKEN_PREVIOUS` + `AI_WEBHOOK_TOKEN_PREVIOUS_EXPIRES_AT`. After `.env` changes: `php artisan config:clear` (or rebuild config cache) and restart workers/containers (#207 / #297).
- **Breaking (webhooks / Slack SSRF):** outbound webhook and Slack notifier URLs that resolve to loopback, RFC1918, link-local, or other reserved hosts are **rejected on save and again at delivery** when `WEBHOOKS_ALLOW_PRIVATE_HOSTS` is `false` (the default). Delivery also refuses HTTP redirects. Self-hosted LAN targets (e.g. n8n on a private IP) must set `WEBHOOKS_ALLOW_PRIVATE_HOSTS=true` in `.env` and clear config cache (`php artisan config:clear` / `config:cache`). Public HTTPS receivers need no change (#118 / #267).
- **Breaking (uploads):** after the extension denylist, uploads must sniff to a MIME in `config/files.php` `upload_allowed_mimes`, with magic-byte checks for claimed formats. **SVG, JSON, XML, and `.shtml` are not on the allowlist** (and SVG/HTML remain extension-denied). Operators who previously stored those types via File Manager / Public API / chat→Files / AI attachments need an alternate pipeline or an allowlist extension in `config/files.php` (#118 / #267).
- **New optional env vars (defaults keep prior behaviour when unset):** `API_COST_LIMIT`, `GRAPHQL_MAX_DEPTH`, `GRAPHQL_MAX_COMPLEXITY`, `API_MAX_BODY_BYTES`, `API_MAX_PER_PAGE`, `PUBLIC_API_CACHE_TTL` (default `120`), `TRUSTED_PROXIES`, `WEBHOOKS_ALLOW_PRIVATE_HOSTS` (default `false`), `AI_WEBHOOK_TOKEN_PREVIOUS`, `AI_WEBHOOK_TOKEN_PREVIOUS_EXPIRES_AT` (#113 / #115 / #118 / #207 / #271).
- **Behaviour (project settings routes):** `/settings/project` is split into dedicated sections with their own `GET`/`PUT` routes (General, Localization, Authentication & Security, Content, Files & Media, API, Integrations, plus Appearance sidebar). Setting **keys and stored values are unchanged**; permission remains `CanManageProjectSettings`. Update bookmarks, runbooks, and any automation that POSTed the old monolithic form to the matching section endpoints. CORS public-origins cache is cleared **only** on the API section save (#201 / #304).
- **Behaviour (authz — super-admin grants):** only existing super-admins may grant the super-admin role/groups or create/update/delete/restore super-admin users and groups (admin web, bulk actions, and AI tools). Delegated user/group managers without super-admin can no longer escalate or manage those principals (#307).
- **Behaviour (authz — collection grants):** when an admin already has any `collection_permissions` rows, item actions require a matching per-collection grant (fail closed). Spatie-only admins with no collection grants keep prior behaviour. Collection index hides collections without Read (#312).
- **Upgrade steps (source):** merge or check out the `v1.3.0` tag → `composer install` → `npm ci` && `npm run build` → `php artisan migrate` → set `AI_WEBHOOK_TOKEN` (and any optional caps above) → `php artisan optimize:clear` → restart queue/scheduler/Horizon. **Docker:** pull `ghcr.io/qiick-io/externa-core:1.3.0` (or `latest`); confirm `.dockerignore` excludes `/backups`, `/storage/app/*`, agent tooling dirs, and compose bake files so `docker build` does not ship local data (#294).

## [1.2.3] - 2026-10-22

### Security

- Security hardening of user-uploaded content responses (item chat attachments and Public API file content) and of Live Preview access control. See the security advisories [GHSA-wrg8-3xp4-qq8h](https://github.com/qiick-io/externa-core/security/advisories/GHSA-wrg8-3xp4-qq8h), [GHSA-6v82-w58h-mhqq](https://github.com/qiick-io/externa-core/security/advisories/GHSA-6v82-w58h-mhqq) and [GHSA-946v-wjmm-rvc2](https://github.com/qiick-io/externa-core/security/advisories/GHSA-946v-wjmm-rvc2). All users should upgrade.

### Changed

- Chat attachments: default maximum upload size is now **25 MiB** (`chat_max_upload_bytes`; previously unlimited). Raise it in Project settings if you need larger files.
- Chat attachments and Public API file content are now served as downloads (`Content-Disposition: attachment`) unless the file is a JPEG, PNG, GIF or WebP image, which still displays inline. Responses carry stricter security headers.
- Item-form chat attachments (upload and show) now require the `can-show-chat` permission and the Chat sidebar module to be enabled, in addition to `can-show-collections`.
- Live Preview links are bound to the user who generated them and are valid for **5 minutes** (was 15).

### Upgrade notes

- Source installs: merge or check out the `v1.2.3` tag, then run `composer install` and `php artisan optimize:clear`. Docker: pull `ghcr.io/qiick-io/externa-core:1.2.3` (or `latest`).
- Live Preview links generated before the upgrade stop working (403); reopen the preview from the item form to get a new link. Headless starters that cache preview URLs should request a fresh one.
- Users who attach files from the item form but lack `can-show-chat` need that permission, with the Chat module enabled, to keep doing so.
- Existing non-image files are now served as downloads; their links keep working but they no longer open in the browser tab.

## [1.2.2] - 2026-10-22

### Fixed

- `externa:install`: preserve or generate `APP_KEY` after rewriting `.env`, apply the selected stack to runtime config before migrate (minimal profile no longer needs Redis), and retry SQLite migrate after a clean reset when `--force` hits a half-applied DB (#245, #249)

### Security

- Official Docker image: pin base to `php:8.4.27-fpm-bookworm` and harden `docker/php/php.ini` (`session.upload_progress.enabled=0`, `session.use_strict_mode=1`, body/multipart limits matching nginx 100M) for CVE-2026-109618 / CVE-2026-109619 (#216). Composer `php` constraint raised to `^8.4.27` (#248). See the [security notice](https://github.com/qiick-io/externa-core/discussions/247).
- AI collection-import webhook (`POST /ai/webhooks/collection-import`): HMAC-SHA256 over the raw body compared only with `hash_equals`; mismatch and missing `AI_WEBHOOK_TOKEN` outside `local` return 401 (fail closed); secret is never logged (#185, #214)
  - **Upgrade:** callers must sign the raw request body only (`sha256=` + HMAC-SHA256). The previous body + newline + `collection_id` payload from #86 is no longer accepted. Invalid signatures now return **401** (was 403).

### Upgrade notes

- Docker: pull `ghcr.io/qiick-io/externa-core:1.2.2` (or `latest`) — built on PHP 8.4.27 with the hardened `php.ini`. Source installs: run PHP 8.4.27+ (or 8.5.12+) and disable `session.upload_progress` on your own runtime.
- AI collection-import webhook signers must switch to HMAC over the raw body and set `AI_WEBHOOK_TOKEN` in every non-local environment (see Security above).

## [1.2.1] - 2026-10-21

### Fixed

- Renaming a field no longer drops its value from pending drafts and older revisions (#218)

### Security

- `package-lock.json` bump: `follow-redirects` 1.16.0 → 1.16.1 ([GHSA-q3jh-wrc6-jgq8](https://github.com/advisories/GHSA-q3jh-wrc6-jgq8), [GHSA-8r9p-f939-6h3c](https://github.com/advisories/GHSA-8r9p-f939-6h3c)); `vite` 8.3.0 → 8.3.5 (`package.json` range `^8.3.5`; via `launch-editor`: [GHSA-698v-4r3x-3vcv](https://github.com/advisories/GHSA-698v-4r3x-3vcv), [GHSA-r825-w8mm-5pxw](https://github.com/advisories/GHSA-r825-w8mm-5pxw), [GHSA-587h-7wmj-h5pm](https://github.com/advisories/GHSA-587h-7wmj-h5pm)); `brace-expansion` 1.1.18 → 1.1.21 (dev/eslint path) so `npm audit --audit-level=high` reports 0 high/critical

### Upgrade notes

- **Right after deploying 1.2.1**, and **before** the scheduler runs or anyone publishes, repair drafts/revisions that still hold a pre-rename field key (from renames before this fix):
  1. Recommended dry-run first (default, no writes): `php artisan externa:repair-renamed-field-drafts`
  2. Then apply: `php artisan externa:repair-renamed-field-drafts --apply`
  - Mappings come from CollectionField activity-log rename history; pass `--map=collection:old=new` (slug or id; repeatable) for orphans with no history. Never overwrites a value already under the new key. Publish-time behavior is unchanged.
  - Keys reported as **unmappable** belong to deleted fields and can be ignored.

## [1.2.0] - 2026-10-18

### Added

- Official headless starter conventions: multi-repo preferred, naming/env/TS/CI/Dependabot checklist in `docs/starters.md` (#156)
- Official Nuxt headless starter: [qiick-io/externa-nuxt-starter](https://github.com/qiick-io/externa-nuxt-starter) + docs [Headless starter](https://docs.externa.qiick.io/docs/headless-starter) (#152)
- Editorial approvals for versioned collections: `approvals_required`, submit/approve/reject, promote gate, review list filter, webhook events `item.submitted`/`item.approved`/`item.rejected`, Spatie `can-submit-collections` / `can-approve-collections` (#48)
- Translation helpers on the item form: locale switcher with per-locale completeness (filled/total), "Apply to all locales" / "Apply to empty locales", and per-field "Copy from {locale}" (#49)
- Collection list layouts: optional kanban (select/radio) and calendar (date); table remains default (#47)
- Items list toolbar filters; kanban lazy-load columns + DnD persist via `board_sort`; calendar multi-view with drag-to-reschedule; dark-mode contrast polish (#193)
- AI field translate on the item form (`ContentTranslator` + translate endpoint; TipTap/markdown remount via value overrides) (#193)
- Outbound Slack (incoming webhook) and Telegram (`sendMessage`) notifiers on the domain event bus; encrypted Telegram token (#39)
- Notifier messages enriched with title, actor, status, and admin link; Project settings can mute event types (`notifier_event_types`, null = all events)
- Collaborative item presence + soft lock via Echo (avatars, whisper lock, stale-save / `expected_updated_at`) (#50)
- Optional Meilisearch sync for published collection items (queue jobs; no Scout/Algolia; Compose profile `meilisearch`) (#40)
- Optional git export sync of published items to a remote (JSON/Markdown, deploy-key SSH, dry-run) (#41)
- CMS import profiles on `ImportRemoteJson`: `directus` and `wordpress` reshape before flatten/import (#30)
- Optional OIDC/SSO login (Socialite + issuer discovery): project settings for issuer/client/secret, link-by-verified-email (JIT off by default), login CTA alongside password/passkey (#29)
- Optional Keycloak Compose QA profile (`compose.oidc.yaml`) for local SSO round-trips without baking an IdP into the default stack

### Changed

- New dependency `laravel/socialite` `^5.31` (#29)
- Telegram notifier test in Project settings runs synchronously and surfaces Bot API errors in flash; token must match BotFather format `123456:ABC…` (#183)
- Telegram messages use `parse_mode=HTML`; Slack keeps mrkdwn
- Project settings: single notifier/webhook event-type checklist (drop duplicate catalog table) (#199)

### Fixed

- Meilisearch: create index with `primaryKey=id` and pass `primaryKey` on upserts (documents were silently not indexed) (#179)
- Git export: clone uses `--template=` (sandboxed filesystems) (#179); empty bare remotes bootstrapped with init + first push (#182)
- OIDC: callback validation errors redirect to login instead of looping back to the IdP; SSO reject errors shown on the login page
- AI field translate applies to React controlled state (TipTap/markdown), not DOM `.value` alone (#193)

### Security

- `package-lock.json` bump (`concurrently` / `shell-quote`, `source-map-js`) so `npm audit --omit=dev --audit-level=high` passes (#182)
- OIDC client secret and Telegram bot token stored encrypted (#29, #39)

## [1.1.0] - 2026-09-24

### Added

- Opt-in `externa:upgrade --sync-upstream=vX.Y.Z` (dry-run / confirm / merge from official `upstream`; default upgrade still does not pull code) (#133)
- AI assistant asks for approval (Approve / Reject in the chat) before destructive tool actions: delete, force-delete, bulk delete, delete field, and AI turn rollback (#144)
- Outbound webhooks: frozen event catalog in Project settings, last success/error + recent delivery log, Make/n8n/Zapier recipes in docs (#35)
- Official Next.js headless starter: [qiick-io/externa-next-starter](https://github.com/qiick-io/externa-next-starter) + docs [Headless starter](https://docs.externa.qiick.io/docs/headless-starter) (#36)
- Live Preview URL: per-collection (or project default) frontend template with signed short-lived `{{token}}`; item toolbar opens preview; `GET /api/v1/preview` for frontends (#42)
- Draft / publish UX: form/list badges, discard endpoint, `has_draft` filter, revision empty copy (#43)
- Scheduled publish/unpublish for versioned items: `publish_at` / `unpublish_at`, `collections:process-schedules`, item form UI, `item.published` webhook (#44)
- Public CMS OpenAPI 3 at `GET /api/v1/openapi.json` (YAML source of truth in `resources/openapi/public-cms-v1.yaml`; keep docs `client-types/openapi.yaml` in sync) (#25)
- Field conditions: `contains`, `gt`/`gte`/`lt`/`lte`, `in`/`not_in`, and flat OR logic; PHP↔TS parity fixtures (#45)
- Accessibility: keyboard-reachable password toggle, aria-labels on critical search/OTP/icon controls; Pest Browser axe on login + profile (#26)
- Activity log CSV/JSON export with current filters (streamed, 10k row cap) (#28)
- Admin i18n: sync `de` missing keys, `common.export` / `a11y.*` labels, locale key parity test (#27)

### Changed

- Upgrade `laravel/ai` to `^1.0`: conversations use a polymorphic participant, and messages store `steps` + `status` instead of `tool_calls` / `tool_results`. Run `php artisan migrate` to convert existing AI chat history (#144)
- Dependency refresh: Composer minors (larastan, boost, fortify, horizon, reverb, sail) + npm patch/minor (`ncu --target minor`). Skipped majors: inertia-laravel/react v3, Pest v5, spatie/laravel-permission v8, eslint 10, TypeScript 7, lucide-react v1. Pinned `eslint-plugin-react-hooks` at `^7.0.1` (7.1.x `preserve-manual-memoization` fails lint) (#145)

## [1.0.0] - 2026-09-17

### Added

- Docker deploy DX: GHCR multi-arch publish on `v*` tags, `compose.quick.yaml` pull path, gated `RUN_SEED` first-boot, healthchecks on quick Compose (#56)

### Changed

- Extract chunk upload flow into `FileChunkUploadService` (#89)
- README install path: stable Packagist `create-project` → `externa:install` (no auto-migrate); Herd / Docker / health links

### Fixed

- File manager grid covers clip correctly; 512px thumbs for preview quality (#105 / #104)

### Security

- Outbound webhooks refuse delivery when the signing secret is empty (no empty-key HMAC) (#88)

## [1.0.0-beta.4] - 2026-09-17

### Changed

- create-project Composer post-scripts stay minimal (handoff to `externa:install`; no auto-migrate/SQLite assumption) (#93)
- npm `prepare` no-ops Lefthook without `.git` (Docker `image-build` green) (#94)
- Dependency refresh within constraints; skipped reckless majors documented in #95

### Fixed

- Docker `php-base`: pin phpredis `6.3.0` from GitHub tarball (bypass flaky `pecl install redis` / `No releases available for package "pecl.php.net/redis"` on multiarch-bake)

### Security

- Private effective files use non-public `private_assets` disk; block SVG/HTML/HTM uploads (#84, #85)
- AI collection-import webhook requires HMAC over body + `collection_id` (#86)

### Added

- Larastan/PHPStan level 5 + baseline in CI lint gate (#87)
- Release shipping ownership docs (no agent auto-merge to `main`) (#92)

## [1.0.0-beta.3] - 2026-09-16

### Added

- Packagist/create-project docs path; upgrade + backup runbooks; production without Redis
- Multi-arch Docker bake; managed Compose overlay; reverse proxy cookbook
- Lefthook/commitlint; `externa:install` / `externa:upgrade`
- AI ManageRoles duplicate; embeddings-backed SearchSimilar; Dev Container; GA readiness notes


## [1.0.0-beta.2] - 2026-09-16

### Added

- Docker Compose local + production-oriented stacks (`compose.yaml`, `compose.prod.yaml`, multi-stage `Dockerfile`)
- HTTP health probes: `/health/live`, `/health/ready`
- `FILES_DISK` + Flysystem S3 adapter for MinIO / multi-instance uploads
- MySQL, MariaDB, and PostgreSQL Pest jobs in CI
- Duplicate action for non-system roles
- Transactional email branding from Appearance / Project settings
- README product narrative and UI screenshots

### Changed

- Version bumped to `1.0.0-beta.2`

### Upgrade notes

- Prefer S3/MinIO via `FILES_DISK` for multi-container file storage
- Wire LB/Compose checks to `/health/live` and `/health/ready`
- Compose app port defaults to `:8000` — set `COMPOSE_APP_URL` accordingly
- Laravel Herd local workflow unchanged

[Compare v1.0.0-beta.1...v1.0.0-beta.2](https://github.com/qiick-io/externa-core/compare/v1.0.0-beta.1...v1.0.0-beta.2)

## [1.0.0-beta.1] - 2026-09-13

### Added

- First public beta: dynamic collections, hierarchical files, Spatie RBAC + groups
- Public CMS REST API (`/api/v1`) and GraphQL (`/api/graphql`)
- Optional AI assistant, chat hub, activity log, outbound webhooks
- Passkeys / TOTP, threat model docs, operator security checklist
- Minimal vs full stack (Horizon / Reverb / Pulse) paths

> Beta: APIs and schema may still change before GA. See [API 1.x compatibility](https://docs.externa.qiick.io/docs/api-compatibility) once published.

[GitHub Release](https://github.com/qiick-io/externa-core/releases/tag/v1.0.0-beta.1)

[Unreleased]: https://github.com/qiick-io/externa-core/compare/v1.5.21...HEAD
[1.5.5]: https://github.com/qiick-io/externa-core/compare/v1.5.4...v1.5.5
[1.5.4]: https://github.com/qiick-io/externa-core/compare/v1.5.3...v1.5.4
[1.5.3]: https://github.com/qiick-io/externa-core/compare/v1.5.2...v1.5.3
[1.5.2]: https://github.com/qiick-io/externa-core/compare/v1.5.1...v1.5.2
[1.5.1]: https://github.com/qiick-io/externa-core/compare/v1.5.0...v1.5.1
[1.5.0]: https://github.com/qiick-io/externa-core/compare/v1.4.0...v1.5.0
[1.4.0]: https://github.com/qiick-io/externa-core/releases/tag/v1.4.0
[1.3.0]: https://github.com/qiick-io/externa-core/releases/tag/v1.3.0
[1.2.3]: https://github.com/qiick-io/externa-core/releases/tag/v1.2.3
[1.2.2]: https://github.com/qiick-io/externa-core/releases/tag/v1.2.2
[1.0.0]: https://github.com/qiick-io/externa-core/releases/tag/v1.0.0
[1.0.0-beta.4]: https://github.com/qiick-io/externa-core/releases/tag/v1.0.0-beta.4
[1.0.0-beta.2]: https://github.com/qiick-io/externa-core/releases/tag/v1.0.0-beta.2
[1.0.0-beta.1]: https://github.com/qiick-io/externa-core/releases/tag/v1.0.0-beta.1
