# 0008 Dependabot Alerts Only

## Status
Accepted

## Context
externa-core #344 (2026-10-31) added a `.github/dependabot.yml` on `develop`. Dependabot reads its config from the default branch, so nothing happened until the v1.4.0 release merged it into `main` on 2026-11-10. Dependabot then opened 28 PRs at once in externa-core (majors included: Inertia 3, TypeScript 7, react-i18next 18, spatie/laravel-permission 8), and 51 across repos that had the file.

## Decision
- Dependabot never opens PRs automatically, in any repo. No `.github/dependabot.yml` (version updates), and "Dependabot security updates" stays off.
- Dependabot **alerts** stay on: they notify, they open nothing.
- Dependencies are updated by hand in each minor release, one PR per major bump, and a dependency the issue does not name still needs Luca's OK.

## Alternatives Considered
- Automated Dependabot PRs: rejected as bot PRs piled up faster than they could be reviewed, and major bumps need planning inside a release

## Consequences
- 51 open Dependabot PRs were closed and branches deleted
- Config removed in all 9 repos that had it
- Manual dependency updates per minor release with Luca's approval for unnamed dependencies

## Links
- Applies to: GitHub Repo Settings
- Related: Release Process