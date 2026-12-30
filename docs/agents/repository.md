> **Managed file.** Generated from qiick-io/app-ui standards. Do not edit in product repos; change `standards/` in app-ui and run the sync from your pinned app-ui ref.

# Repository settings and agent rules

Every qiick repo is configured the same way, so a check name, a label or a merge button means the same thing everywhere (fleet conventions F15–F17, decision of 2026-11-24), and presents itself the same way to contributors and auditors (F43–F46, decisions of 2026-11-29).

- **F15 Settings:** default branch `develop`; `develop` and `main` protected the same way (pull request, required checks with the same names on both, "up to date" on, admins included, no force push or deletion); squash merge with the PR title as the commit, merge commits for `main`, no rebase merge; head branches deleted after merge; every action and reusable workflow pinned by full commit SHA with the version in a comment.
- **F16 Labels and project:** the fleet label set (`priority:P0`–`priority:P3`, `security`, `schema`, `documentation`, `bug`, `enhancement`, …) exists in every repo, and every repo is linked to its GitHub project.
- **F17 Agents** working in a repo:
    - watch CI at most once every 3 minutes, never in a tight loop;
    - never `pkill` / `killall`: stop only processes you started, by PID;
    - read the `.env` in use before every `migrate` (which connection, which database), and only ever migrate the database of your own worktree;
    - run `gh` as the maintainer's account (`gh auth status` shows it active) and never as a second account logged in on the machine;
    - no `Co-authored-by` or other attribution trailers (see the git rules).
- **F43 Governance and OpenSSF Best Practices:** every public repo has `GOVERNANCE.md`, `CODE_OF_CONDUCT.md` (Contributor Covenant 2.1) and `CONTRIBUTING.md` from `standards/templates/`, and holds the [OpenSSF Best Practices](https://www.bestpractices.dev) **passing** badge in its README (silver is the next goal); the badge level is checked in review.
- **F44 REUSE / SPDX licensing:** every repo has a `REUSE.toml` that gives every file a copyright and an SPDX licence (a file's own header wins), annotates every copied upstream file with its own licence, keeps its licence texts in `LICENSES/`, and passes `reuse lint` in CI through the reusable `reuse.yml`.
- **F45 Reviews and docs:** review comments follow [Conventional Comments](https://conventionalcomments.org) (`praise:`, `nitpick:`, `suggestion:`, `issue:`, `todo:`, `question:`, `thought:`, `chore:`, `note:`, with `(blocking)` or `(non-blocking)`); the `docs/` index (`docs/README.md`) is organised by [Diátaxis](https://diataxis.fr) into **Tutorials**, **How-to guides**, **Reference** and **Explanation**; the `security` commit type is accepted by `pr-title / commitlint`; README and install docs keep only versions that carry meaning (see below).

- **F46 Periodic cross-review:** every qiick repo gets a read-only review on a daily rotation by the Reviewer bot, run by two different model families, covering code quality, naming, comments, the app-ui standards and security smells; findings go to the coordinator, who opens the issues. The security packages also get a weekly review by a frontier model.

`scripts/check-repo-settings.mjs` in app-ui checks F15 and F16 through `gh api`; F15's action pins are also checked in the repo itself by the conventions check, and F43–F45 by the conventions check where they are files.

## F15 Repository settings

**Rule.**

| Setting                                   | Value                                                                                                                                                                                                                                                         |
| ----------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Default branch                            | `develop`                                                                                                                                                                                                                                                     |
| Merge methods                             | squash on (commit title: the PR title, message: the PR body), merge commit on (release PRs into `main` and the merge back), rebase off                                                                                                                        |
| After merge                               | delete the head branch                                                                                                                                                                                                                                        |
| Branch protection on `develop` and `main` | pull request required (0 approvals), required status checks with **the same list on both**, "require branches to be up to date" on, admins included (`enforce_admins`), force push and deletion off                                                           |
| Rulesets                                  | `main: merge commits only`, `release tags: created by admins only`, `release tags: immutable`                                                                                                                                                                 |
| Actions                                   | every `uses:` pinned by a 40-character commit SHA with the version in a comment (`uses: actions/checkout@<sha> # v4.2.2`), the org's own reusable workflows too; "require actions to be pinned to a full-length commit SHA" on once the repo's workflows pass |
| Required check names                      | the shared workflows are called with the job ids the release rules list (`pr-title`, `app-ui-drift`, `php-quality`, …), so a check is named the same in every repo                                                                                            |

**Why.** On 2026-11-24 (`check-repo-settings.mjs` over the 19 public repos) the settings differed almost everywhere: 8 repos defaulted to `main` (app-ui, externa-core, excubia-core, the starters); 10 did not require `develop` to be up to date and 9 exempted admins on `develop`; 8 required different checks on `develop` and `main` (every package requires none on `main`); laravel-audit's `main` was unprotected; rebase merge was on in 11 repos; laravel-oidc's drift check reports as `standards / standards`, not `app-ui-drift / standards`; and three repos still called workflows by tag (instituta-core, externa-core, laravel-api-keys). A squash commit takes the PR title only when the setting says so; with the default it takes a single commit's message, which commitlint never checked. A tag can be moved; a SHA cannot.

**Checked by.** `node scripts/check-repo-settings.mjs [<repo> …]` (all non-archived public repos of `qiick-io` when no repo is named) reads the settings, protections and rulesets through `gh api` and lists every difference from `standards/repo-settings.json`. The action pins are also F15 of the conventions check, on the repo's own workflows. Changing a setting is the maintainer's: an agent runs the script and reports.

**Exceptions.** A private repo cannot be protected on the free plan (decision 2026-11-10): the rules apply by convention, and the script reports protection as unavailable, not as a violation. A repo's own extra required checks are its own; only the list being identical on both branches is required.

## F16 Labels and project

**Rule.** Every repo has the labels in `standards/repo-settings.json` (`labels`), with the same names, colours and descriptions; a repo may add its own (`area:*`, `effort:*`). Every issue gets a priority label when it is triaged. Every repo is linked to one GitHub project of the `qiick-io` organisation (one per product or package), where its issues and PRs are added on creation (the git rules).

**Why.** Priorities were `priority:P1`–`P2` in some repos and `P0`–`P3` in others, `schema` existed in three repos and `security` was missing in twelve, so a fleet-wide query for open P0 or security issues missed repos. Twelve repos (app-ui, excubia-app, the starters and five packages) had no project linked, although the packages have an organisation project each.

**Checked by.** `scripts/check-repo-settings.mjs` (missing labels, and `--fix-labels` creates or updates them; projects through the GraphQL API).

**Exceptions.** None.

## F17 Agent rules

**Rule.** The list in the core above, for every agent and contributor, in every repo.

**Why.**

- Every session on the machine shares one GitHub API rate limit (5,000 requests an hour for the account); a watcher polling every few seconds spends it for all of them, and a check that takes ten minutes needs a few polls, not hundreds.
- Several agents work on the same machine at once: `pkill php` or `pkill node` stops every other session's server, queue worker and test run too.
- signaculum-core#176: a test rewrote the shared `.env`, so later commands of other worktrees ran against the wrong database; and on 2026-11-09 the disk filled up with about 150 worktrees and copied databases. Reading the `.env` before `migrate` and touching only your own worktree's database prevents both.
- More than one GitHub account can be logged in on the maintainer's machine; a PR or comment from the wrong one is attributed to someone else and may lack access.

**Checked by.** The sync writes these rules into every repo's agent files; the drift check fails when the block differs. Nothing checks behaviour, so reviewers and the coordinator do.

**Exceptions.** None.

## F43 Governance and OpenSSF Best Practices

**Rule.** Every public repo has, at its root (or in `.github/`):

- `GOVERNANCE.md` (`standards/templates/GOVERNANCE.md`): who decides (the maintainer), how a decision is made and recorded, how someone becomes a maintainer, the CRA classification and Art. 14 reporting owner (F57; support period and updates remain F38) and what happens if the maintainer is unavailable.
- `CODE_OF_CONDUCT.md`: the [Contributor Covenant 2.1](https://www.contributor-covenant.org/version/2/1/code_of_conduct/) text (`standards/templates/CODE_OF_CONDUCT.md`, CC BY 4.0), with the fleet's reporting contact.
- `CONTRIBUTING.md` (`standards/templates/CONTRIBUTING.md`): issue first, the branch and commit rules, the repo's quality gate, how to report a vulnerability (never an issue) and that contributions are licensed under the repo's licence.

The maintainer registers the repo at [bestpractices.dev](https://www.bestpractices.dev), answers the passing criteria with links to the evidence the standards already produce (F19 policy, F24 audits, F32 scanning, F36 provenance, the tests), and puts the badge in the README:

```markdown
[![OpenSSF Best Practices](https://www.bestpractices.dev/projects/<id>/badge)](https://www.bestpractices.dev/projects/<id>)
```

**Why.** On 2026-11-29 `CONTRIBUTING.md` was in 11 of 13 repos, `CODE_OF_CONDUCT.md` in 4 and `GOVERNANCE.md` in none, and no repo held the Best Practices badge (11 showed the Scorecard badge, F32, which measures settings, not practices). The badge is the self-assessment customers and package indexes recognise, and most of its passing criteria are things the fleet already does but had never written down in one place.

**Checked by.** F43 in the conventions check: the three files exist and `CODE_OF_CONDUCT.md` names Contributor Covenant version 2.1. The badge is review evidence: a link cannot tell a passing project from one in progress, so the reviewer opens the project page.

**Exceptions.** A private repository (foruli-core, the marketing sites) needs no badge and no code of conduct; it diverges F43.

## F44 REUSE / SPDX licensing

**Rule.** Every repo is [REUSE](https://reuse.software/spec-3.3/) compliant:

- `REUSE.toml` at the root (`standards/templates/REUSE.toml`) annotates every path with `SPDX-FileCopyrightText` and `SPDX-License-Identifier`. The catch-all entry uses `precedence = "closest"`, so a file's own SPDX header wins over it; every copied upstream file (shadcn, AI Elements, the Contributor Covenant) gets its own entry or keeps its upstream header, added in the PR that copies it.
- Every licence used is in `LICENSES/<SPDX id>.txt` (`reuse download --all`); the root `LICENSE` stays for GitHub and Packagist.
- CI calls the reusable `reuse.yml`, which runs `reuse lint` in the REUSE tool's image pinned by digest (`fsfe/reuse-action` builds on a mutable tag).

What `reuse lint` proves: every file has a copyright and a licence, and every licence text is present. What it cannot prove: that the licence is the right one. With the catch-all, a new file without a header is the repo's licence; a copied file that should carry another licence is caught only by review, which is why the copying PR adds its entry.

**Why.** On 2026-11-29 every repo had a `LICENSE` and none had a machine-readable statement of which files it covers. The registry and the starters copy upstream code into products under other licences; without per-path data an SBOM (F33) or a downstream audit cannot tell which licence a file carries.

**Checked by.** F44 in the conventions check: `REUSE.toml` exists and a workflow calls `reuse.yml`. `reuse lint` proves the content.

**Exceptions.** None.

## F45 Reviews and docs

**Rule.**

- **Reviews** (people and agents) label each comment with [Conventional Comments](https://conventionalcomments.org/): `label (decorations): subject`, labels `praise`, `nitpick`, `suggestion`, `issue`, `todo`, `question`, `thought`, `chore`, `note`, decorations `blocking` or `non-blocking`. An unlabelled comment is read as `issue (non-blocking)`. A request for changes has at least one `(blocking)` comment.
- **Docs** follow [Diátaxis](https://diataxis.fr/): `docs/README.md` is the index, with the four sections **Tutorials** (learning by doing), **How-to guides** (a task, for someone who knows the product), **Reference** (the facts: configuration, commands, API) and **Explanation** (why it works this way), each listing its pages (`standards/templates/docs-index.md`). A page has one kind; a page that mixes them is split when it is next changed. An empty section says "None yet".
- **Commit types:** the git rules' list, `security` included, is what `pr-title / commitlint` accepts (app-ui#312).
- **README and install versions** (decision 2026-12-23): keep only versions that carry meaning. Do not hardcode the current patch, RC or beta in README prose, a static Shields badge, or a `**Version:**` line. If a current version must appear, use a dynamic badge (`https://img.shields.io/packagist/v/<package>?include_prereleases` or `https://img.shields.io/github/v/release/<owner>/<repo>?include_prereleases`). Install commands use a major constraint, plus a stability flag while the line is a pre-release (`composer require qiick/<package>:^1.0@rc` until `1.0.0`). `SECURITY.md` supported-versions tables stay, written as lines and channels, without naming the current RC or patch. Keep compatibility floors, historical contracts (`migrations froze at 1.0.0-rc.1`) and upgrade notes for a named past release. Self-hosted apps keep the working version in `composer.json`, `package.json` when it mirrors that file, and the in-app display; the README does not copy it.

**Why.** On 2026-11-29 review comments in the fleet mixed blocking findings and asides with nothing to tell them apart, so authors either fixed every nit or missed the one that mattered; docs folders were lists of pages that mixed tutorials, reference and rationale, so an operator looking for a command read an explanation first; and the reusable commitlint rejected the `security` type the git rules allow. On 2026-12-23 hardcoded current versions in READMEs had already drifted from Packagist and from `composer.json`, while Packagist, the GitHub release and `CHANGELOG.md` already named the current version.

**Checked by.** F45 in the conventions check: `docs/README.md` exists with the four Diátaxis sections. Review comments, page kinds and README version wording are a review question.

**Exceptions.** A repo whose only docs are the README (no `docs/` directory) has nothing to index.

## F46 Periodic cross-review

**Rule.** Every qiick repo is reviewed on a schedule, not only when a pull request opens:

- **Daily rotation.** The Reviewer bot picks the next repos of the fleet each day, so every repo is reviewed at least once a cycle. Each review is done twice, by models of **two different families**, on the default branch's current state.
- **Read-only.** The reviewers never push, comment on pull requests or change settings. They write findings with Conventional Comments labels (F45), each with the file and line, the rule it breaks and a suggested fix.
- **Scope:** code quality and dead code, naming (the code rules), comments and docblocks, the app-ui UI standards in repos with a UI, and security smells (missing authorization, unsafe input handling, secrets, risky dependencies).
- **Findings go to the coordinator**, who de-duplicates the two reviews, drops what a check already enforces, and opens one issue per real finding in the repo, with the repo's labels and milestone (the git rules). A finding both families report is ranked higher; a finding only one reports is verified before it becomes an issue.
- **Security packages** (those that authenticate, authorize or hold keys and tokens: laravel-access, laravel-api-keys, laravel-mcp-oauth and laravel-oidc today) also get a weekly review by a frontier model, focused on F12 security properties and the OWASP and CWE lists (F42).

**Why.** Pull-request review sees only the diff, and on 2026-11-29 the fleet's drift (old names, stale comments, copied components) had grown between pull requests where no review looked. Two model families miss different things, so their overlap is a stronger signal than one review twice; routing findings through the coordinator keeps the issue trackers free of duplicates and of findings the checks already catch.

**Checked by.** The Reviewer bot's schedule and the coordinator's issues; nothing in the repo.

**Exceptions.** A repo that is archived or frozen leaves the rotation.
