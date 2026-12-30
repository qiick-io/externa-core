> **Managed file.** Generated from qiick-io/app-ui standards. Do not edit in product repos; change `standards/` in app-ui and run the sync from your pinned app-ui ref.

# Data and operations

- **F20 Secrets runbook:** every product has `docs/runbooks/secrets.md`: each secret of `.env.example` and each key file, where it lives, who rotates it, how, what the rotation breaks, and what to do after a leak.
- **F21 Expand / contract:** after the first stable release a schema change never breaks the code of the release before it. Add first (expand), move the data, switch the code, and drop or rename only in a later release (contract), with a `contract:` comment naming the release that stopped using the column.
- **F22 Backup and restore drill:** every product documents what is backed up and how to restore it in `docs/runbooks/backup.md`, and records a restore drill there before its first stable release and at least every quarter after it.
- **F26 Observability with Excubia:** every product requires `qiick/excubia-core` (not `--dev`), keeps an `excubia.json`, schedules `excubia:check` daily, and serves `/health/live` and `/health/ready`; pushing to an `excubia-app` is the operator's choice, configured only through `EXCUBIA_APP_URL` and `EXCUBIA_APP_TOKEN`.
- **F30 Runbooks:** every product keeps `docs/runbooks/deploy.md` (deploy, upgrade and rollback) and `docs/runbooks/incident.md` (first steps, who to tell, what to write down afterwards), next to the secrets and backup runbooks.
- **F62 OpenTelemetry semantic conventions** (decision 2026-12-10): when telemetry is emitted (F29 opt-in off by default), use OTel conventions including scrubbed `url.full` on HTTP client spans, `http.route` when available, TraceId/SpanId on logs, and F10 privacy on attributes and exception messages.

## Where each rule is

With a `conventions` object in `qiick-standards.json`, the standards drift check runs the static checks of F19, F20, F22–F24, F26, F29, F30, F34, F36–F38, F40–F42 and F57; the checks of the rules marked _required before the first stable release_ fail once the CHANGELOG has one, and `--all` lists them before that. **F36–F45 and F57 are staged:** their findings are warnings until the repo lists the id in `conventions.adopted` (`"adopted": ["F36", "F41"]`), and errors for every repo from 2027-03-01, so a standards pin bump never fails on a convention it did not set out to adopt; `migrations-frozen / migrations-frozen` checks F21; `scripts/check-repo-settings.mjs` in app-ui checks that private vulnerability reporting is on and that every published advisory has a CVE ID (F41). An exception is a `conventions.divergences` entry like any other convention.

| Rule                                                                                                                                             | Page                                                                                          |
| ------------------------------------------------------------------------------------------------------------------------------------------------ | --------------------------------------------------------------------------------------------- |
| <a id="f19-security-policy-and-private-reporting"></a>F19 Security policy and private reporting                                                  | [security](security.md#f19-security-policy-and-private-reporting)                             |
| F20 Secrets runbook                                                                                                                              | [this page](#f20-secrets-runbook)                                                             |
| F21 Expand / contract schema changes                                                                                                             | [this page](#f21-expand--contract-schema-changes)                                             |
| F22 Backup and restore drill                                                                                                                     | [this page](#f22-backup-and-restore-drill)                                                    |
| <a id="f23-signed-release-tags"></a>F23 Signed release tags                                                                                      | [supply-chain](supply-chain.md#f23-signed-release-tags)                                       |
| <a id="f24-supply-chain"></a>F24 Supply chain                                                                                                    | [supply-chain](supply-chain.md#f24-supply-chain)                                              |
| F26 Observability with Excubia                                                                                                                   | [this page](#f26-observability-with-excubia)                                                  |
| <a id="f29-privacy"></a>F29 Privacy                                                                                                              | [compliance](compliance.md#f29-privacy)                                                       |
| F30 Runbooks                                                                                                                                     | [this page](#f30-runbooks)                                                                    |
| <a id="f31-security-discovery"></a>F31 Security discovery                                                                                        | [security](security.md#f31-security-discovery)                                                |
| <a id="f32-code-scanning"></a>F32 Code scanning                                                                                                  | [supply-chain](supply-chain.md#f32-code-scanning)                                             |
| <a id="f33-cyclonedx-release-inventory"></a>F33 CycloneDX release inventory                                                                      | [supply-chain](supply-chain.md#f33-cyclonedx-release-inventory)                               |
| <a id="f34-asvs-50-l2"></a>F34 ASVS 5.0 L2                                                                                                       | [security](security.md#f34-asvs-50-l2)                                                        |
| <a id="f36-build-provenance-slsa"></a>F36 Build provenance (SLSA)                                                                                | [supply-chain](supply-chain.md#f36-build-provenance-slsa)                                     |
| <a id="f37-gdpr-records-of-processing-privacy-by-default-and-data-export"></a>F37 GDPR records of processing, privacy by default and data export | [compliance](compliance.md#f37-gdpr-records-of-processing-privacy-by-default-and-data-export) |
| <a id="f38-eu-cyber-resilience-act"></a>F38 EU Cyber Resilience Act                                                                              | [compliance](compliance.md#f38-eu-cyber-resilience-act)                                       |
| <a id="f40-ai-act-transparency-and-accessibility-statements"></a>F40 AI Act transparency and accessibility statements                            | [compliance](compliance.md#f40-ai-act-transparency-and-accessibility-statements)              |
| <a id="f41-cve-for-every-security-advisory"></a>F41 CVE for every security advisory                                                              | [security](security.md#f41-cve-for-every-security-advisory)                                   |
| <a id="f42-owasp-api-security-top-10-and-cwe-top-25-traceability"></a>F42 OWASP API Security Top 10 and CWE Top 25 traceability                  | [security](security.md#f42-owasp-api-security-top-10-and-cwe-top-25-traceability)             |
| <a id="f47-third-party-browser-origins"></a>F47 Third-party browser origins                                                                      | [security](security.md#f47-third-party-browser-origins)                                       |
| <a id="f54-vex-next-to-the-sbom"></a>F54 VEX next to the SBOM                                                                                    | [supply-chain](supply-chain.md#f54-vex-next-to-the-sbom)                                      |
| <a id="f56-http-strict-transport-security"></a>F56 HTTP Strict Transport Security                                                                | [security](security.md#f56-http-strict-transport-security)                                    |
| <a id="f57-cra-classification-and-art-14-reporting"></a>F57 CRA classification and Art. 14 reporting                                             | [compliance](compliance.md#f57-cra-classification-and-art-14-reporting)                       |
| <a id="f58-oauth-20-security-bcp-rfc-9700"></a>F58 OAuth 2.0 Security BCP (RFC 9700)                                                             | [identity](identity.md#f58-oauth-20-security-bcp-rfc-9700)                                    |
| <a id="f59-jwt-bcp-rfc-8725"></a>F59 JWT BCP (RFC 8725)                                                                                          | [identity](identity.md#f59-jwt-bcp-rfc-8725)                                                  |
| <a id="f60-mcp-authorization-revision-2026-07-28"></a>F60 MCP authorization (revision 2026-07-28)                                                | [identity](identity.md#f60-mcp-authorization-revision-2026-07-28)                             |
| <a id="f61-oidc-rp-initiated-and-back-channel-logout"></a>F61 OIDC RP-Initiated and Back-Channel Logout                                          | [identity](identity.md#f61-oidc-rp-initiated-and-back-channel-logout)                         |
| F62 OpenTelemetry semantic conventions                                                                                                           | [this page](#f62-opentelemetry-semantic-conventions)                                          |

F25, F27, F28, F35 and F39 are in the conventions rules, F43–F46 in the repository rules.

## F20 Secrets runbook

**Rule.** Every product keeps `docs/runbooks/secrets.md` with one row per secret: every variable of `.env.example` whose name ends in `KEY`, `SECRET`, `TOKEN`, `PASSWORD` or `DSN` (optionally followed by `_ID`), and every key file (`storage/oauth-*.key`, signing keys in the database). Each row says where the value lives in production (never in git), what it protects, how to rotate it (the command, as `signaculum:rotate-signing-key`), what the rotation breaks (sessions, issued tokens, encrypted columns) and how often it is rotated. A last section, **After a leak**, gives the order: revoke or rotate, invalidate what the secret signed or encrypted, read the audit log for its use, write the incident down. `APP_KEY` is never rotated by replacing it: Laravel's `APP_PREVIOUS_KEYS` keeps old ciphertext readable while the new key takes over.

**Why.** On 2026-11-25 only signaculum-core (`docs/key-rotation-and-backup.md`) and laravel-http-basics (one secret, in its `SECURITY.md`) wrote down how to rotate a secret. The other products had rotation code (`RotateApiKeyAction`, `RotateProjectTokenAction`) but no page that lists their secrets, so after a leak the operator has to find them in the code under pressure, and a forgotten one stays valid.

**Checked by.** F20 (_app_): `docs/runbooks/secrets.md` exists, names every secret-like variable of `.env.example` and has an **After a leak** section.

**Exceptions.** A variable that only looks like a secret (`PUSHER_APP_KEY`, a public client id) is still listed, with "public, not a secret" as what it protects; the list stays complete and the check stays simple.

## F21 Expand / contract schema changes

**Rule.** Once migrations freeze, schema changes use new migrations (the migration contract in the code rules). After the first stable release, a release runs its migrations while the previous release's code may still serve requests (rolling deploys, queue workers that finish their jobs, a rollback), so no migration may break that code:

1. **Expand** (release N): add the new column or table, nullable or with a default; write both the old and the new place; backfill in chunks (a queued job or a `<app>:` command, not one `UPDATE` in the migration).
2. **Switch** (release N or N+1): read only the new place; stop writing the old one.
3. **Contract** (release N+1 or later, never the release that switched): drop or rename the old column or table. The migration's `up()` carries a comment `// contract: <column or table> unused since vX.Y.Z`, naming the released tag whose code no longer reads or writes it.

A type change (`->change()`) that only widens (a longer string, a bigger integer, nullable) breaks nothing and carries `// expand-safe: <why>` instead. A new `NOT NULL` column without a default is an expand step done wrong: add it nullable, backfill, then make it `NOT NULL` in a later release. Packages follow the same rule, because a product upgrades the package before it deploys its own code.

**Why.** The migration contract (decision of 2026-11-20) freezes released migrations, so a mistake can no longer be edited away after 1.0; and every qiick product is self-hosted with an upgrade command, so the window in which old code meets the new schema is the operator's whole deploy, not a second. A `dropColumn` in the same release as the code change turns that window into errors, and a rollback to the previous release into a broken app.

**Checked by.** `migrations-frozen / migrations-frozen` (`standards/scripts/migrations-frozen.sh`), once the repo has a stable tag: every migration added since the latest stable tag whose `up()` drops, renames or changes a column or table needs the `contract:` comment with a tag that exists and is not newer than the latest stable tag, or the `expand-safe:` comment (`standards/scripts/check-expand-contract.mjs`). Packages call the same workflow.

**Exceptions.** A table no released code ever used (created and dropped between two releases) needs no contract step; its migration carries `// contract: never released`. A deliberate breaking schema change in a new major version is a divergence with its upgrade notes.

## F22 Backup and restore drill

**Rule.** Every product keeps `docs/runbooks/backup.md` (written from `standards/templates/runbook-backup.md` when the repo adopts the conventions) with:

- **What is backed up:** the database, the storage disks with user files, the `.env` (with `APP_KEY`) and every key file, each with where the copy goes (off the application host), how often, how long it is kept, and how it is encrypted. A backup without `APP_KEY` cannot decrypt encrypted columns; it is kept apart from the database copy, never next to it.
- **Restore:** the steps in order, ending with the app's health check (`GET /health/ready`) and the commands that must not run after a restore (a key rotation that would retire the restored key).
- **Restore drills:** a table with one row per drill (`| Date | Version | Result | Time to restore |`): a real restore of a real backup into an empty environment, following the page, with what went wrong fixed on the page in the same PR.

The first drill is recorded before the first stable release; after it, at least one drill every 92 days.

**Why.** On 2026-11-25 signaculum-core and instituta-core documented their backups, and no product had ever recorded a restore. A backup that has never been restored is a hope: missing `APP_KEY`, a disk nobody listed, or a dump from the wrong database are found during the first restore, and the first restore should not be the incident.

**Checked by.** F22 (_app_): `docs/runbooks/backup.md` exists with the three sections; once the CHANGELOG has a stable release, the newest drill is at most 92 days old.

**Exceptions.** None. A product without a production installation still records the drill against its demo or test data before 1.0.

## F26 Observability with Excubia

**Rule.** Every product watches itself with Excubia, the fleet's own health check:

- `qiick/excubia-core` in `require` (not `require-dev`), with an `excubia.json` at the repo root that says which checks apply and leaves `app`, `runtime` and `exceptions` off: the operator turns them on.
- `excubia:check` is scheduled daily with `onOneServer()`, so the stored result is fresh for the health endpoint and the upgrade command.
- `GET /health/live` and `GET /health/ready` (the backend rules) answer outside auth; the Excubia health endpoint (`excubia/health`, Oh Dear format) is optional and needs `EXCUBIA_HEALTH_SECRET`.
- An operator who runs an `excubia-app` sets `EXCUBIA_APP_URL` and `EXCUBIA_APP_TOKEN` in the environment (never in `excubia.json`: the token is a secret, F20) and turns on `runtime` and `exceptions`; exceptions are masked by Excubia before they leave.
- Logs follow F10 (structured, same keys, no personal data), so a pushed exception carries `request_id` and nothing personal.

**Dependency readiness reports.** Excubia's headline counts findings for locked direct production Composer requirements. Show development-only findings as the difference from a full-scope scan of the same commit, using the same collector build, planning target, and expanded Packagist metadata capture. Report the commit or lock hash, collector revision, target (Laravel `14.0.0` for the Laravel 13 cohort), metadata timestamp, scope, hard count, prerelease-only count, and unchecked count. Compare raw findings and display operational dismissals separately. An unavailable source or missing target is unknown. Use a Composer dry-run solve of the full dependency graph in both scopes to gate the upgrade once a stable target exists.

**Why.** On 2026-11-25 only excubia-app required `qiick/excubia-core`; the other products had health routes but nothing that checks their own posture (debug mode, caches, failed jobs, end-of-life PHP, vulnerable lock files) after install. The fleet already has the tool; each product finding out on its own that its scheduler stopped is the gap.

**Checked by.** F26 (_app_): `composer.json` requires `qiick/excubia-core`, `excubia.json` exists and has no `app.token`, the schedule runs `excubia:check` (or `excubia:push`), and `routes/health.php` (or the routes) serve `health/live` and `health/ready`.

**Exceptions.** excubia-app is Excubia's own dashboard: it requires the package like any product, and its `app.url` may point at itself.

## F30 Runbooks

**Rule.** Every product keeps its runbooks in `docs/runbooks/`, written for the operator at 3 a.m.: commands to copy, in order, and what each one's success looks like.

- `deploy.md`: the deploy and upgrade steps (`<app>:upgrade`, migrations, cache rebuild, queue restart), what to check after (`/health/ready`, `excubia:check`), and a **Rollback** section: the previous release's code against the current schema (expand / contract makes that safe, F21), and the restore (`backup.md`) when it is not.
- `incident.md`: the **First steps** (maintenance mode or not, where the logs are, how to stop a runaway queue), who to tell and how (a security incident follows `SECURITY.md`; Art. 14 reporting follows F57 / `GOVERNANCE.md`), and **After the incident**: a dated entry in the page's log with cause, impact and the PR that fixes the cause.
- `secrets.md` (F20) and `backup.md` (F22).

A runbook step that turned out wrong during a real deploy or incident is corrected in the next PR.

**Why.** On 2026-11-25 no repo had a runbook directory: deploy and upgrade steps were spread over READMEs and `docs/upgrade.md` pages, and no product said how to roll back or what to do first in an incident. Every qiick product is self-hosted, so the operator, not the maintainer, is the one who needs the page.

**Checked by.** F30 (_app_): `docs/runbooks/deploy.md` with a **Rollback** section and `docs/runbooks/incident.md` with **First steps** and **After the incident**. Adopting the conventions writes all four runbooks from `standards/templates/`.

## F62 OpenTelemetry semantic conventions

**Rule.** Telemetry is off by default. Under F29, any feature that sends telemetry off-server requires operator opt-in and disclosure in `docs/privacy.md`. When a product or package collects or emits telemetry, it uses [OpenTelemetry semantic conventions](https://opentelemetry.io/docs/specs/semconv/) for resource, HTTP, exception and log correlation attributes:

- **Resource:** `service.name` on the resource.
- **HTTP server spans:** `http.request.method`, `http.response.status_code` when a response status was sent, and `http.route` when a low-cardinality server route template is available.
- **HTTP client spans:** include `url.full` with credentials removed and sensitive query values scrubbed ([HTTP span conventions](https://opentelemetry.io/docs/specs/semconv/http/http-spans/)). Do not emit raw URLs with secrets or personal data. Omitting `url.full` entirely is a documented divergence from the stable client convention, not the fleet default.
- **Logs:** when trace context exists, record `TraceId` and `SpanId` on the log record ([Logs Data Model](https://opentelemetry.io/docs/specs/otel/logs/data-model/#trace-context-fields)). Exception logs follow the [exception semantic conventions](https://opentelemetry.io/docs/specs/semconv/exceptions/exceptions-logs/).
- **Privacy (F10):** keep secrets and personal data out of telemetry attributes, including structured log and exception attributes, as well as log bodies, exception messages and captured stack traces. This includes emails, tokens, passwords, raw Authorization headers and unredacted URLs containing sensitive values.

The first delivery shape (OpenTelemetry-shaped internal logs, an optional Excubia OTLP adapter, or both) is a product choice; this rule binds the attribute contract whenever telemetry exists, not a mandatory OTLP exporter.

**Why.** Approved with the general standards on 2026-12-10. Existing Excubia envelopes and reserved trace IDs were not mapped to a shared attribute vocabulary, so correlating a request across products meant reading each repo's private field names.

**Checked by.** Review of any new telemetry or OTLP adapter; Excubia and HTTP package docs when they emit correlation fields. No static conventions check yet: most products emit no telemetry today, and a vacant check would pass vacuously.

**Exceptions.** Protocol-specific health or ingest contracts that already freeze field names keep those names on the wire and map them at the telemetry boundary.
