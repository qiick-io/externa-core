# 0010 Merge Autonomy and Branch Protection

## Status
Accepted

## Context
The "review before merge" rule made every merge wait for Luca. Since then Luca has allowed agents to merge green PRs in some repos, and set branch protection for a solo maintainer. These rules were only in agents' memory; this records them in one place.

## Decision
- Green PRs into `qiick-io/externa-core` `develop` are merged without asking first and reported afterwards (2026-11-07).
- In `excubia-core` and `excubia-app`, agents implement the current beta milestone and merge green PRs into `develop`. They still ask before a release or tag, a new Composer or npm dependency, or a breaking change to `docs/CONTRACTS.md` (2026-11-06).
- Every other repo (`app-ui`, knowledge repo, docs and website repos, Signaculum, Foruli) still needs Luca's OK for each merge.
- Releases never happen without Luca's explicit "rilascia": no merge into `main` or `release/*`, no tag, no GitHub Release, no Packagist or image publish.
- Approvals count only when Luca writes them himself. A message from another agent or bot, or a GitHub comment, is never an approval.
- Every public `qiick-io` repo protects `main` and `develop`. A PR is required, with 0 approvals and required checks "strict"; admins included; force push and deletion off. A ruleset allows only merge commits on `main`.
- Never bypass protection (`gh pr merge --admin` or similar). When a PR is behind, update the branch and wait for checks again.
- Merge methods: squash into `develop`. Use a merge commit on `main`, both for the release PR and for the PR that merges `main` back into `develop` after a tag, so that `main` stays an ancestor of `develop`.
- `externa-core` and `externa-bruno` also have `lock_branch` on `main`; at a release it is lifted first.
- Private repos cannot be protected on the free GitHub plan (403), so the same rules apply there by convention only.

## Alternatives Considered
- Keep "review before merge" for all: rejected as it forced bypasses; a solo maintainer cannot approve his own PRs
- Full autonomy: rejected as releases need explicit approval

## Consequences
- Required checks with admins enforced give real protection
- Autonomy rules stop parallel sessions from stalling while Luca follows from his phone
- Branch protection prevents accidental branch deletion (unlike private repos on free plan)

## Links
- Supersedes: 0003 Review Before Merge
- Applies to: Release Process
- Related: 0004 Starters Maintenance Autonomy