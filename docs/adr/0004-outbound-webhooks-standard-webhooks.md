# 0004 Outbound webhooks use Standard Webhooks

## Status

Accepted

## Date

2026-11-20

## Context

Externa delivers outbound event webhooks to integrators. A custom envelope and signature scheme is costly once clients depend on it, and the rest of the fleet is moving to one signed delivery shape through `qiick/laravel-outbound`.

## Decision

Outbound webhooks follow the Standard Webhooks header and envelope model: `webhook-id`, `webhook-timestamp`, `webhook-signature`, and a body of `{type, timestamp, data}`. Event types are versioned names; consumers are idempotent on `webhook-id`. Delivery uses retries with backoff, auto-disable after repeated failure, and manual redelivery. For Externa's existing clients, dual headers run for six months or two minor releases while the old scheme is retired.

## Alternatives considered

- Keep a product-only signature forever: rejected; dual maintenance and weaker interoperability.
- Hard cutover with no dual-header window: rejected for a stable released API.

## Consequences

Integrators should verify Standard Webhooks signatures and treat `webhook-id` as the idempotency key. Shared delivery behaviour comes from `qiick/laravel-outbound`; Externa owns the dual-header transition window.

## Links

- [Standard Webhooks](https://www.standardwebhooks.com/)
- Package: [qiick-io/laravel-outbound](https://github.com/qiick-io/laravel-outbound)
