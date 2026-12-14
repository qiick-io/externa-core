# 0001 Branch Cleanup After Merge

## Status
Accepted

## Context
Merged branches were piling up locally and on GitHub. A standardized procedure across all bots that work on code was needed.

## Decision
After every PR merge or release, merged branches are cleaned up (local and remote). Automatic branch deletion on merge is enabled on GitHub. `main` and `develop` are never deleted.

## Alternatives Considered
- Manual cleanup: rejected as error-prone and inconsistent
- No cleanup: rejected as it clutters the repo

## Consequences
- Repos stay tidy with one standard procedure for every code bot
- `main` and `develop` are protected from accidental deletion

## Links
- Related: 0010 Merge Autonomy and Branch Protection
- Part of: Branch Cleanup