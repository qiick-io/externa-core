# 0028 Fleet Conventions

## Status
Accepted

## Context
The 2026-11-24 analysis of the seven qiick packages kept finding the same problem: two or three repos solving one thing in two or three ways. Config defaults existed only in http-basics, event names had three styles, retention was scheduled by the package, by a README line or not at all, rate-limit errors had three codes, and repository settings differed in almost every repo. Each difference costs a product that adopts two packages, a reviewer, and every agent that has to guess which form is right.

## Decision
- **The qiick fleet adopts one convention per topic, 18 in all (F1–F18), to stop discrepancies and needless customisation between projects.** An exception is allowed only when written down with its reason. An unwritten difference is a defect.
- The text lives in the standards pack of `qiick-io/app-ui` (`standards/rules/conventions.md`, `standards/rules/repository.md`), synced into every repo, with automated checks wherever a machine can check. A check runs only in a repo that declares it has adopted the conventions (`"conventions": {}` in `qiick-standards.json`).
- Each rule has a short text, the reason (the problem it prevents, with what happened), how it is checked (static check, conformance test or checklist), and the exceptions it allows.

## The 18 Conventions (Summary)
| Id | Convention | Form Chosen |
|----|------------|-------------|
| F1 | Published config with nested defaults always present; invalid value fails at boot | http-basics' `PackageConfig` + api-keys' boot validation |
| F2 | `<package>:check` in every package, for the deploy | `api-keys:check` |
| F3 | A feature off in config has no effect: no route, listener, binding, schedule or migration | Prompted by `mcp-oauth.cimd.enabled` |
| F4 | No static state; per-request data in `scoped` bindings | laravel-access's scoped resolver |
| F5 | Event classes end with `Event`, in the past tense | Most widespread form across packages |
| F6 | Commands `<package>:<verb>`; `--dry-run` on everything that deletes | Backend rule for apps (`<app>:`) |
| F7 | Environment variables carry the package prefix | Already followed by every package |
| F8 | Standard columns: `public_id` UUID, `metadata` JSON, `schema_version`, UTC timestamps, `timestamp`/`dateTime`, `organisation_id` lowercase UUID, index names ≤63 chars, binary collation for case-sensitive IDs | Index names: Laravel-generated, limited to 63 chars |
| F9 | Retention: a prune command, chunked, `--dry-run`, scheduled at least daily `onOneServer()` by the package itself | laravel-audit schedules its own purge |
| F10 | Structured logs with same keys (`request_id`, `organisation_id`, `public_id`), never personal data or secrets | Request id 128 vs 64 chars resolved |
| F11 | One error shape (`message`, `error`, optional `errors`), fleet error-code registry in app-ui | 0014 Core Hardening (`error`, never `code`); duplicates registered with `replacedBy` |
| F12 | Same files in every package: `docs/public-api.md`, deprecation policy, `docs/security-checklist.md`, `docs/decisions/YYYY-MM-DD-*.md`, `UPGRADING.md`, CHANGELOG compare links, `docs/dependencies.md` | http-basics and api-keys files |
| F13 | Release order: a package ships after packages it depends on. `1.x` never depends on `0.x`, stable never on pre-release | Outbound → oidc → mcp-oauth order |
| F14 | Test fakes for products in the package's `Testing` namespace | Already what every package with contracts does |
| F15 | Same repository settings everywhere: default branch `develop`; `develop` and `main` protected same way; admins included; squash with PR title; merge commits on `main`; no rebase; actions/workflows pinned by SHA | 0010 Merge Autonomy and Branch Protection |
| F16 | Same labels (`priority:P0`–`P3`, `security`, `schema`, …) and linked GitHub project in every repo | Label set already common to most repos |
| F17 | Agent rules in every `AGENTS.md`: CI watchers ≤3 min, no `pkill`, read `.env` before `migrate`, only own worktree DB, `gh` only as maintainer, no `Co-authored-by` trailers | 0017 Local Environments; signaculum-core#176 |
| F18 | Products share one structure: beta checklist, settings by repo type, package adoption table, installer, `.env` and local-DB rules | signaculum-core's checklist made generic |

## Known Exceptions
Allowed by the standard itself (F3, F4, F6, F7, F8, F9, F10, F11, F13, F15). Temporary exceptions to be removed before each repo's 1.0 (F5, F8, F11, F13).

## Alignment
Repos breaking each convention listed in app-ui#229 and #230. Each repo fixes its items or writes a divergence in its own PR, then adds `"conventions": {}` to `qiick-standards.json`.

## Links
- Refines: Standards Register
- Follows: 0014 Core Hardening
- Follows: 0015 Fleet Contracts
- Related: 0029 Fleet Erasure and CIMD
- Related: 0010 Merge Autonomy and Branch Protection
- Related: GitHub Repo Settings
- Part of: Knowledge Base