# 0006 API-key permission re-check from API v2

## Status

Accepted

## Date

2026-11-22

## Context

API keys can outlive the permissions of the person who created them. OAuth grants already re-check the owner's current permissions at use time. Plain API keys in the 1.x line did not, so a revoked permission could still authorize calls that used an old key.

## Decision

From Externa API v2, plain API keys are re-checked against the owner's current permissions on every call. Document the behaviour change in the upgrade notes. The 1.x line keeps the previous plain-key behaviour; OAuth grants continue to re-check as they already do.

## Alternatives considered

- Re-check plain keys in 1.x without a major API bump: rejected; it would change authorization semantics for existing stable clients mid-line.
- Never re-check plain keys: rejected; stale keys would ignore permission removals.

## Consequences

v2 clients see denials when the owner loses access. Operators rotating roles should expect keys to follow. Other products that are not yet stable may adopt use-time re-check for every key from the start.

## Links

- Related: [0002 Public identifiers: dual in v1, UUID-only in v2](0002-public-identifiers-v1-dual-v2-uuid.md)
