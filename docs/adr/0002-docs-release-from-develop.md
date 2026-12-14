# 0002 Docs Release From Develop

## Status
Accepted

## Context
Docs releases 1.2.0 and 1.3.0 used a `release/X.Y.Z` branch to keep the version bump out of develop until approval. For 1.3.1, the question arose why a separate branch was needed since the PR to main is reviewed anyway.

## Decision
For externa-docs, the version bump goes directly on `develop` and the release PR is opened from `develop` to `main`. No `release/` branch.

## Alternatives Considered
- Keep `release/X.Y.Z` branch flow: rejected as it adds no safety since Luca reviews the develop → main PR anyway

## Consequences
- Simpler release process for docs
- One less branch to manage

## Links
- Part of: Docs Release Flow
- Supersedes: release/X.Y.Z branch flow used for docs 1.2.0 and 1.3.0