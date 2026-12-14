# 0003 Review Before Merge (Superseded)

## Status
Superseded

## Context
Standing rule from Luca for all code work by bots and agents: no merges and no code changes land without Luca's review.

## Decision
No merges and no code changes land without Luca's explicit approval. Agents open PRs and wait for his explicit OK before merging. Destructive git steps (force-push, history rewrites) always need Luca's confirmation.

## Alternatives Considered
- Autonomous merges: rejected initially, later partially adopted for specific repos (see 0010)

## Consequences
- Luca maintains control over every code change
- Starters' routine maintenance is an exception (see 0004)

## Links
- Superseded by: 0010 Merge Autonomy and Branch Protection
- Exception: 0004 Starters Maintenance Autonomy
- Applies to: Release Process