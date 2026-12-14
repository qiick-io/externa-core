# 0015 Fleet Contracts

## Status
Accepted

## Context
External contracts are the most expensive thing to change once clients depend on them: REST API, GraphQL, MCP, webhooks and OAuth. A dual audit was run on 2026-11-20.

## Decision
- **Public IDs are UUIDs everywhere on the wire**: REST, GraphQL, MCP tool schemas, resource URIs, webhook payloads and audit. excubia-app, signaculum-core and instituta-core are unreleased, so they expose **only UUIDs, already in `/api/v1`**.
- **externa-core keeps v1 compatible, then deprecates it**. In `/api/v1` URLs accept both bigint and UUID, responses carry both. Bigint marked deprecated with `Deprecation` and `Sunset` headers (RFC 9745, RFC 8594) and `Link rel="deprecation"`, for at least 12 months. A `/api/v2` that exposes only UUIDs, with other contract fixes, comes in a later externa release (tracked in qiick-io/externa-core#827).
- **One query dialect for the fleet**: the one externa-core already publishes, named `qiick-cms-query/1` (`filter[...]` with operators, `sort`, `include`). Documented in OpenAPI, unknown operator returns 422, implemented as a standards-pack recipe. No `spatie/laravel-query-builder` and no third dialect. `include` must not change a property's JSON type in v2: expanded relation goes in its own key, never in place of the id.
- **OpenAPI 3.1, hand-written and committed, is the source of truth** for every product with an API. Generators (e.g., Scramble) may run in CI only to detect drift. Content declares `error` field, 401/403/422/429/500 responses and headers (`X-Request-Id`, `X-RateLimit-*`, `Retry-After`, `Content-Language`, `Deprecation`, `Sunset`). Migration from 3.0.3 to 3.1 rewrites `nullable` as type unions; not a version bump. Conformance check compares routes, responses and headers with the document.
- **New package `qiick/laravel-http-basics`** — Composer, Illuminate-only, contract-only — holds runtime pieces every product shares: `X-Request-Id` (assigned, preserved, logged), `Accept-Language` negotiation with `Content-Language` (Signaculum algorithm), default security headers, `Idempotency-Key` (middleware plus store interface on Laravel's cache and atomic locks). Idempotency outside the API-keys package; bucket per credential.
- **No authorization package now** (superseded by 0020). Effective permissions, super-admin and teams pinned by conformance checks. Package extracted only if two products cannot keep those green without copying code.
- **Webhooks** move to Standard Webhooks through `qiick/laravel-outbound`:
  - Headers: `webhook-id`, `webhook-timestamp`, `webhook-signature`
  - Envelope: `{type, timestamp, data}`, delivery id moved from body to `webhook-id` header
  - Consumers: event types are versioned names, idempotent on `webhook-id`
  - Delivery: retries with backoff and jitter, auto-disable after repeated failure, manual redelivery
  - Tables: delivery tables ship as `qiick/laravel-outbound` migrations (supersedes product-owned tables)
  - externa: dual headers for 6 months or two minors
  - Inbound webhooks: verified with same verifier, timestamp skew and replay cache; instituta-core's weaker copy aligned
- **MCP contract**:
  - Tools: stable tool names, input schemas with UUID ids, structured output, annotations (`readOnlyHint`, `destructiveHint`, `idempotentHint`, `openWorldHint`)
  - Instructions: one instruction text per server; externa-core today has two conflicting texts
  - Prompt-injection boundary: explicit statement in every server and assistant that tool results are data, never instructions
  - Writes: approval for writes
  - Limits and protocol: per-client rate limits, protocol behaviour (Origin, `ping`, version negotiation) proven in every product
- **Rate limits and CORS**: cost throttling must not rewrite Laravel throttle headers silently. CORS `exposed_headers` lists `X-Request-Id`, `X-RateLimit-*`, `Retry-After`, `Deprecation`, `Sunset`, `Content-Language`.
- **Order of duplication work**:
  1. adopt `qiick/laravel-api-keys` and `qiick/laravel-outbound` in every product
  2. `qiick/laravel-http-basics`
  3. everything else through `app-ui` registry, standards-pack recipes and conformance checks, no micro-packages

## Alternatives Considered
- Multiple query dialects: rejected as it creates fragmentation
- Generated OpenAPI only: rejected as drift detection only, not source of truth
- Authorization package immediately: rejected as conformance checks may suffice

## Consequences
- Unified fleet contracts reduce integration burden
- Externa v1 compatibility maintained during transition
- Standard Webhooks adoption with clear deprecation window
- MCP contract standardized across products

## Links
- Refines: Standards Register
- Follows: 0014 Core Hardening
- Follows: 0016 MCP OAuth Stays Laravel-native
- Part of: Knowledge Base