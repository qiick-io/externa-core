# 0004 Outbound webhooks use Standard Webhooks

## Status

Accepted

## Date

2026-11-20

## Context

Externa delivers outbound event webhooks to integrators. A custom envelope and signature scheme is costly once clients depend on it, and the rest of the fleet is moving to one signed delivery shape through `qiick/laravel-outbound`.

## Decision

Confirmed 2026-12-15. Externa 1.6.0 adds `webhook-id`, `webhook-timestamp`, and `webhook-signature` to the current outbound request. Consumers are idempotent on `webhook-id`. The current `{id, type, created_at, data}` payload stays byte-compatible during the transition. Externa 1.7.0 removes `X-Externa-Signature`.

## Alternatives considered

- Keep a product-only signature forever: rejected; dual maintenance and weaker interoperability.
- Hard cutover with no dual-header window: rejected for a stable released API.

## Consequences

The installed `qiick/laravel-outbound` 0.1 release owns signing, the SSRF guard, pinned transport, and jittered retry intervals. Externa's existing queue and settings store handle delivery state, automatic pause and the previous-key grace period during the dual-header window. The newer package coordinator would require a coordinated OIDC dependency upgrade and a per-attempt legacy header integration.

## Links

- [Standard Webhooks](https://www.standardwebhooks.com/)
- [Fleet signing decision](https://github.com/qiick-io/laravel-outbound/blob/develop/docs/adr/0002-standard-webhooks-for-fleet-signatures.md)
- [Externa webhook guide](../webhooks.md)
- [Externa 1.6.0 implementation](https://github.com/qiick-io/externa-core/compare/develop...feat/1.6.0-standard-webhooks)
