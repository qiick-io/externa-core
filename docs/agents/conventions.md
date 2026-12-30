> **Managed file.** Generated from qiick-io/app-ui standards. Do not edit in product repos; change `standards/` in app-ui and run the sync from your pinned app-ui ref.

# Fleet conventions

One answer per topic for every qiick package and product (decision of 2026-11-24): where two repos solve the same problem, they solve it the same way. A repo that differs writes the exception down with its reason; an unwritten difference is a defect. `F<n>` is the convention's id in the decision and in the checks.

- **F1 Config:** `config/<package>.php` is published with every nested key present; a key missing from an older published copy takes the shipped default; a value present but invalid stops the boot with an error that names the key.
- **F2 `<package>:check`:** every package validates its config, environment and live schema on the write connection and exits non-zero on drift. A schema regression test alters a real database before running the command. Failures give the fix, and `UPGRADING.md` records it.
- **F3 Off means off:** a feature switched off in config registers nothing: no route, listener, binding, schedule or migration.
- **F4 No static state:** no mutable `static` property or variable; per-request data in `scoped` bindings, so Octane and queue workers start each request and job clean. Every package works under Laravel Octane.
- **F5 Events** end with `Event`, in the past tense (`WebhookSignedEvent`).
- **F6 Commands** are `<package>:<verb>` (one namespace, kebab-case verb); every command that deletes has `--dry-run`.
- **F7 Environment variables** a package reads carry its prefix (`HTTP_BASICS_`, `MCP_OAUTH_`).
- **F8 Columns:** `public_id` UUID for anything that leaves the database, `metadata` JSON, `schema_version` for versioned rows, UTC timestamps, `dateTime` for every date column (never MySQL `TIMESTAMP`), `organisation_id` lowercase UUID, index names within 63 characters, binary NO PAD collation for case-sensitive identifiers, and an index on every foreign key.
- **F9 Retention:** data that expires has a prune command scheduled at least daily with `onOneServer()`, deleting in chunks, with `--dry-run`.
- **F10 Logs:** structured context with the same keys everywhere (`request_id`, `organisation_id`, `public_id`), snake_case; never personal data or secrets.
- **F11 Errors:** one JSON error shape (`message`, `error`, optional `errors`) and one fleet registry of `error` codes in app-ui (`standards/error-codes.json`), without collisions.
- **F14 Test fakes** for products ship in the package's `Testing` namespace (`src/Testing/`).
- **F12 Package files:** `docs/public-api.md` (with its test and the deprecation policy), `docs/security-checklist.md` mapped to tests, `docs/decisions/YYYY-MM-DD-<slug>.md`, `UPGRADING.md` per version, `CHANGELOG.md` with compare links, `docs/dependencies.md`.
- **F13 Release order:** a package is released after the packages it depends on; a `1.x` (pre-releases included) never depends on a `0.x`, and a stable release never on a pre-release.
- **F18 Products** share one structure: `docs/beta-readiness.md` (the fleet checklist), `<app>:install` and `<app>:upgrade`, SQLite by default in `.env.example`, tests pinned to an in-memory database, and the package adoption table.
- **F35 Upgrade clear-first config cache:** `<app>:upgrade` never trusts a config cache it did not build: clears first, re-checks before migrate, never rebuilds `config:cache` (deploy pipeline does), never relays child output, then `queue:restart` (separately divergible from F18).
- **F25 Strict Laravel:** products boot with strict models, destructive commands prohibited and HTTPS forced in production, immutable dates and the password defaults; every PHP repo's tests stop stray HTTP requests and processes.
- **F27 Public APIs:** an API is versioned in its path (`/api/v1`), described by a hand-written OpenAPI file that a test compares with the routes, answers errors in the F11 shape, and retires a version only after announcing it with `Deprecation` and `Sunset` headers.
- **F53 Wire formats:** instants in API output are RFC 3339 `date-time` in UTC, language tags are BCP 47, time zones are IANA zone IDs validated on input, and stored phone numbers are E.164; conformance C80–C83 run the shared fixtures of `FormatContract` against each product.
- **F39 OpenAPI 3.1:** every OpenAPI file declares `openapi: 3.1.x` (JSON Schema 2020-12, never 3.0 or Swagger 2.0), and conformance C26 matches it with the routes in both directions: no route missing from the file, no documented operation without a route.
- **F28 UI quality:** a product with a UI calls the shared `ui-quality` and drift checks, and proves its screens in a browser test in light and dark.
- **F48 Date and time controls**, **F49 data tables**, **F50 select / combobox controls**, **F51 show and hide sections**, **F52 new-password fields** and **F63 bulk actions** are in the UI rules. Products use the shared pickers, data table, Select, Combobox, PaginatedMultiSelect, CollapsibleSection and PasswordInput; native `<select>` is forbidden outside the exceptions in forms.md, a plain button never reveals a section, bulk actions are a list passed to FilterBar, and a new-password field always shows the shared strength meter and guidance.
- **F55 AI-readable docs:** every product and package ships [`llms.txt`](https://llmstxt.org/); repos with `conventions.site` also ship `llms-full.txt`, Markdown page alternates, product-page sections (what / who for and not for / alternatives / install / FAQ), schema.org `SoftwareApplication` (`FAQPage` only where an FAQ is rendered), identical one-line descriptions across README / Packagist / GitHub, Context7 listing for packages, and a robots.txt that blocks training crawlers while leaving retrieval on `*` (decision 2026-12-13). Full page: [`docs/ai-readable-docs.md`](https://github.com/qiick-io/app-ui/blob/develop/docs/ai-readable-docs.md).
- **F15–F17** (repository settings, labels and project, agent rules) are in the repository rules. **F19–F24, F26, F29–F34, F36–F38, F40–F42, F54 and F56–F62** (security, supply chain, privacy, EU regulations, HSTS, CRA classification, identity and token standards, OpenTelemetry attribute naming and operations) are in the security, data and operations rules; **F43–F46** (governance files, licensing, reviews and docs, periodic cross-review) in the repository rules.

With a `conventions` object in `qiick-standards.json`, `app-ui-drift / standards` runs the static checks of these rules; an exception is a `conventions.divergences` entry with `reason`, `decision` and `review_by`.

## How the conventions are checked

`standards/scripts/check-conventions.mjs` runs from the standards drift check (`sync-standards.mjs --check`). F48, F49, F50, F51, F52 and F63 run in products (F51, F52 and F63 as warnings until adopted). The other checks run when `qiick-standards.json` has a `conventions` object. The checks read source text. The repo's tests and the fleet conformance suite prove behaviour. Run with `--all` to see what a repo would have to fix before it adopts the other checks.

```json
{
    "package": true,
    "conventions": {
        "divergences": {
            "F5": {
                "reason": "Event names are the design's public API until 2.0",
                "decision": "knowledge/decisions/2026-11-24-fleet-conventions",
                "review_by": "2027-05-01"
            }
        },
        "adopted": ["F36", "F41"]
    }
}
```

`adopted` lists the **staged** conventions (F36–F45, added on 2026-11-29) the repo has taken on: their findings fail the check. A staged convention the repo has not listed only warns until 2027-03-01, then fails like any other, so a standards pin bump never fails on a convention it did not set out to adopt. A repo adopts each one in the PR that makes it pass.

A divergence skips its check. It fails when it lacks a field, when `review_by` has passed, and when the check would pass without it (remove it). Checks marked _package_ run with `"package": true`, the others in apps too (source under `app/`, schedule in `routes/console.php` or `bootstrap/app.php`).

## F1 Config: nested defaults, fail fast

**Rule.** The package publishes `config/<package>.php` (tag `<package>-config`). Reads go through one typed reader with the shipped defaults as constants, as `Qiick\HttpBasics\Config\PackageConfig` does: a key that is missing takes the default, because `mergeConfigFrom()` merges only the top level and a product that published the file before the key existed would otherwise read `null`. A key that is present with an invalid value (wrong type, out of range, unknown enum value) throws at boot, from the service provider's `boot()`, with the full key in the message (`api-keys.token_version must be 1 or 2.`), as `laravel-api-keys` does. A test publishes a config without a newer key and asserts the default.

**Why.** On 2026-11-24 only http-basics had the nested fallback (analysis X-1); laravel-audit failed loudly on a published config missing a new key (AU-z). http-basics in turn falls back to the default on a wrong type too, so a typo in production silently becomes the default.

**Checked by.** _package_ F1: `config/<package>.php` exists. The fallback and the boot error are proved by the package's own tests (the checklist in `docs/security-checklist.md` names them).

**Exceptions.** None.

## F2 `<package>:check`

**Rule.** Every package registers `<package>:check`. It repeats boot validation (F1) and checks deploy-time resources such as the cache store, database and key files. Products run the check after migrations in their deploy and `<app>:upgrade`, using the release's configuration (F35 clears any build-time cache first).

Inspect the writer's actual tables, columns and nullability, indexes, unique keys, foreign keys, and triggers or check constraints that the current migrations or adopted schema require. Inspect the live database even when every migration is recorded. Keep the required schema in sync with the migrations. Print one line per problem and exit `1` on any error. A schema or existing-data failure gives the fix, and the release's `UPGRADING.md` documents it before deployment. For a disposable beta database, give the rebuild command and point to `UPGRADING.md#upgrading-from-a-beta`. A product-owned table may need a product migration instead.

**Why.** Deployment can validate its resources before the first request needs them. A recorded create migration can conceal a stale schema. On Excubia's Laravel Cloud deploy (2026-11-27), `access:check` also blocked an upgrade on mixed super-admin roles without a pre-deploy cleanup step.

**Checked by.** _Package_ F2 looks for the command and, where the package ships migrations or `docs/reference-schema.md`, for a PHP test in the `schema-validation` group. Start with a database whose real schema has been changed or created in an older shape, invoke the Artisan command and assert a failing exit code. The drift check locates the test; review verifies the migration contract and the test suite runs the proof.

## F3 Off means off

**Rule.** When a feature is off in config (`<package>.<feature>.enabled = false`, or the whole package), the package registers no route, middleware alias, listener, schedule entry, migration or container binding for it, and dispatches nothing. A switch that no code reads does not ship.

**Why.** `mcp-oauth.cimd.enabled` was read by no code (analysis MCP-i): turning it on did nothing, and a reviewer assumed SSRF exposure that was not there. A feature that is off but still registers routes is an attack surface the operator believes is closed.

**Checked by.** _package_ F3: when `config/<package>.php` has an `enabled` key, a test must set one to `false`; that test asserts the routes, listeners and bindings are absent.

**Exceptions.** A route that must answer while the feature is off (a discovery document saying it is off) is listed in the package's public API with the reason.

A switch that an administrator changes in the UI is read on every request, so its routes stay registered. While it is off, each of them answers like a path that does not exist, for every HTTP method: same status, body and headers. A test compares the two answers, and the public API names the switch.

## F4 No static state

**Rule.** No mutable `static` property or `static $variable` in `src/` or `app/`. State that lives for one request or job is a `scoped` binding (Laravel resets it between requests under Octane and between queue jobs); a `singleton` holds only configuration and stateless services. Caches of immutable data (a parsed public suffix list) may be singletons.

**Octane.** Every package works under [Laravel Octane](https://laravel.com/docs/octane) (decision of the maintainer, 2026-12-26). No product has to run it. Whatever a package registers at boot outlives the request, so a listener, callback or macro resolves its services when it runs and never captures a service, the request or the container:

```php
$events->listen(Login::class, static fn (Login $event) => app(PromotePendingIdentityListener::class)->handle($event));
```

A listener registered by class name is not enough when it needs a scoped service: Octane does not give the event dispatcher the container of the current request. Each package adds one test that sends two requests through the same Octane worker, after its 1.0.

**Why.** Octane and long-running queue workers reuse the process: a static value set by one request leaks into the next tenant's. laravel-access resolves permissions through a `scoped` resolver for this reason (analysis AC-e), while laravel-api-keys kept a static translator and laravel-outbound a static `WeakMap`.

**Checked by.** F4: static properties and variables outside `Testing/`; `$wrap` (API resources) and `$objectClasses` (LdapRecord models) are framework configuration and pass.

**Exceptions.** A memo of immutable, request-independent data, with a divergence that names it.

## F5 Event names end with `Event`

**Rule.** Every event class is `<Subject><PastTenseVerb>Event` in an `Events` namespace: `OidcLoginSucceededEvent`, `WebhookEndpointDisabledEvent`. Broadcast and webhook wire names (`broadcastAs()`, webhook `type`) are separate, stable strings.

**Why.** Three styles coexisted (analysis X-2, X-c): `*Event` in laravel-oidc and laravel-outbound and in every product (externa-core, signaculum-core), no suffix in laravel-mcp-oauth and laravel-api-keys, `ActivityAnonymised` in laravel-audit. The suffix is the most widespread form (four repos of seven with events) and is already what the shared architecture test requires (`Events` ⇒ `Event`); the packages without it only passed by listing every event under `ignoring`. Renaming is free before each package's 1.0.

**Checked by.** F5: every class under an `Events/` directory ends with `Event` (the architecture test does the same, but its `ignoring` list is the repo's own).

**Exceptions.** None after 1.0 of the package; before it, a divergence while the rename PR is open.

## F6 Commands: `<package>:<verb>`, `--dry-run` when deleting

**Rule.** Every Artisan command is `<package>:<verb>` or `<package>:<verb>-<object>`, kebab-case, one colon: `outbound:prune-deliveries`, `instituta:create-key`, `externa:sync-permissions`. Apps use their short name (`externa`, `excubia`). A command that deletes or erases data has `--dry-run`, which reports what it would delete and changes nothing.

**Why.** `outbound:webhooks:prune` and `instituta:key:create` nest a second namespace; externa-core spreads its commands over `files:`, `ai:`, `users:`, `permissions:` and others, so `php artisan list <app>` does not show what the app owns. `oidc:prune-logout-revocations` and several product prune commands could not be previewed before a first run in production.

**Checked by.** F6: declared signatures (`$signature`, `#[AsCommand]`); a command whose name contains prune, purge, delete, cleanup, erase or forget needs `--dry-run`.

**Exceptions.** A framework command a package extends keeps its name (`passport:*`).

## F7 Environment variables carry the package prefix

**Rule.** Every variable a package's config reads is `<PACKAGE>_<KEY>` (`http-basics` ⇒ `HTTP_BASICS_`). A framework variable (`APP_*`) may be read only as a fallback default.

**Why.** Every package with variables already follows it; the rule keeps the next one from adding `WEBHOOK_TIMEOUT` that collides with a product's own.

**Checked by.** _package_ F7: every `env('…')` in `config/`.

**Exceptions.** None.

## F8 Standard columns

**Rule.**

- `id` is a bigint primary key, never exposed. Anything that leaves the database (API, webhook, MCP, audit, URL) is `public_id`, a UUID (v7) with a unique index (decisions 2026-11-19 fleet core schema, 2026-11-20 fleet contracts).
- A free-form JSON bag is `metadata` (`json`), never `meta`, `extra` or `data`.
- A row whose stored format can change (a serialized payload, a fingerprint) carries `schema_version` (`unsignedSmallInteger`, default `1`). A version of a domain payload keeps its domain name (`payload_version` in laravel-outbound is not a row version).
- Timestamps are written and compared in UTC (`now('UTC')`), whatever `app.timezone` is.
- Every date column is `dateTime`: past events (`created_at`, `revoked_at`; `created_at` and `updated_at` as explicit non-null `dateTime('created_at')` / `dateTime('updated_at')`, because `timestamps()` and `datetimes()` make them nullable; `softDeletesDatetime()` instead of `softDeletes()`) as well as future instants (`expires_at`, `*_until`, `next_*_at`), because MySQL `TIMESTAMP` ends on 2038-01-19 and converts through the session time zone, and the tables frozen now will still be live then (pre-RC freeze decision 5, 2026-11-30; conformance C11 checks the future instants).
- An organisation reference is `organisation_id`, a UUID, stored lowercase (`Str::lower()` before writing a value that came from outside).
- Index names stay within 63 characters (PostgreSQL truncates longer names, MySQL refuses past 64); Laravel's generated name is fine within the limit, an explicit name otherwise.
- Identifiers compared case-sensitively (OIDC `issuer` / `subject`, external ids, natural keys) use the binary NO PAD collation on MySQL / MariaDB: `utf8mb4_0900_bin` on MySQL, `utf8mb4_nopad_bin` on MariaDB (pick it with `MySqlConnection::isMaria()`, which reads the server). Never `utf8mb4_bin`: it is PAD SPACE, so `'abc'` and `'abc '` are one value on MySQL / MariaDB but two on PostgreSQL and SQLite. laravel-oidc, laravel-access and laravel-http-basics do this; test the collation on each engine.
- Every foreign key is served by an index: its columns lead an index, a unique index or the primary key of its table (in any order: `unique(['user_group_id', 'user_id'])` serves `user_group_id`, not `user_id`). `->foreignId('user_id')->index()->constrained()` is the plain form. PostgreSQL and SQLite never add that index themselves, MySQL and MariaDB do, so a migration that looks fine on MySQL leaves PostgreSQL scanning the child table on every delete or update of a parent row.
- A lookup value derived from `APP_KEY` (an HMAC of a user id) is searched with the hash of the current key and of every key in `APP_PREVIOUS_KEYS`. With the current key only, a key rotation hides the older rows from reads and from erasure. `laravel-access` and `laravel-http-basics` do this.

**Why.** Each of these broke or was argued twice: `organization_id` and `string` organisation ids in signaculum-core, `meta` JSON columns in externa-core, `expires_at` as `TIMESTAMP` across the products, a 64-character generated index name in instituta-core, and three spellings of one id in logs and columns. On 2026-11-25 excubia's schema test found foreign keys without an index in laravel-access and laravel-outbound: on PostgreSQL, deleting a user or an organisation scanned and locked their child tables.

**Checked by.** F8 over `database/migrations/`: `public_id` / `organisation_id` as UUID, the `organization_id` spelling, future instants as `dateTime`, `metadata` naming, generated index name length (literal table names only). Engine behaviour (collation, UUID columns on PostgreSQL and MySQL) is in the conformance suite (C1, C3, C5, C11, C12). Foreign key indexes are checked on the migrated database: in products by conformance C76 (`conformance / conformance`, PostgreSQL and MySQL), in packages by their own test that calls `SchemaInspector::foreignKeysWithoutIndex()` (from `tests/Conformance/Support/`, written once as `tests/Feature/ForeignKeyIndexTest.php`), which the package matrix runs on SQLite, MySQL, MariaDB and PostgreSQL; F8 fails a package with foreign keys and no such test.

**Exceptions.** A table shaped by an upstream package (Spatie, Passport) keeps upstream's columns; a migration frozen by a stable release is never edited (`migrations-frozen.yml`): the fix is a new migration or a divergence. Such a table still gets an index on each of its foreign keys, in a new migration of the repo's own: an added index changes no column (Spatie's `role_has_permissions` leads its primary key with `permission_id`, so `role_id` needs one).

## F9 Retention

**Rule.** Every table whose rows expire has a prune command (`<package>:prune-<rows>`). It deletes in chunks (`chunkById` or a `limit()` loop) so a backlog never locks the table, has `--dry-run` (F6) and an `--hours` / `--days` floor where useful. The package schedules it itself, at least daily with `onOneServer()` and `withoutOverlapping()`, behind a config switch (`<package>.<area>.schedule`, default on) so a product can schedule it differently.

The same limits hold for every statement over a table without a size limit: prune, erasure, export and scan.

- Find orphaned rows with an anti-join (`whereNotExists`, or a left join with a null check), not with `NOT IN` and a subquery, which PostgreSQL can run once per row.
- Delete and update in batches of a fixed size.
- When a row has no size limit (audit properties, webhook payloads), limit each page by bytes as well as by rows.
- On MySQL, let an index give the order of a scan, so that no sort runs. A single row larger than `sort_buffer_size` can stop a sort with error 1038, even when the query selects only the id and just filters on a JSON column.

**Why.** laravel-http-basics documented no schedule and deleted in one statement; laravel-mcp-oauth and laravel-oidc left the schedule to a README line every product had to copy (analysis X-f). laravel-audit schedules its own purge (Team Leader decision of 2026-11-24): that is the form that cannot be forgotten.

**Checked by.** F9: a command whose name contains prune or purge deletes in chunks and appears in a schedule statement with `->onOneServer()` (service provider for a package; `routes/console.php`, `bootstrap/app.php` or `app/` for a product).

**Exceptions.** A table pruned by `model:prune` through Laravel's `Prunable` trait, scheduled the same way.

## F10 Logs

**Rule.** Log through `Log::` / the injected logger with a message and a context array. Context keys are snake_case and the shared ones are spelled the same everywhere: `request_id`, `organisation_id`, `public_id` (of the subject), `user_public_id`, `package`. Never log personal data or secrets: no email, name, phone, IP address, user agent, password, token, API key, client secret or authorization header; log the `public_id` instead. The IP and user agent belong to the activity (audit) log, which has a retention.

**Why.** http-basics accepts request ids up to 128 characters while laravel-audit stored 64 and dropped longer ones silently (analysis X-a): one key, two contracts. Logs are copied to third-party tools without the erasure guarantees of the database, so personal data there cannot be erased on request.

**Checked by.** F10: keys in the context arrays of log calls (forbidden keys, `org_id` / `organization_id` / `requestId`-style spellings, snake_case).

**Exceptions.** A security log the operator must have (a blocked SSRF target host) logs the host, never a user's data.

## F11 Errors and the fleet error code registry

**Rule.** A machine error (API, MCP, webhook endpoints of our own) is JSON `{"message": "…", "error": "<code>", "errors": {…}}`: `error` is a stable snake_case code, never translated and never called `code` (decision 2026-11-20 core hardening); `message` is for people; `errors` holds field errors (422). `laravel-http-basics` renders it, optionally as RFC 9457 problem details with `error` kept as an extension. Every code is registered once in app-ui's `standards/error-codes.json` with its owner and meaning; a repo that defines codes lists them in `docs/error-codes.md` (a table whose first column is the code).

**Why.** The same condition had three codes: `too_many_requests` (http-basics, signaculum-core), `rate_limit_exceeded` (laravel-api-keys) and `rate_limited` (instituta-core); `bad_request` in signaculum-core is http-basics' `http_error`. A client of two products had to branch on both.

**Checked by.** F11: every code in `docs/error-codes.md` is registered, owned by the repo or a shared owner (`laravel-http-basics`, `oauth`), and not a `replacedBy` duplicate; every code the registry gives the repo is listed. app-ui's own test fails on a duplicate or non-snake_case code. The response shape is conformance C20.

**Exceptions.** OAuth and OIDC endpoints keep the RFC 6749 / 6750 / 7591 bodies (`error`, `error_description`); their codes are registered under the shared owner `oauth`. A registered duplicate carries `replacedBy` and is removed before its owner's 1.0, or in its next major.

## F53 Wire formats

**Rule.** What a product emits or accepts at its boundary (API, export, MCP, webhook) uses one format per kind of value, so a client of two products parses them once:

| Value        | Format                                                                   | Profile the fleet uses                                                                                                                                                                                                                                      |
| ------------ | ------------------------------------------------------------------------ | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Instant      | [RFC 3339](https://www.rfc-editor.org/rfc/rfc3339.html) §5.6 `date-time` | UTC: offset `Z` or `+00:00`, never `-00:00` (§4.3, unknown local offset) or a local offset; `T` and `Z` upper case (§5.6 note); fractional seconds optional. Laravel's default `toJSON()` (`2026-12-12T09:30:00.000000Z`) conforms; `Y-m-d H:i:s` does not. |
| Language tag | [BCP 47](https://www.rfc-editor.org/info/bcp47) (RFC 5646 §2.1)          | `language[-Script][-REGION][-variant]` in the §2.1.1 canonical case (`en`, `pt-BR`, `zh-Hant-TW`), in locale settings and `Content-Language`. Never the framework spelling `pt_BR`.                                                                         |
| Time zone    | [IANA tz database](https://www.iana.org/time-zones) zone ID              | Validated on input (`timezone:all`), stored as given. Offsets (`+02:00`), abbreviations (`CEST`) and wrong case are refused: they carry no DST rules. Backward-compatible aliases (`US/Eastern`) are the product's choice.                                  |
| Phone number | [ITU-T E.164](https://www.itu.int/rec/T-REC-E.164/en)                    | Stored as `+`, a country code starting 1–9 and at most 15 digits, no spaces. Parsing local or formatted input happens before storage.                                                                                                                       |

Date-only fields (`2026-12-12`, RFC 3339 `full-date`), epoch claims in JWTs and HTTP-date headers (`Retry-After`, `Sunset`) keep the format their own standard requires.

**Why.** The 2026-12-10 general standards audit found ISO 8601 named instead of RFC 3339 in the API docs, database scalars passed through a package export, one product accepting any short string as a schedule time zone, and phone fields typed as free strings. The format was right where somebody had remembered it, never because a check held it.

**Checked by.** Conformance C80 (API instants), C81 (language tags), C82 (time zone rules) and C83 (phone rules, with `conformance.hasPhoneNumbers`). The checks call product hooks that return real API payloads, the offered language tags and the validation rules of the real fields, and hold them against the fixtures in `tests/Conformance/Support/FormatContract.php`, which a product's own tests may use too. [CONFORMANCE.md](https://github.com/qiick-io/app-ui/blob/develop/standards/CONFORMANCE.md#wire-formats-c80c83) has the details.

**Exceptions.** A frozen protocol (Excubia ingest v1) keeps its contract until a new protocol version; the product declares a conformance divergence with its plan.

## F14 Test fakes in `Testing`

**Rule.** A package with interfaces products implement or call ships fakes for them in `src/Testing/` (namespace `Qiick\<Package>\Testing`): `Fake*` for recording fakes, `InMemory*` for stores, `Fixed*` for clocks and ids, plus assertion helpers. They are autoloaded with the package (not `autoload-dev`), so a product's tests use them without copying code; production code never resolves them.

**Why.** Every package with contracts already ships them this way (http-basics, api-keys, mcp-oauth, oidc, outbound); the rule fixes the place so a product test always looks in the same namespace.

**Checked by.** _package_ F14: no `Fake*` / `InMemory*` class outside `src/Testing/`; a package with `src/Contracts/` has `src/Testing/`.

**Exceptions.** None.

## F12 The same files in every package

**Rule.** Every package has:

| File                                  | Content                                                                                                                                                            | Reference                                 |
| ------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------ | ----------------------------------------- |
| `docs/public-api.md`                  | every `@api` class, config key, variable, command, event, route, table and error code; a `## Deprecation policy` section                                           | `qiick/laravel-http-basics`               |
| `tests/Arch/PublicApiTest.php`        | fails when a class is neither `@api` nor `@internal`, or an `@api` class is missing from the page                                                                  | `qiick/laravel-http-basics`               |
| `docs/security-checklist.md`          | one row per security property: `# \| Property \| Covering test \| Status`                                                                                          | `qiick/laravel-http-basics`               |
| `docs/decisions/YYYY-MM-DD-<slug>.md` | one file per decision, titled `# YYYY-MM-DD: <title>`, with who decided, what and why                                                                              | `qiick/laravel-api-keys`                  |
| `UPGRADING.md`                        | a section for every released version (`## From X to Y`), with the commands, config and schema steps                                                                | `qiick/laravel-api-keys`                  |
| `CHANGELOG.md`                        | Keep a Changelog: `[Unreleased]`, `[X.Y.Z] - YYYY-MM-DD`, and a compare link for every version (`[X.Y.Z]: https://github.com/qiick-io/<repo>/compare/vA...vX.Y.Z`) | `qiick/laravel-oidc`                      |
| `docs/dependencies.md`                | the dependency register: every `require` entry with its reason, maintainer, licence, risk and exit plan                                                            | the dependency register rule (app-ui#226) |

`README.md`, `SECURITY.md`, `CONTRIBUTING.md` and `LICENSE` are there already in every package. When a repo adopts the conventions, the sync writes `docs/public-api.md` and `docs/security-checklist.md` from `standards/templates/` once, as starting points.

Products use the F12 properties and named tests as evidence for inherited controls in the [F34 ASVS register](security.md#f34-asvs-50-l2). The product verifies the package version and configuration it actually uses.

**`@internal` is closed to products** (decision of the maintainer, 2026-12-26). A product never calls, extends or binds a package class marked `@internal`, and never binds into private members. If it needs one, the package adds a public method first.

**Isolation levels.** A package with tables supports the default transaction isolation of each engine (`REPEATABLE READ` on MySQL and MariaDB, `READ COMMITTED` on PostgreSQL) and says in `docs/public-api.md` what happens at other levels, as `laravel-settings` does.

**Why.** On 2026-11-24 the public API list existed in three of seven packages under two names (`public-api.md`, `PUBLIC-API.md`), the deprecation policy lived in a README, an UPGRADING file or nowhere (analysis X-g), a security checklist mapped to tests existed only in http-basics, and laravel-oidc and laravel-outbound had no upgrade section for some released versions. A reviewer or a product could not find the same thing in the same place twice.

**Checked by.** _package_ F12: the files and their shape (exact file names, case included); the register's contents by the dependency register check.

**Exceptions.** None.

## F13 Release order

**Rule.** A package is released after every qiick package it requires; a product after the packages it adopts. A version line `1.x` (a `1.0.0-beta.N` included) requires only `1.x` qiick packages; a stable release requires only stable ones (`^1.0`, never `@beta`). The order today, from the `require` graph and the decision of 2026-11-24:

1. `laravel-http-basics`, `laravel-outbound`, `laravel-api-keys`, `laravel-access`, `laravel-audit` (no qiick dependency);
2. `laravel-oidc` and `laravel-mcp-oauth` (both require `laravel-outbound`);
3. the products, each after the packages it adopts.

**Why.** `laravel-oidc` ships `1.0.0-beta.6` on `laravel-outbound ^0.1`, so its 1.0 would freeze an API on top of one that may still break (analysis X-b, OIDC-l); `externa-core 1.5.1`, a stable release, requires `laravel-oidc ^1.0@beta`.

**Checked by.** F13: the repo's newest version in `CHANGELOG.md` against its `qiick/*` constraints in `composer.json`.

**Exceptions.** A pre-release of a dependency in a product's pre-release (`excubia-app` beta on `laravel-oidc @beta`) is fine; F13 only fails once the product's own line is stable.

## F18 The same product structure

**Rule.** Every product (`"app": true`):

- keeps `docs/beta-readiness.md`, the fleet checklist (`standards/templates/beta-readiness.md`, written first for signaculum-core): the items are the fleet's, the Status column is the product's, and section 7 is its package adoption table;
- installs and upgrades with `<app>:install` and `<app>:upgrade` (the distribution rules); upgrade cache robustness is **F35**, not this check;
- ships `.env.example` on SQLite, so a fresh clone runs without a database server; a local MySQL or PostgreSQL database is the app's one database, named after it (`excubia_app`), never a copy per branch or version;
- pins tests to an in-memory database in `phpunit.xml` (`DB_DATABASE=:memory:`); a test never writes `.env` or touches the development database;
- keeps the database and queue defaults safe under parallel work:
    - `retry_after` of every queue connection is above the longest job timeout, otherwise a second worker starts a job that is still running. A test compares it with the timeouts in `app/Jobs`;
    - every job sets its number of attempts (`$tries`, or `retryUntil()`);
    - the `database` cache store uses the `deadlock-retrying-database` driver of `laravel-http-basics`, because parallel requests to a rate-limited route can deadlock on MySQL;
    - the SQLite connection sets `transaction_mode` to `IMMEDIATE` and a `busy_timeout` (5000 ms);
- sets in `qiick-standards.json` what its type needs:

| Repo type     | `qiick-standards.json`                                                                        | Shared workflows (job id)                                                                                                                         | Rule pages                               |
| ------------- | --------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------- | ---------------------------------------- |
| Product       | `php`, `app`, `uiPreset`, `frontendRoots`, `oxlint` or `eslint`, `conformance`, `conventions` | `app-ui-drift`, `pr-title`, `php-quality`, `ui-quality`, `migrations-frozen`, `distribution-smoke`, `conformance`                                 | all, `stack` and `distribution` included |
| Package       | `php`, `package`, `conventions`                                                               | `app-ui-drift` (`registry: false`), `pr-title`, `php-quality` (`phpstan-min-level: max`), `package-matrix`, `migrations-frozen` (with migrations) | all but `stack`, `distribution` and `ui` |
| Frontend only | `uiPreset`, `frontendRoots`                                                                   | `app-ui-drift`, `pr-title`, `ui-quality`                                                                                                          | all but the PHP pages                    |

**Why.** Each product invented its own: signaculum-core wrote the beta checklist, the others have none; signaculum-core#176 rewrote the shared `.env` from a test; and on 2026-11-09 per-version database copies filled the disk.

**Checked by.** F18 (products): the checklist file, the two commands, `.env.example` and `phpunit.xml`. The checklist's content is reviewed in the release PR.

**Exceptions.** A product without a self-hosted distribution writes ➖ with the reason in its checklist; the commands stay.

## F35 Upgrade clear-first configuration cache

**Rule.** Every product's `<app>:upgrade` survives a build-time configuration cache without fingerprinting it. The command **never trusts a config cache this process did not build**: it clears the on-disk cache (verified gone) in a fresh `config:clear` child, re-runs in a one-shot worker when the parent booted from a cache (`QIICK_UPGRADE_CACHE_WORKER` / `QIICK_UPGRADE_TARGET_ENV`), clears again and **refuses if the worker booted from a cache**, re-checks the cache is absent **immediately before migrate**, runs migrate and package `:check` against files, then `queue:restart`. It **never** calls `config:cache`, `route:cache`, `event:cache`, `view:cache` or in-process `optimize` — the **deploy pipeline** rebuilds caches (the same build-time `optimize` / `config:cache` step). Target environment is **CLI `--env` or process `APP_ENV` only** (never the environment name inside a cached config); when they disagree the cached environment is refused and cleared. Preserves child exit codes; **never relays child stdout/stderr and never writes child log files**. Shared helper: [`standards/php/upgrade/`](https://github.com/qiick-io/app-ui/tree/develop/standards/php/upgrade) (copy; reference excubia-app #560, clear-first redesign in app-ui #301).

**Why.** On Excubia's Laravel Cloud deploy (2026-11-27), `excubia:upgrade` failed on the new release's build-time config cache (excubia-app #560). Rebuilding the cache inside upgrade kept selecting the wrong database under dotenv-only `APP_ENV` (nested `config:cache` bootstrap). Clearing first and leaving rebuild to the pipeline removes that class of bugs.

**Checked by.** F35 (products): the three helper files from `standards/php/upgrade/` (no `ChildOutputSanitizer`, no child log writes, no cache rebuild helpers), and an upgrade command that **composes** `EnsuresFreshConfigurationForUpgradeTrait` and wires `begin` → migrate → `queue:restart` (brace-scoped; rejects migrate-before-guard and any `config:cache` / finish-recache call). Behavioural coverage: `standards/php/upgrade/tests/behaviour.php`.

**Exceptions.** A product that never caches configuration in its deploy (no `optimize` / `config:cache` in build or image) may diverge **F35 only** (not F18) with `reason`, `decision` and `review_by` until it does. Diverging F35 never skips the F18 checklist, install/upgrade commands or database isolation checks.

## F25 Strict Laravel

**Rule.** A product's `AppServiceProvider::boot()` calls:

- `Model::shouldBeStrict(! app()->isProduction())`: lazy loading, silently discarded attributes and missing attributes throw outside production (the checks rules);
- `DB::prohibitDestructiveCommands(app()->isProduction())`: no `migrate:fresh`, `db:wipe` or `migrate:reset` against production;
- `URL::forceHttps(app()->isProduction())`: every generated URL is `https` behind a proxy that terminates TLS;
- `Date::use(CarbonImmutable::class)`: a date passed around is never changed in place;
- `Password::defaults(…)`: one password rule for registration, reset and the settings screen.

Every PHP repo's test setup (`tests/Pest.php` or `tests/TestCase.php`) calls `Http::preventStrayRequests()` and `Process::preventStrayProcesses()`, so a test that forgot its fake fails instead of calling the network or a binary.

**Why.** On 2026-11-25 the four products already did all of the boot calls but `URL::forceHttps` (only signaculum-core), from the starter kit, without a rule that keeps a new product doing them; and the testing rules forbid the network in tests, yet only externa-core enforced it with `Http::preventStrayRequests()`, and no repo stopped stray processes.

**Checked by.** F25: in products, each call in `app/Providers/`; in every PHP repo, both `prevent*` calls under `tests/`.

**Exceptions.** A product that never runs behind TLS (a local-only tool) writes a divergence for `URL::forceHttps`.

## F27 Public APIs

**Rule.** An HTTP API that clients outside the product call (REST, not the Inertia endpoints):

- is versioned in its path, `/api/v1/…`; a breaking change (a removed or renamed field or route, a new required parameter, a changed type or error code) is a new version, `/api/v2`, never a change to `v1`;
- is described by a hand-written OpenAPI 3.1 file in `resources/openapi/<api>-v<N>.yaml`, served at `/api/v<N>/openapi.json`, with a test that fails when a route in `routes/api.php` is missing from the file (`docs/api.md`);
- answers errors in the fleet shape (F11), with named rate limiters and the IETF `RateLimit-Policy` / `RateLimit` fields (draft-ietf-httpapi-ratelimit-headers-12), plus `Retry-After` on a 429 (`docs/api.md`, Limits); `X-RateLimit-*` is deprecated and stays for one minor only;
- retires a version only after announcing it: every response of the old version carries `Deprecation` (RFC 9745) and `Sunset` (RFC 8594) headers for at least six months, the CHANGELOG and the API docs say so, and the version is removed only in a major release.

**Why.** On 2026-11-25 three products had an OpenAPI file (externa-core, instituta-core, signaculum-core) and excubia-app had API routes without one; nothing said how a version ends. Clients of a self-hosted product upgrade on the operator's schedule, not ours, so an API change they cannot see coming breaks them silently.

**Checked by.** F27 (_app_), when `routes/api.php` exists: a `resources/openapi/*-v<N>.yaml` or `.json` file, a test under `tests/` that reads it, and API routes under a `v<N>` prefix.

**Exceptions.** An OAuth or OIDC endpoint keeps the path its RFC or discovery document gives it (`/oauth/token`, `/.well-known/…`) and its RFC error body (the F11 exception).

## F39 OpenAPI 3.1

**Rule.** Every OpenAPI file of a product (`resources/openapi/<api>-v<N>.yaml` or `.json`, F27) declares `openapi: 3.1.x`: 3.1 uses JSON Schema 2020-12, so the schemas are the same language the validators and generated clients read, and `null` is a type instead of 3.0's `nullable`. The file and the routes match exactly, both ways: conformance **C26** fails when a named `api/v<N>` route is missing from the file, when the file documents a path and method under the API prefix that no route serves, and when the file does not declare 3.1.x. C26 finds the file through the `openApiPath` conformance hook or under `resources/openapi/`.

**Why.** On 2026-11-29 instituta-core and signaculum-core described their APIs in 3.1.0, externa-core in 3.0.3, and excubia-app had no file (a C26 divergence, excubia-app#378). C26 only rejected a 3.0 file that also lacked 3.1, so a Swagger 2.0 or version-less file passed, and it never noticed a documented route that had been removed: clients generated from the file called endpoints that no longer exist.

**Checked by.** F39 (_app_) in the conventions check: every `resources/openapi/*-v<N>` file declares 3.1.x. Conformance C26: the exact match in both directions.

**Exceptions.** A product moving from 3.0 writes a C26 and F39 divergence with the issue of the migration and a `review_by` within one release.

## F28 UI quality

**Rule.** A product with a UI (`uiPreset` in `qiick-standards.json`):

- calls the reusable `ui-quality.yml` (theme tokens, contrast, axe smoke) and `drift-check.yml` (registry drift and the standards), with the job ids that give the required check names `ui-quality / ui-quality` and `app-ui-drift / drift`;
- has Pest browser tests (`tests/Browser`) for the flows only a browser proves (navigation, dialogs, keyboard, focus), each run in light and dark (the testing rules);
- copies every screen from a pattern of the UI rules; a new solution is proposed in app-ui, never designed in the product.

**Why.** On 2026-11-25 externa-core, the largest UI in the fleet, did not call `ui-quality.yml`, so its theme-token and contrast regressions were found by hand; the UI rules say what the screens look like, and this convention makes the machines check that they still do.

**Checked by.** F28 (_app_ with `uiPreset`): the workflows call `ui-quality.yml` and `drift-check.yml`, and `tests/Browser/` has a test.

**Exceptions.** A product whose UI is only the starter kit's auth screens may write a divergence for the browser tests until it ships its first own screen.

## F55 AI-readable documentation

**Rule.** Every product and package is understandable to people and to AI agents without scraping HTML. The full page is [`docs/ai-readable-docs.md`](https://github.com/qiick-io/app-ui/blob/develop/docs/ai-readable-docs.md) (Team Leader item 261, decision 2026-12-13 on crawlers).

1. **`llms.txt`** at the repository (or site) root, following [llmstxt.org](https://llmstxt.org/) v2.1: H1 name, blockquote one-liner, H2 link lists to Markdown sources.
2. **Sites** (`"site": true` in `qiick-standards.json` `conventions`) also ship **`llms-full.txt`** generated from the same content as the HTML, Markdown alternates for every public docs/marketing page (`rel="alternate" type="text/markdown"`), product pages that cover what it is / who it is for and not for / alternatives and comparison / install / FAQ, schema.org `SoftwareApplication`, and `FAQPage` only where an FAQ is rendered.
3. **One description:** the README, Packagist (or npm) short description and GitHub repository description use the same one-line summary and the same product/package names.
4. **Context7:** every published Composer package is registered on Context7.
5. **Crawler policy** in `robots.txt` when `conventions.site` is true: retrieval tokens ride on `User-agent: *` (RFC 9309: named groups replace `*`, so empty Allow-only groups would drop path Disallows); **disallow** training/training-control tokens (`GPTBot`, `ClaudeBot`, `CCBot`, `Applebot-Extended`) in named groups. Cite the vendor pages in `docs/ai-readable-docs.md`; re-verify user-agent names before changing the lists. Template: `standards/templates/robots-ai-crawlers.txt`. **`Google-Extended` stays allowed** (decision 2026-12-13: Disallow also stops Gemini grounding; revisit in early 2027 for `User-agent: __usage_ai-training` to block training only — [Google-Extended](https://developers.google.com/crawling/docs/google-extended)).

**Why.** Agents already answer install and comparison questions from our sites. Without a curated map, Markdown sources and a clear training opt-out, they either miss the product or train on content the maintainer did not intend to contribute.

**Checked by.** F55 (_package_ and _app_): `llms.txt` at the repo root. When `conventions.site` is true: robots policy matches and `llms-full.txt` (or `public/llms-full.txt`) is present; `User-agent: *` must not `Disallow: /`. A product with only Laravel's default `public/robots.txt` must not set `site`. Markdown alternates, schema.org, Context7 and one-line parity are reviewed when the repo adopts F55.

**Exceptions.** A package with no public documentation site still ships root `llms.txt` pointing at its README and `docs/`; it leaves `conventions.site` unset until it publishes a site.
