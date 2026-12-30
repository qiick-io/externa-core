# 0010 Starters maintenance autonomy

## Status

Accepted

## Date

2026-10-20

## Context

Externa starter repositories need routine package and security updates. Waiting for a human review on every maintenance bump slows fixes that are already proven by the build.

## Decision

Automated maintainers may update packages and apply security fixes on the starters after the build is proven green, and must follow the full release process: pull request, tag, and a documented GitHub release. The maintainer is notified when a new starter release is out; prior approval of each routine bump is not required.

## Alternatives considered

- Require prior human approval of every maintenance PR before merge: rejected for routine bumps; it adds delay without extra safety once CI has passed and the release process is followed.
- Auto-push tags without a PR or release notes: rejected; releases must stay reviewable and documented.

## Consequences

Starter patches ship faster. Every release remains traceable through PR and GitHub release metadata.

## Links

- Externa starter repositories under [qiick-io](https://github.com/qiick-io)
