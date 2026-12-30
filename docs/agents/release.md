> **Managed file.** Generated from qiick-io/app-ui standards. Do not edit in product repos; change `standards/` in app-ui and run the sync from your pinned app-ui ref.

# Releases: never without the maintainer

`develop` is the integration branch. `main` holds releases only.

Agents may, when asked for a release:

- open a `develop` → `main` release pull request with a full body (changelog, included PRs), then **stop**.

The maintainer handles every merge.

Agents must not, unless the maintainer explicitly says so in this conversation:

- bump versions, create tags (`vX.Y.Z` or any other), run `gh release create` or publish a GitHub Release;
- push to `main` / `master` / `release/*`;
- publish packages (Packagist, npm) or images (Docker Hub, GHCR);
- change repository visibility.

How a release goes, for reference: release PR → the maintainer merges it with a **merge commit** (never squash: `main` must stay an ancestor of `develop`) → the maintainer signs the tag `vX.Y.Z` on the merge commit on their own machine (`git tag -s`) and pushes it, and `signed-tag / verified` confirms GitHub shows it Verified (F23) → GitHub Release titled exactly with the tag, listing the included PRs → `main` is merged back into `develop` through a pull request, also with a merge commit.

## Lifecycle (what the release PR prepares)

- **Versions:** Semantic Versioning. Pre-releases are `vX.Y.Z-beta.N`, then `vX.Y.Z-rc.N`, then `vX.Y.Z`; Composer packages declare them with `@beta` / `@RC` stability. Before `1.0.0` a minor may break; the notes say so.
- **`CHANGELOG.md`:** [Keep a Changelog](https://keepachangelog.com/en/1.1.0/): PRs never add entries to it; each one adds a [fragment](#changelog-fragments). The release PR runs `node scripts/changelog.mjs X.Y.Z` (`--dry-run` prints the result), which moves the fragments and whatever still stands under `[Unreleased]` to `[X.Y.Z] - YYYY-MM-DD`, adds the compare link and deletes the fragments. Read the new section as a whole before you open the PR: it needs an **Upgrade notes** subsection (commands to run, config or env changes, breaking changes, data migrations that take long).
- **Erasure gate for 1.0:** a package (`"package": true`) releases `1.0.0` only with `"erasure"` set in `qiick-standards.json`: `true` with a green `tests/Erasure` suite, or `false` with an `"erasureExemptReason"` when it holds no personal data. The standards check fails the release PR otherwise ([erasure](https://github.com/qiick-io/app-ui/blob/develop/standards/rules/erasure.md)).
- **Versions in files:** `composer.json` / `package.json` `version`, the app's version constant or config, and the docs site version, bumped in the release PR only.
- **Required checks** on `develop` and `main` (the maintainer sets them; agents ask, and never change them): the repo's own test, lint and type jobs, `pr-title / commitlint`, `app-ui-drift / standards`, `php-quality / php-quality` in PHP repos, and in apps `app-ui-drift / drift`, `ui-quality / ui-quality`, `migrations-frozen / migrations-frozen`, `distribution-smoke / smoke`. Both branches require the same list, with "require branches to be up to date" on. A reusable check is named `<caller job id> / <job>`, so call the shared workflows with exactly these job ids.

## Changelog fragments

**Rule.** A PR with a change worth telling users or maintainers adds one file, `changelog.d/<pr-or-branch-slug>.md`: a section heading (`### Added`, `### Changed`, `### Deprecated`, `### Removed`, `### Fixed`, `### Security` or `### Upgrade notes`) and its entries, written as they should read in `CHANGELOG.md`. It never adds entries to `CHANGELOG.md`. Other changes need no fragment. The synced `changelog.d/README.md` has an example.

**After the release PR.** A change that joins a version already folded but not yet tagged goes straight into that version's section. So does a correction to a released version.

**Packages** add `/changelog.d export-ignore` to `.gitattributes`.

**Checked by.** On every PR, `app-ui-drift / standards` runs `node scripts/changelog.mjs --check`: it fails on a fragment with a wrong name, an unknown section or no entry, and on a PR that adds more lines under `[Unreleased]` than it removes, so correcting an existing entry passes. It does not ask for a missing fragment: that is for the reviewer.

**Why.** Every PR added its entry to the same lines of `CHANGELOG.md`, so each merge put the other open PRs in conflict. `merge=union` does not help, because GitHub ignores it.

## Required checks per repo

The exact names each repo requires on `develop` and on `main` (identical lists). When a repo adds or renames a job, the same PR says which name the maintainer must add or replace; a required check that no workflow reports any more blocks every PR.

| Repo         | Own jobs                                                                                                                         | Shared (app-ui reusable workflows)                                                                                                                                                                         |
| ------------ | -------------------------------------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| externa-core | `quality`, `ci (8.4)`, `ci (8.5)`, `ci-mysql`, `ci-mariadb`, `ci-pgsql`, `browser`, `composer-audit`, `npm-audit`                | `pr-title / commitlint`, `app-ui-drift / standards`, `app-ui-drift / drift`, `php-quality / php-quality`, `ui-quality / ui-quality`, `migrations-frozen / migrations-frozen`, `distribution-smoke / smoke` |
| excubia-app  | `PHP 8.4`, `PHP 8.5`, `MySQL`, `PostgreSQL`, `Accessibility`, `Install and upgrade`, `Docker image`, `Core contract (^1.0@beta)` | `pr-title / commitlint`, `app-ui-drift / standards`, `app-ui-drift / drift`, `php-quality / php-quality`, `ui-quality / ui-quality`, `migrations-frozen / migrations-frozen`                               |
| excubia-core | `PHP 8.4 lowest`, `PHP 8.4 stable`, `PHP 8.5 lowest`, `PHP 8.5 stable`                                                           | `pr-title / commitlint`, `app-ui-drift / standards`, `php-quality / php-quality`                                                                                                                           |
| app-ui       | `lint`, `types`, `build`, `scripts`, `pr-title` (this repo checks PR titles with its own job)                                    | none                                                                                                                                                                                                       |

`php-quality / php-quality` becomes required once the repo calls `php-quality.yml` and its first run is green; until then its own PHPStan step stays required through the jobs above.
