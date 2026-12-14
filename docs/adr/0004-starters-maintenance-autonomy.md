# 0004 Starters Maintenance Autonomy

## Status
Accepted

## Context
The Externa starters need routine maintenance (package and security updates).

## Decision
Bots have maintenance autonomy on the starters. They may update packages and apply security fixes, after proving the build works, and must follow the full release process: PR, tag, and a well-documented GitHub release with all PR metadata. Luca only needs to be told when a new release is out.

## Alternatives Considered
- Require Luca's review for every starter update: rejected as routine maintenance should not wait on Luca

## Consequences
- Routine maintenance does not block on Luca
- Releases stay traceable through full release process
- Luca is notified of every new starter release

## Links
- Exception to: 0003 Review Before Merge
- Follows: Release Process
- Part of: Externa Starters