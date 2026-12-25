# Security

Externa is a self-hosted CMS. **Operators own transport encryption, disk encryption, backups, and network exposure.** The application provides RBAC, secret redaction in audit trails, hashed credentials, and optional MFA — not end-to-end encryption of chat or activity payloads.

Longer docs: [Threat model & hosting](https://docs.qiick.io/externa/threat-model) · [Pre-release security checklist](https://docs.qiick.io/externa/security-checklist) · [Deployment](https://docs.qiick.io/externa/deployment) · [Dependency audits (CI)](https://docs.qiick.io/externa/contributing#dependency-audits-ci).

## Dependency audits

Results live in **GitHub Actions → workflow `audit`** (jobs `composer-audit` and `npm-audit`). The workflow runs on:

- every push and pull request targeting `develop` / `main` / `master`
- a weekly schedule (Monday 06:00 UTC)
- manual `workflow_dispatch`

Policy (#32): fail on **high+** for Composer (`composer audit --locked`, low/medium ignored) and for **production** npm deps (`npm audit --omit=dev --audit-level=high`). Failures are **blocking**. Do not use `npm audit fix --force` in CI. Triage: upgrade first; open a separate issue for real advisories; justified ignores need a PR note and follow-up.

## Code scanning & secrets (maintainers)

- **CodeQL** — `.github/workflows/codeql.yml` runs on PRs, `develop`/`main`, and weekly (**JavaScript/TypeScript**). PHP not in the current Actions language pack yet — re-enable when GitHub ships it. Review alerts under **Security → Code scanning**; fix or dismiss with reason.
- **Secret scanning** and **push protection** — enabled on `qiick-io/externa-core`. Org owners: **Settings → Code security** (repo or org defaults). If a push is blocked, rotate the secret and scrub history if needed.

Reporting app vulnerabilities is below; dependency audits are separate (#32).

## Supported versions

| Version | Security fixes | Supported until |
| --- | --- | --- |
| `1.x`, latest minor (`1.5.x` today) | Yes, as a patch release of that minor. | 6 months after the next major version ships |
| `1.x`, older minors | No. Upgrade to the latest `1.x` minor (`php artisan externa:upgrade`). | Ended when the next minor ships |

One major line supports several Laravel versions for as long as that is easy. Externa 1.x runs on Laravel 13 today, and Laravel 14 is added in a minor release when it ships. When keeping the oldest Laravel version becomes a burden, a new major version requires a newer one. There are never two full lines.

The current major version gets every fix. When the next one ships, the previous major version gets security fixes only, for 6 months and never past the end of [security support](https://laravel.com/docs/releases#support-policy) of the newest Laravel version it supports. The table then gives that end as a calendar date, which is never moved to an earlier day.

## Reporting a vulnerability

Please **do not** open a public GitHub issue for security bugs.

1. Use GitHub's private vulnerability reporting: **Report a vulnerability** on the [Security tab](https://github.com/qiick-io/externa-core/security) of `qiick-io/externa-core`.
2. Include: Externa version (`composer.json`), deploy shape (SQLite/Postgres, reverse proxy), steps to reproduce, and impact.

We aim to acknowledge reports within **72 hours**. Fixes ship as a patch release of the latest minor, announced with a GitHub security advisory and on the [Qiick blog](https://qiick.io/en/blog/tag/security). Please keep the report private until the advisory is published.

## Security updates

A security fix ships free of charge as a separate release: a patch of the latest minor, without new features, with a `Security` entry in the [changelog](CHANGELOG.md). A previous major version that is still supported gets the same fix as a patch. Each fix is published in a GitHub security advisory with a CVE ID, requested before the advisory is published, and announced on the [Qiick blog](https://qiick.io/en/blog/tag/security). To hear of a fix on the day it ships, watch the releases and security advisories of this repository.

## Threat model (summary)

| In scope (app) | Out of scope (operator / platform) |
| --- | --- |
| Authn (password hash, optional TOTP / passkeys) | TLS termination / certificates |
| Authz (Spatie roles, collection/file ACL) | Database volume & backup encryption |
| Activity log access (`can-show-activity-logs`) | Host OS hardening, firewall, SSH |
| Not writing passwords / 2FA secrets / API key material into activity diffs | Protecting `APP_KEY` and `.env` on disk |
| Wysiwyg HTML sanitization, File Manager extension denylist + plain-text strip, permission middleware on admin/API | Physical access to the server |

**Assumption:** anyone with DB access **or** `APP_KEY` + app code can read application data, including chat bodies and activity properties. Laravel `encrypted` casts use `APP_KEY` on the server — that is **not** end-to-end encryption.

**Files pool:** uploads/renames reject a denylist of dangerous extensions (`ForbiddenUploadExtensionService`); name/metadata/tags are `strip_tags`’d (`PlainTextSanitizerService`). Team chat attachments remain any-type until **Save to Files**. Details: [File manager — Upload security](https://docs.qiick.io/externa/file-manager).

## Data handling defaults

| Data | Default |
| --- | --- |
| User passwords | Hashed (`password` cast); excluded from activity attribute logs |
| 2FA secrets / recovery codes | Hidden; excluded from activity logs |
| API keys | Stored as hash; `key_hash` excluded from activity logs |
| Sync bearer tokens | Laravel `encrypted` cast (server-side) |
| Chat message bodies | Plaintext in `chat_messages` (needed for search, hub, admin) |
| Activity log | Plaintext properties; chat entries store a short `body_preview` (≤120 chars), not full ciphertext |
| Activity retention | `config/activitylog.php` → `clean_after_days` (default **365**), cleaned by scheduler |

## Deploy checklist (host)

Use this when shipping a production instance. App-level gates: [Security checklist](https://docs.qiick.io/externa/security-checklist).

- [ ] AI tool AuthZ / prompt-injection regression: `php artisan test --compact tests/Feature/Ai/Security` (threat map in [`tests/Feature/Ai/Security/README.md`](tests/Feature/Ai/Security/README.md), #204)
- [ ] `APP_ENV=production`, `APP_DEBUG=false`, unique `APP_KEY` (never reuse across envs)
- [ ] **HTTPS** for the public origin (`APP_URL`); required for passkeys / secure cookies
- [ ] Strong `INITIAL_SUPER_ADMIN_*` before first seed; rotate after bootstrap if needed
- [ ] Production DB (Postgres/MySQL preferred); enable **storage/volume encryption** and encrypted backups
- [ ] Restrict who can open `/activity-logs` (permission `can-show-activity-logs`)
- [ ] Keep `.env` and backups off world-readable paths; limit shell access to operators
- [ ] Queue + scheduler running (`activitylog:clean`, file/AI jobs) — see [Operations](https://docs.qiick.io/externa/operations)
- [ ] Review Public API CORS / API keys / IP allowlists — [Public CMS API](https://docs.qiick.io/externa/public-cms-api) / [Deployment](https://docs.qiick.io/externa/deployment)
- [ ] Optional: require MFA project-wide (`two_factor_required`) — [Passkeys](https://docs.qiick.io/externa/passkeys)
- [ ] Disable remote MCP OAuth in Settings → Integrations when the instance only uses API keys. Use `AI_MCP_WRITE_ENABLED=false` for read-only access. MCP credentials require an active owner and the appropriate tool scopes.

## MCP server (optional, #121)

Streamable HTTP endpoint `/mcp` (`laravel/mcp` **1.x**, protocol **`2026-07-28`** only). Disabled by default.

| Client | Expected outcome with laravel/mcp 1.x |
| --- | --- |
| MCP Inspector | Works with protocol `2026-07-28` + Bearer API key |
| Cursor (`.cursor/mcp.json` remote HTTP) | Works when the client speaks `2026-07-28` |
| Claude Desktop / Claude.ai connector | Requires client support for `2026-07-28` (`server/discover`); legacy `initialize` → `-32601` |
| ChatGPT connector | Same protocol constraint; verify against current OpenAI MCP developer mode |

Auth MVP: owned API key + `mcp:read` / `mcp:write`. **OAuth / Passport** is not wired yet (no `laravel/passport` in this app). Prefer read-only keys in production.

## What we do not provide by default

- Column-level encryption of chat bodies or activity JSON
- Client-side E2EE for DMs / item chat
- Guarantees against a compromised application server
