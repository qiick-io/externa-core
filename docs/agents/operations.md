<!-- Generated from qiick-io/app-ui standards: do not edit, run the sync. -->

# Security, data and operations

Operations rules F19–F24, F26, F29–F34, F36–F38, F40–F42 and F47 cover vulnerability reporting, secrets, migrations, backups, releases and their provenance, observability, privacy, browser requests, the EU regulations a product must meet, incident response and security verification. F25, F27, F28, F35 and F39 are in the conventions rules, F43–F46 in the repository rules.

- **F19 Security policy:** every repo has a `SECURITY.md` (supported versions, how to report, response time) and GitHub private vulnerability reporting switched on, because the policy sends reporters there.
- **F20 Secrets runbook:** every product has `docs/runbooks/secrets.md`: each secret of `.env.example` and each key file, where it lives, who rotates it, how, what the rotation breaks, and what to do after a leak.
- **F21 Expand / contract:** after the first stable release a schema change never breaks the code of the release before it. Add first (expand), move the data, switch the code, and drop or rename only in a later release (contract), with a `contract:` comment naming the release that stopped using the column.
- **F22 Backup and restore drill:** every product documents what is backed up and how to restore it in `docs/runbooks/backup.md`, and records a restore drill there before its first stable release and at least every quarter after it.
- **F23 Signed release tags:** the maintainer creates release tags locally with `git tag -s`; the release workflow runs `signed-tag / verified`, which fails unless GitHub shows the tag as Verified, and every publishing job needs it.
- **F24 Supply chain:** lock files committed in products; `composer audit` and `npm audit --omit=dev --audit-level=high` on every PR and every night; Dependabot for Composer, npm and GitHub Actions; every accepted advisory written down with a reason and a date; release artefacts (Docker images, archives) carry a build provenance attestation.
- **F26 Observability with Excubia:** every product requires `qiick/excubia-core` (not `--dev`), keeps an `excubia.json`, schedules `excubia:check` daily, and serves `/health/live` and `/health/ready`; pushing to an `excubia-app` is the operator's choice, configured only through `EXCUBIA_APP_URL` and `EXCUBIA_APP_TOKEN`.
- **F29 Privacy:** every product keeps `docs/privacy.md`: the personal data it stores (table and column), why, for how long, which processors and outbound destinations receive any of it, and how a person's data is exported and erased. No telemetry, ever, unless the operator turns it on.
- **F30 Runbooks:** every product keeps `docs/runbooks/deploy.md` (deploy, upgrade and rollback) and `docs/runbooks/incident.md` (first steps, who to tell, what to write down afterwards), next to the secrets and backup runbooks.
- **F31 Security discovery:** every deployed product and the three marketing sites serve an RFC 9116 `/.well-known/security.txt` with a private reporting contact, an expiry within a year, `Preferred-Languages: en, it`, and a policy link.
- **F32 Code scanning:** public `qiick-io` repositories run CodeQL and OpenSSF Scorecard weekly and on pushes to `develop`. They use standard hosted runners, display a Scorecard badge and report to GitHub code scanning. PHP uses PHPStan at max and the existing checks.
- **F33 Release inventory:** every GitHub release attaches a CycloneDX SBOM. Release artefacts that already carry build provenance also carry an SBOM attestation.
- **F34 ASVS 5.0 L2:** every product uses `docs/asvs.md` as its security checklist. Record a status and evidence for every OWASP ASVS 5.0.0 Level 1 and Level 2 requirement, including why an item does not apply and which qiick package owns any inherited control.
- **F36 Build provenance (SLSA):** every repo's GitHub release calls `release-sbom.yml` from a job on `release: published` that grants `contents`, `id-token` and `attestations: write`; the workflow builds the SBOMs and a source archive from the signed tag in a read-only job, attests them in a job that only signs, publishes them in a job that only writes assets, and verifies the published copies with `gh attestation verify`.
- **F37 GDPR records, privacy by default and export** (_required before the first stable release_): `docs/privacy.md` also holds the **Records of processing** (GDPR Art. 30) and **Privacy by default** (Art. 25) sections, and a person's data is exported by one `<Package>Exporter` per package that mirrors its eraser, run by the product's export orchestrator, which serves the access (Art. 15) and portability (Art. 20) answers from it.
- **F38 EU Cyber Resilience Act** (_required before the first stable release_): `SECURITY.md` declares the support period (an end date per supported line) and a **Security updates** section (free, separate security releases, how users are told); every repo attaches an SBOM to its releases (F33, F36) and handles vulnerabilities as F19 and F41 say.
- **F40 AI Act and accessibility statements** (_required before the first stable release_): every product publishes `docs/accessibility-statement.md` (EAA / EN 301 549, from the WCAG 2.2 AA checks of the UI rules); a product with AI features also publishes `docs/ai-transparency.md` (EU AI Act Art. 50: what is AI-generated, which provider, what the operator must tell users).
- **F41 CVE for every advisory:** a published security advisory carries a CVE ID, assigned under the CVE counting rules by GitHub (a CNA) or the relevant CNA before the advisory is published; `SECURITY.md` says so, and the security-release procedure below has the step.
- **F42 OWASP API Top 10 and CWE Top 25:** every product keeps `docs/security-traceability.md`, one row per OWASP API Security Top 10 2023 risk and per 2025 CWE Top 25 weakness, with a status and the test or control that covers it.
- **F47 Third-party browser origins:** products self-host browser dependencies, including fonts, bundled libraries and Reverb. Each product commits `standards/third-party-origins.json` with a reason for every third-party origin the browser needs. Standards drift checks browser sources and CSP, and the same check runs on production CSS and JavaScript after the build.

With a `conventions` object in `qiick-standards.json`, the standards drift check runs the static checks of F19, F20, F22–F24, F26, F29, F30, F34, F36–F38 and F40–F42; the checks of the rules marked _required before the first stable release_ fail once the CHANGELOG has one, and `--all` lists them before that. **F36–F45 are staged:** their findings are warnings until the repo lists the id in `conventions.adopted` (`"adopted": ["F36", "F41"]`), and errors for every repo from 2027-03-01, so a standards pin bump never fails on a convention it did not set out to adopt; `migrations-frozen / migrations-frozen` checks F21; `scripts/check-repo-settings.mjs` in app-ui checks that private vulnerability reporting is on and that every published advisory has a CVE ID (F41). An exception is a `conventions.divergences` entry like any other convention.

## F19 Security policy and private reporting

**Rule.** Every repo has `SECURITY.md` at its root (or in `.github/`) with three sections: **Supported versions** (which versions get security fixes), **Reporting a vulnerability** (GitHub private vulnerability reporting on the repo's Security tab, never a public issue; acknowledgement within 72 hours) and what the repo treats as critical. "Private vulnerability reporting" is on in the repo's settings. A fix ships as a patch release with a `Security` entry in the CHANGELOG and a GitHub security advisory; a finding that spans packages is coordinated in each repo's advisory. A repo without one starts from `standards/templates/SECURITY.md`.

**Why.** On 2026-11-25, 16 of the 19 repos had a `SECURITY.md` and almost all of them told reporters to use private vulnerability reporting, but it was switched on in three (excubia-app, externa-core, excubia-core): a reporter who followed the policy found no button and had only a public issue left. app-ui, externa-bruno and two starters had no policy at all.

**Checked by.** F19 in the conventions check: `SECURITY.md` exists and has the supported versions and reporting sections. `scripts/check-repo-settings.mjs`: private vulnerability reporting is enabled (`gh api repos/<repo>/private-vulnerability-reporting`).

**Exceptions.** A private repo (foruli-core) cannot receive outside reports; its policy names the maintainer as the only channel, and the setting check skips it.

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

## F23 Signed release tags

**Rule.** The maintainer creates every release tag on their own machine, signed: `git tag -s vX.Y.Z -m vX.Y.Z <merge commit>` with a GPG or SSH key registered on GitHub as a signing key (`git config tag.gpgSign true` makes every annotated tag signed), then pushes it. A tag created in the GitHub UI, by `gh release create` on a missing tag, or by an agent is not signed and fails. Every repo that tags releases has a workflow on `push: tags: ['v*']` that calls the reusable `signed-tag.yml` with the job id `signed-tag`; the check `signed-tag / verified` fails unless the tag is an annotated tag that GitHub shows as **Verified**. Every job that publishes from the tag (GitHub Release, Docker image, package) `needs: signed-tag`.

```yaml
on:
    push:
        tags: ['v*']

jobs:
    signed-tag:
        uses: qiick-io/app-ui/.github/workflows/signed-tag.yml@<sha> # vX.Y.Z
    docker-image:
        needs: signed-tag
        # …
```

**Why.** On 2026-11-25 every release tag of the fleet was a lightweight tag: it carries no signature, so nothing proves that the maintainer, and not a leaked token or a compromised account, chose that commit for the release. The `release tags: immutable` ruleset stops a tag from moving after it is pushed; the signature proves who pushed it. Composer and Packagist install by tag, so the tag is the release.

**Checked by.** `signed-tag / verified` on every tag push (the reusable workflow reads `gh api repos/<repo>/git/tags/<sha>` and its `verification`). F23 in the conventions check: the repo's workflows call `signed-tag.yml`.

**Exceptions.** Tags pushed before 2026-11-25 stay as they are (immutable); the rule starts with the next release of each repo.

## F24 Supply chain

**Rule.**

- **Lock files:** a product commits `composer.lock` and its npm lock file and installs from them in CI (`composer install`, `npm ci`). A package commits neither, because the product's lock decides; its CI tests both ends (`lowest` and `stable`, the package matrix).
- **Audits:** every PHP repo runs `composer audit` and every repo with a `package.json` runs `npm audit --omit=dev --audit-level=high` on every pull request and on the nightly run, failing on an advisory. An advisory that does not apply (the vulnerable function is never called, no fix exists yet) is accepted in `composer.json` `config.audit.ignore` with its reason, or for npm in `docs/dependencies.md`, with the date to look again; an acceptance without a reason is a finding.
- **Dependabot:** `.github/dependabot.yml` covers `composer`, `npm` (where there is a `package.json`), `docker` (where the product builds an image) and `github-actions`. Use the fleet's weekly minor and patch groups. The `github-actions` entry ignores `qiick-io/app-ui*` so the standards sync owns the reusable workflow pins. Security updates are on in the repo settings. [Dependabot template](https://github.com/qiick-io/app-ui/blob/develop/standards/templates/dependabot.yml)
- **New dependencies** need the maintainer's OK and a row in the dependency register (the dependency rules); actions are pinned by SHA (F15).
- **Provenance:** a workflow that publishes a Docker image or a release archive attests it with `actions/attest-build-provenance`, so an operator can check with `gh attestation verify` that the artefact was built by the repo's workflow from the signed tag (F23).

**Why.** On 2026-11-25 `composer audit` ran in six of the eight packages and in one product (externa-core); `npm audit` only in externa-core, although every product ships a frontend; Dependabot was configured in eight of the nineteen repos; no workflow attested what it built. The products are what operators install, so the products are where an unaudited dependency reaches a server.

**Checked by.** F24 in the conventions check: a PHP repo's workflows run `composer audit`, a repo with `package.json` runs `npm audit` (or `pnpm audit`), `.github/dependabot.yml` lists `github-actions` and the repo's package ecosystems, a product has `composer.lock`, and a workflow that pushes an image (`docker/build-push-action` with `push: true`) also runs `attest-build-provenance`.

**Exceptions.** A repo without a release artefact (packages: Packagist builds from the tag) needs no attestation.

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

## F29 Privacy

**Rule.** Every product keeps `docs/privacy.md` (from `standards/templates/privacy.md`) with:

- **Personal data:** a table of every table and column that holds personal data (name, email, IP address, user agent, free text a person typed, files they uploaded), with the purpose and the retention (F9: the prune command, or "until the account is erased").
- **Processors and outbound destinations:** every service that receives any of it (mail provider, storage, an AI provider, an OIDC provider, a webhook target the operator configures), and what it receives.
- **Export and erasure:** how a person's data is exported (format, command or screen) and erased, and what is kept after erasure and why (the activity log, anonymised).
- **Telemetry:** none by default. A feature that sends anything off the server is off until the operator turns it on, and this page names it.

A PR that adds a column or an outbound call with personal data updates the page in the same PR.

**Why.** On 2026-11-25 no product had a privacy page, although every one stores emails, IP addresses (the activity log adds `ip` and `user_agent` to every entry, the backend rules) and user content, and several send data to AI providers and mail services that the operator chooses. An operator who must answer a data protection request, or write their own record of processing, has to read the code today.

**Checked by.** F29 (_app_): `docs/privacy.md` exists with the four sections. Whether it is complete is a review question; the logging check (F10) keeps personal data out of logs.

**Exceptions.** None.

## F30 Runbooks

**Rule.** Every product keeps its runbooks in `docs/runbooks/`, written for the operator at 3 a.m.: commands to copy, in order, and what each one's success looks like.

- `deploy.md`: the deploy and upgrade steps (`<app>:upgrade`, migrations, cache rebuild, queue restart), what to check after (`/health/ready`, `excubia:check`), and a **Rollback** section: the previous release's code against the current schema (expand / contract makes that safe, F21), and the restore (`backup.md`) when it is not.
- `incident.md`: the **First steps** (maintenance mode or not, where the logs are, how to stop a runaway queue), who to tell and how (a security incident follows `SECURITY.md`), and **After the incident**: a dated entry in the page's log with cause, impact and the PR that fixes the cause.
- `secrets.md` (F20) and `backup.md` (F22).

A runbook step that turned out wrong during a real deploy or incident is corrected in the next PR.

**Why.** On 2026-11-25 no repo had a runbook directory: deploy and upgrade steps were spread over READMEs and `docs/upgrade.md` pages, and no product said how to roll back or what to do first in an incident. Every qiick product is self-hosted, so the operator, not the maintainer, is the one who needs the page.

**Checked by.** F30 (_app_): `docs/runbooks/deploy.md` with a **Rollback** section and `docs/runbooks/incident.md` with **First steps** and **After the incident**. Adopting the conventions writes all four runbooks from `standards/templates/`.

## F31 Security discovery

Serve `/.well-known/security.txt` over HTTPS with `Content-Type: text/plain; charset=utf-8`. Keep it in the deployment's public files, reachable before authentication, locale redirects and catch-all routes. Public repositories use the repository's `https://github.com/qiick-io/<repo>/security/advisories/new` for `Contact` and an HTTPS link to its `SECURITY.md` for `Policy`. Use a UTC RFC 3339 timestamp for `Expires`, at most 365 days out, and renew it as a source change. Set `Preferred-Languages: en, it`. See [RFC 9116](https://www.rfc-editor.org/rfc/rfc9116.html).

The three sites with private source repositories, `qiick-website`, `qiick-docs`, and `lucagiardi-website`, use the public app-ui repository's private reporting form and the Websites section of its `SECURITY.md`.

TODO: Add a `security@` mailbox as a second `Contact` once the maintainer sets it up.

**Checked by.** `fleet-security-check.yml` validates the source file and policy, fails on expired or invalid dates, and emits a warning when 30 days or less remain. Run it on pull requests and weekly. Verify the deployed URL by requesting it anonymously and checking for status 200, the UTF-8 content type and the reporting contact. GitHub's [private reporting form](https://docs.github.com/en/code-security/how-tos/report-and-fix-vulnerabilities/configure-vulnerability-reporting/configure-for-a-repository) needs the maintainer to enable it on the public repository.

## F32 Code scanning

Call the pinned `codeql.yml` and `scorecard.yml` reusable workflows on pushes to `develop` and weekly. CodeQL analyzes `actions` and `javascript-typescript` where there is JavaScript or TypeScript source. CodeQL [does not support PHP](https://docs.github.com/en/code-security/tutorials/customize-code-scanning/prepare-code-for-analysis). Packages gate on PHPStan at `max` and retain their existing checks. Apps keep their existing PHPStan gate and run a separate advisory `max` pass until they can enforce that level.

Pin every app-ui reusable workflow to a full commit SHA reachable from app-ui's `develop`, `main`, or a published tag. Use that same SHA for any `standards-ref` input. After a squash merge, use the squash commit from the target branch. A pin to the pull request head can stop resolving when GitHub deletes the source branch.

Upload the Scorecard SARIF to GitHub code scanning. OpenSSF Scorecard rejects any push outside the repository's default branch, so `scorecard.yml` skips those runs; the weekly schedule and pushes to the default branch still produce SARIF. Scorecard publishes badge data from the default branch, so include pushes to `main` when it is the default branch. Add the [official Scorecard badge](https://github.com/ossf/scorecard-action#scorecard-badge) to the README. Keep both scans outside the required checks. Use standard GitHub-hosted Ubuntu runners on public `qiick-io` repositories only. Private repositories and the marketing sites are outside F32.

**Checked by.** `fleet-security-check.yml` verifies the public repository's scanner calls, triggers and README badge. The workflow runs show whether GitHub accepted the SARIF and Scorecard published the badge data.

## F33 CycloneDX release inventory

Call `release-sbom.yml` from the GitHub release workflow on `release: published`. It verifies the release tag (F23), checks out the tagged source and attaches `composer.cdx.json` for the Composer project, `npm.cdx.json` for the npm project, or both. Use [cyclonedx/cyclonedx-php-composer](https://github.com/CycloneDX/cyclonedx-php-composer) and [@cyclonedx/cyclonedx-npm](https://github.com/CycloneDX/cyclonedx-node-npm) with pinned versions. Products use the release locks. Libraries without a Composer lock record a release-time production resolution of their manifest.

For an artefact that already has build provenance, also use [`actions/attest-sbom`](https://github.com/actions/attest-sbom) on the same artefact path or digest and the matching CycloneDX JSON. Keep the attestation step next to the provenance step and grant `id-token: write` and `attestations: write` to that job. The maintainer continues to create the tag and publish the GitHub release.

**Checked by.** `fleet-security-check.yml` checks the caller and looks for an SBOM attestation alongside an existing build provenance action. The release job fails if no production inventory can be generated or uploaded.

**Exceptions.** None.

## F34 ASVS 5.0 L2

**Rule.** Use [OWASP ASVS 5.0.0](https://asvs.owasp.org/downloads/) Level 2 as the single product security checklist. Start from the [ASVS register template](https://github.com/qiick-io/app-ui/blob/develop/standards/templates/asvs.md) and keep one row per Level 1 and Level 2 requirement with its versioned OWASP ID. Keep an out-of-scope row with the reason it does not apply. Review affected rows when a surface, runtime setting, dependency or supporting test changes.

Record **Met** when evidence covers the entire requirement, **Partial** when evidence covers part of it, **Not applicable** when the relevant feature or architecture is out of scope, and **Gap** when the requirement lacks a substantiated control. Cite the test name, source file or deployment setting and describe what it proves or what remains to verify. Track each Gap with a GitHub issue titled `[asvs]` and link it in the row. Follow F19 for sensitive details and use a public issue only for safe remediation tracking. A filled register records the current assessment and can contain open gaps.

**Mapping F12.** Map the properties and covering tests in a package's `docs/security-checklist.md` to the corresponding ASVS requirement IDs. Confirm the installed version and that the product's runtime configuration and call sites use the tested path. Name the Composer package in the **Owner package** column and link to its versioned F12 row or named test, along with any product evidence. A package entry can support several ASVS rows, and a row can inherit evidence from multiple packages. Keep **Partial** if the inherited evidence covers only part of the product requirement.

**Checked by.** F34 (_app_) in standards drift checks for `docs/asvs.md`, complete and unique Level 1 and Level 2 IDs, a supported status and non-empty evidence in every row, and an issue reference in every Gap row. Use a GitHub issue URL or a local `#123` reference. Review verifies the issue prefix and whether the evidence and scope justify the status.

## F36 Build provenance (SLSA)

**Rule.** Every repo's GitHub release workflow calls the reusable `release-sbom.yml` on `release: published` (F33). The **job that calls it** grants `contents: write`, `id-token: write` and `attestations: write`: a reusable workflow cannot raise its caller's permissions, and a grant on another job does not reach it.

```yaml
on:
    release:
        types: [published]

jobs:
    release-sbom:
        uses: qiick-io/app-ui/.github/workflows/release-sbom.yml@<sha> # vX.Y.Z
        permissions:
            contents: write
            id-token: write
            attestations: write
```

After the signed tag check (F23) the workflow runs three jobs, each with only what it needs:

1. **`inventory`** (`contents: read`, no OIDC token): generates the CycloneDX inventories with the pinned Composer and npm tools and builds `<repo>-<tag>.tar.gz` with `git archive` from the tag. The dependency tooling never sees a write or signing permission.
2. **`attest`** (`id-token: write`, `attestations: write`): signs the files it downloads with [`actions/attest`](https://github.com/actions/attest): [SLSA build provenance](https://slsa.dev/spec/v1.0/provenance) for the archive and every inventory, and one SBOM attestation per inventory bound to the archive.
3. **`publish`** (`contents: write`): uploads each file unless the release already has an asset of that name with the **same SHA-256**; an asset with other bytes fails the job (delete it and rerun). It then downloads every asset back, compares it byte for byte, runs `gh attestation verify` on the downloaded copy with the signer workflow, the tag and its commit, and checks that each inventory is exactly the predicate of an SBOM attestation on the archive. Each inventory gets a serial number derived from repo, tag and file (`actions/attest` requires one, and `--output-reproducible` leaves it out), so a rerun builds the same bytes.

A workflow that publishes something else (a Docker image, F24) attests that artefact the same way in its own job. The signing certificate names the reusable workflow in app-ui, not the calling repo, so every verification passes `--signer-workflow`; with `--repo` alone, `gh` expects the caller to be the signer and rejects a correct attestation. An operator verifies a download with:

```bash
gh attestation verify <repo>-vX.Y.Z.tar.gz --repo qiick-io/<repo> \
    --signer-workflow qiick-io/app-ui/.github/workflows/release-sbom.yml --source-ref refs/tags/vX.Y.Z
gh attestation verify <repo>-vX.Y.Z.tar.gz --repo qiick-io/<repo> \
    --signer-workflow qiick-io/app-ui/.github/workflows/release-sbom.yml --source-ref refs/tags/vX.Y.Z \
    --predicate-type https://cyclonedx.org/bom
```

The `published` event fires after the release is public, so for a few minutes a release has no inventory yet, and a failed run leaves it without one until it is rerun; the run never leaves stale bytes behind. Repos do not use GitHub's immutable releases (which reject assets added after publishing); turning them on means publishing from a draft first, a change to this rule. A release created with a workflow's own `GITHUB_TOKEN` starts no `release` workflow: the maintainer publishes releases with their own account (the release rules).

**Why.** On 2026-11-29 no workflow in the fleet attested anything: `release-sbom.yml` attached inventories that nothing tied to the code, and F24 asked for provenance only where an image is pushed. Packagist installs from the tag, so the archive of the signed tag is what a self-hosted operator runs; provenance proves that this repo's workflow built it from that tag, and the SBOM attestation proves which dependencies the inventory belongs to. `actions/attest` is the upstream action for both modes (`attest-build-provenance` v4 and `attest-sbom` are wrappers over it). The review of the first version split the jobs so that third-party tooling never runs next to a signing token, and made a rerun compare digests instead of names.

**Checked by.** F36 in the conventions check, on the exact caller job: its workflow runs on `release: types: [published]`, and its own `permissions` (or the workflow's, when the job has none) grant the three writes. F24 and `fleet-security-check.yml` (F33) read attestation steps one by one: `actions/attest` with `sbom-path` is an SBOM attestation, without it provenance.

**Exceptions.** A private repository cannot attest on the fleet's GitHub plan (artifact attestations need GitHub Enterprise Cloud there); it diverges F36 with that reason.

## F37 GDPR records of processing, privacy by default and data export

_Required before the first stable release_ (the fleet's definition: the first CHANGELOG version without a pre-release suffix, `0.8.0` included).

**Rule.** `docs/privacy.md` (F29, from `standards/templates/privacy.md`) also has:

- **Records of processing:** the GDPR Art. 30 record the operator, as controller, copies into their own: each processing activity with its purpose, legal basis (Art. 6), categories of people and data, recipients, transfers outside the EEA and the retention. The page describes the product; the operator fills the organisation's own columns.
- **Privacy by default:** what the product does out of the box (Art. 25): which optional processing is off until the operator turns it on, which fields are optional, the shortest retention the product allows, and that nothing leaves the server unless configured (the telemetry section).
- **Export and erasure:** the export next to the erasure: the screen or `<app>:export-personal-data` command, the format (JSON, UTF-8, one object per package) and what is left out and why. The two rights differ, and the page says which data serves which: **access** (Art. 15) covers all the personal data the product holds about the person, with the purposes, recipients and retention this page lists; **portability** (Art. 20) covers only the data the person provided, processed by automated means on consent or contract, in a machine-readable format. The export marks each store as `provided` (portable) or `observed` (access only); the operator decides what to disclose for each request.

The export **mirrors the erasure contract** (the erasure rules), so the eraser's store list is the inventory both read: every package with a `<Package>Eraser` ships `final class Qiick\<Package>\Export\<Package>Exporter` with

```php
/** @api GDPR Art. 15 / 20 export of one person's data held by this package. */
public function export(
    string $userId,
    string $userPublicId,
    array $publicIds = [],        // list<string>, the same trust boundary as the eraser's
    ?string $organisationId = null,
): array;                         // array<string, array{basis: 'provided'|'observed', rows: list<array<string, scalar|null>>}>: store => rows (a row may carry its own 'basis')
```

The store names are exactly the eraser's (`ErasureReport`), never sub-stores. A store that mixes data the person provided with data the package observed takes `observed`, the conservative floor, and each row carries its own `basis` (`provided` or `observed`), which overrides the store's: an API key, for example, exports a `provided` row (its name, scopes and limits) and an `observed` row (its usage and lifecycle stamps). A row without `basis` has the store's.

It resolves from the container without arguments, reads the same stores the eraser writes (the store names of `ErasureReport`), writes nothing, logs nothing personal, decrypts what the person may read, leaves out secrets (password hashes, token hashes, keys) and returns plain JSON-encodable values. The product's export orchestrator calls every exporter, adds its own tables, and returns one document `{"product": …, "exported_at": "<RFC 3339 UTC>", "packages": {"<package>": {…}}}`; the action is audited like the erasure, without the content.

**Why.** On 2026-11-29 only excubia-app had a privacy page, and its export section said "There is no self-service export yet"; the erasers existed in every package (E1–E14) but nothing could answer an access request. An operator must answer one within a month (Art. 12(3)), and must keep a record of processing (Art. 30) that they can only write from what the product tells them. The same per-package shape as the erasers means the same stores are covered by both, and a new store missing from the export shows up next to its eraser.

**Checked by.** F37, once the CHANGELOG has a stable release: _app_ `docs/privacy.md` has **Records of processing** and **Privacy by default**; _package_ a `src/Erasure/*Eraser.php` has a matching `src/Export/*Exporter.php`, and a test runs the exporter next to its eraser. That test, the repo's export conformance test, proves the exporter returns exactly the eraser's store names, a `basis` on every store, `provided` or `observed` on every row that sets one, JSON scalars only, no secrets, and no writes.

**Exceptions.** A package that stores no personal data has no eraser and needs no exporter.

## F38 EU Cyber Resilience Act

_Required before the first stable release_ (the fleet's definition: the first CHANGELOG version without a pre-release suffix, `0.8.0` included).

**Rule.** Regulation (EU) 2024/2847 (CRA) asks a manufacturer of a product with digital elements to declare how long it gets security updates, to keep an SBOM, to handle vulnerabilities and to ship fixes without delay and free of charge. Each repo:

- **Support period:** the `SECURITY.md` **Supported versions** table gives an end date (`YYYY-MM-DD`) for every supported release line. The maintainer sets it when the line ships, following Art. 13(8) (at least five years, unless the product is expected to be in use for less, with the reason written next to the date), and never shortens it.
- **Security updates:** a `SECURITY.md` section with that name says that fixes ship as separate security releases (a patch on every supported line, never bundled with features), free of charge, announced in a GitHub security advisory with a CVE ID (F41) and a `Security` CHANGELOG entry, and how operators are told (repository watch on releases and advisories, Dependabot alerts for Composer and npm).
- **SBOM:** every release attaches a CycloneDX inventory with provenance (F33, F36).
- **Vulnerability handling:** reports go through private vulnerability reporting (F19), and the security-release procedure (F41) runs from triage to the published advisory. An actively exploited vulnerability or a severe incident is reported as Art. 14 requires (an early warning within 24 hours), an obligation that applies from 2026-09-11; the incident runbook (F30) names who does it.

**Why.** The CRA applies in general from 2027-12-11 (Art. 71); the reporting obligations of Art. 14 from 2026-09-11, and the rules on conformity assessment bodies (Chapter IV) from 2026-06-11. It covers products with digital elements placed on the EU market from then on, whatever their version number: the "first stable release" gate is the fleet's own deadline for having the policy written, not the legal trigger. On 2026-11-29 every `SECURITY.md` listed supported versions without an end date, app-ui and externa-core attached no SBOM, and no page said how fixes reach operators.

**Checked by.** F38, once the CHANGELOG has a stable release: every row of the **Supported versions** table whose second column starts with "Yes" has a valid calendar date (`YYYY-MM-DD`), and `SECURITY.md` has a **Security updates** section. F36 checks the SBOM caller; F19 and F41 the reporting and the CVE.

**Exceptions.** Whether a repo is a product made available in a commercial activity, free and open-source software looked after by an open-source steward (Art. 24, lighter duties), or a component of the products is the maintainer's legal decision, recorded in the repo's `GOVERNANCE.md` (F43). Every repo follows the rule either way, so the products can rely on their components.

## F40 AI Act transparency and accessibility statements

_Required before the first stable release_ (the fleet's definition: the first CHANGELOG version without a pre-release suffix, `0.8.0` included).

**Rule.** Every product publishes two statements from `standards/templates/`, linked from its README and its UI's help or footer:

- `docs/accessibility-statement.md` (`accessibility-statement.md`): the European Accessibility Act (Directive (EU) 2019/882) applies to the categories of products and consumer services its Art. 2 lists (an operator decides whether their use of the product is one). [EN 301 549](https://www.etsi.org/standards/get-standards?search=EN+301+549) V3.2.1 is the version harmonised under the Web Accessibility Directive, and its web clauses (chapter 9) are WCAG 2.1 AA; the Commission expects the updated V4.1.1 to cover the EAA once it is cited in the Official Journal. Which version a statement cites, and whether the Act applies, is a legal review question. WCAG 2.2 AA is the fleet's design target (the UI rules); the automated checks find regressions but cannot establish conformance on their own, so the statement reports what was tested and how. Sections **Conformance status**, **Known limitations** (each with its issue), **How it was tested** (the `ui-quality` axe and contrast checks, browser tests in light and dark, the manual review) and **Feedback** (how to report a barrier and the response time). Reviewed at every minor release.
- `docs/ai-transparency.md` (`ai-transparency.md`), when the product has AI features (`app/Ai/`, or a Composer requirement on `laravel/ai`, `prism-php/prism` or an `openai-php/*` client): the EU AI Act (Regulation (EU) 2024/1689) Art. 50 transparency obligations. Art. 50(1) and (2) bind the **provider** of the AI system: design it so people know they are interacting with AI, and mark synthetic output in a machine-readable, detectable way where that paragraph applies. Art. 50(3) and (4) bind the **deployer** (the operator) for emotion recognition, biometric categorisation, deep fakes and published text. Who is the provider of a qiick AI feature (the maintainer, the model vendor, the operator who configures it) is the maintainer's legal decision, recorded on the page. Sections **AI features** (each feature, what it does, the risk category the maintainer assessed), **Providers and data** (the model provider the operator configures, what is sent, cross-reference to the privacy page), **How users are told** (the `ai` token set and AI registry components label AI output in the UI, and how machine-readable marking is done or why it does not apply; a visual style alone does not meet Art. 50(2)) and **Operator duties** (the deployer duties of Art. 50(3) and (4) that may apply, and when human review is required).

**Why.** On 2026-11-29 no product had either statement. The EAA applies to services provided to consumers from 2025-06-28, and the AI Act's Art. 50 transparency obligations from 2026-08-02. The UI rules set WCAG 2.2 AA as the design target and check regressions automatically, and they label AI output with the `ai` tokens; neither is a conformance claim. The statements are what an operator shows a user, a customer or a market surveillance authority, with what was tested and what is known to fall short, and the operator cannot write them without the product's own account.

**Checked by.** F40 (_app_), once the CHANGELOG has a stable release: `docs/accessibility-statement.md` with its four sections, and with AI features `docs/ai-transparency.md` with its four sections.

**Exceptions.** A product without a UI writes **Conformance status** as "no user interface" and keeps the page, so the operator has the answer in writing.

## F41 CVE for every security advisory

**Rule.** Every fix of a vulnerability follows this procedure, the qiick reading of ISO/IEC 29147 (disclosure) and ISO/IEC 30111 (handling):

1. **Acknowledge** the private report within 72 hours (F19) and agree a disclosure date with the reporter.
2. **Draft the advisory** on the repo's Security tab from the report: affected and patched versions, severity (CVSS 4.0), the CWE, credit to the reporter.
3. **Request a CVE** on the draft advisory (**Request CVE**): GitHub is a CVE Numbering Authority for public repositories. The [CNA counting rules](https://www.cve.org/ResourcesSupport/AllResources/CNARules/) decide how many IDs: one per independently fixable vulnerability, so a flaw in a shared package that several products inherit gets one CVE, listed as affecting each product in the advisory (GitHub supports several affected packages and an existing CVE ID). Coordinate with the CNA that owns an affected upstream component, and use another CNA (MITRE as CNA of last resort) for a private repository, where GitHub cannot assign one. The advisory is not published until the ID is assigned.
4. **Fix in the advisory's temporary private fork**, with a test that fails without the fix, then merge and release a patch on every supported line (F38) with a `Security` CHANGELOG entry naming the CVE.
5. **Publish the advisory** with the release, so the CVE, the GitHub Advisory Database and Dependabot alerts reach every operator; tell the reporter.
6. **Write down** the timeline (report, acknowledgement, fix, release, publication) in the advisory's description, and a severe or actively exploited issue in the incident log (F30).

`SECURITY.md` says that every published advisory carries a CVE ID.

**Why.** On 2026-11-29 the fleet had 11 advisories, all in externa-core, and none of the 6 published ones had a CVE ID. Without one, scanners that read the CVE list (Composer audit sources, distribution trackers, the operator's own tooling) never hear of the fix, and the CRA (F38) expects disclosed vulnerabilities to be identifiable.

**Checked by.** F41 in the conventions check: `SECURITY.md` mentions the CVE. `scripts/check-repo-settings.mjs` in app-ui: every published advisory of the repo has a `cve_id`, and an advisory list it cannot read is reported as such, never as empty. Advisories published before 2026-11-29 without one (six in externa-core) are remediated by requesting the ID on each, tracked in that repo's adoption issue; GitHub accepts CVE requests on published advisories.

**Exceptions.** An advisory for a vulnerability that never reached a release (found and fixed between two releases) needs no advisory and no CVE; the CHANGELOG `Security` entry is enough.

## F42 OWASP API Security Top 10 and CWE Top 25 traceability

**Rule.** Every product keeps `docs/security-traceability.md` (from `standards/templates/security-traceability.md`) with two tables: one row per [OWASP API Security Top 10 2023](https://owasp.org/API-Security/editions/2023/en/0x11-t10/) risk (`API1:2023` … `API10:2023`) and one row per weakness of the [2025 CWE Top 25](https://cwe.mitre.org/top25/archive/2025/2025_cwe_top25.html). Each row has a **Status** (**Covered**, **Partial**, **Not applicable**, **Gap**), the **Evidence** (the test, conformance check, ASVS row (F34) or package control that proves it, or why it does not apply) and, for a Gap, the issue (a safe public issue, or the private advisory when the gap itself is sensitive, F19). The page maps; the ASVS register stays the full checklist. A CodeQL alert closed as a false positive or accepted risk names its CWE and the row it belongs to.

**Why.** On 2026-11-29 no product mapped either list, although CodeQL already reports CWE IDs in 11 repos and excubia-app had an ASVS assessment. The two lists are what customers' security questionnaires and API reviews ask about first; one page per product answers them from evidence instead of from memory, and makes a broken object-level authorization (API1, CWE-639) a tracked gap rather than a surprise.

**Checked by.** F42 (_app_): `docs/security-traceability.md` lists every API and CWE ID of the template exactly once (GitHub Markdown tables, outer pipes optional, `\|` inside a cell), with a supported status and non-empty evidence, and in every Gap row a public issue or, for a gap that would tell an attacker where to look, a private advisory reference (`GHSA-…` or "private advisory"), as F19 requires.

**Exceptions.** Memory-safety weaknesses (CWE-787, CWE-125, CWE-416, CWE-120, CWE-121, CWE-122, CWE-476) are **Not applicable** for PHP and TypeScript code with that reason; the row stays.

## F47 Third-party browser origins

**Rule.** Serve fonts, scripts, stylesheets and other browser resources from the product's own deployment. Use relative URLs for same-origin assets, bundle fonts and dependencies, and use the deployment's own Reverb host. Developer-only Vite and operator-configured first-party storage and Reverb endpoints are part of that deployment. Third-party resources, including CDNs, tracking, avatars, map tiles and frames, require a reason in the product-owned `standards/third-party-origins.json`. Review destinations that are assembled at runtime, including redirects and optional integrations, when reviewing the feature that loads them.

Commit an empty allowlist as `{ "origins": {} }`. Use canonical origins as keys (scheme, host and optional non-default port), without a path or trailing slash. Wildcards are forbidden. A Leaflet tile URL may use `{s}.` as the first hostname label in the key when the provider uses a subdomain template. The template entry covers that literal template only. Protocol-relative URLs and CSP host sources without a scheme require entries for both HTTP and HTTPS. Prefer absolute HTTPS URLs for third-party resources.

```json
{
    "origins": {
        "https://{s}.tile.openstreetmap.org": "The collection coordinate picker loads these basemap tiles."
    }
}
```

Signaculum also records an `oidcFrontchannelLogout` reason next to `origins`. Each signed-in relying party supplies a registered `frontchannel_logout_uri`. The logout page loads that URI in a hidden iframe, and that response's `frame-src` includes the applicable client origins and `'self'`. The entry documents this one runtime load path. [OpenID Connect Front-Channel Logout 1.0](https://openid.net/specs/openid-connect-frontchannel-1_0.html#OPLogout).

**Checked by.** Standards drift checks every `"app": true` repository, even before it adopts the wider `conventions` checks. It scans literal destinations at browser load sites in Blade, CSS, JS and TS/TSX, and explicit external hosts in CSP configuration and middleware. Navigation links, CSP keywords and schemes without a host do not name a browser load destination. Deployment-specific CSP and URLs still need review because the static check only sees committed source and built assets.

After `npm run build`, run `node scripts/check-browser-origins.mjs --require-build` from the product root to check the client assets in `public/build`. The standards sync installs this command and the reusable `php-quality.yml` runs it after building. Products with their own build job run the same command after that job's build step. Add the product allowlist before updating its standards pin.
