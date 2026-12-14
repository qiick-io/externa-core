# 0013 Shared Packages for API Keys and Outbound HTTP

## Status
Accepted

## Context
Two independent read-only audits of externa-core, excubia-app, excubia-core, signaculum-core, instituta-core, qiick/laravel-oidc and app-ui found that core primitives already match across the four apps: full-token SHA-256 with prefix lookup and `hash_equals`; product + environment token prefixes (`ext_`, `exc_`, `ins_`, `sig_` with `live|test`); `<resource>:(read|write)` scopes with `write` implying `read`; rotation, expiry notice, IP allowlist, `last_used_ip`, enforced per-key rate limits; `migrations-frozen` in CI. The divergence is in copies of the same code drifting apart and public contracts each product answers differently.

## Decision
- **`qiick/laravel-api-keys`** — contract code only: token generation and parsing (`<product>_<live|test>_<id><secret>`, ≥160 bits CSPRNG), full-token SHA-256, `hash_equals` verification with rotation grace secret, scope-set parsing (fail closed on empty or unknown), RFC 6750 rejections, audit property. Does **not** ship models, roles, permissions, scope enums or tenancy.
- **`qiick/laravel-outbound`** — SSRF-safe outbound HTTP and one webhook signer. Guard from signaculum-core PR #189: curl-style IPv4 parsing, canonical IPv6 and IPv4-mapped forms, refusal of unresolvable hosts, pin on **every** request through `CURLOPT_CONNECT_TO`.
- **One webhook signature for the fleet**: `X-Qiick-Timestamp: <unix seconds>` and `X-Qiick-Signature: sha256=<hex HMAC-SHA256 of "{timestamp}.{raw body}">`, verified with replay window. externa-core keeps sending existing `X-Externa-Signature` and `X-Externa-Signature-V2` headers through a stated deprecation window alongside the new ones.
- **One identity schema for SSO**: `user_identities(user_id, issuer, subject)` with `UNIQUE(issuer, subject)`, compared case-sensitively; `users.password` nullable. No product keeps a one-to-one `oidc_sub` column.
- **One error contract** on every API-key and OAuth surface, as externa-core 1.5.0 already answers: `401 invalid_token`, `403 insufficient_scope`, `403 ip_not_allowed`.
- **One audit property**: every activity written under an API key or OAuth grant carries `api_key_id`. signaculum-core renames `api_key_uuid`; instituta-core adds it.
- The written standard follows the code. `app-ui` `docs/api-keys.md` describes a token and hash format none of the four apps use; it is corrected to the implemented format.

## Rollout
- Order: standards in `app-ui` → the two packages → adoption in excubia-app, signaculum-core, instituta-core (unreleased/beta: breaking changes and re-issued keys acceptable) → externa-core last.
- externa-core is released and has real users, so its adoption is additive and rehearsed: add `user_identities`, backfill from `oidc_sub`, read both during one release, drop column only in next; keep accepting legacy `ek_` tokens until stated end-of-life; send old and new signature headers through deprecation window.
- Each piece ships with a check that has been seen to fail.

## Security Defects Found (Fixed Separately)
- excubia-app `ApiKeyScopeEnum::scopesCreatorMayGrant()` ignored the creator and returned every scope; answered IP refusal with `insufficient_scope`.
- externa-core outbound webhooks validated URL then sent request unpinned (`DeliverOutboundWebhookJob`), open to DNS rebinding; both still pinned other requests with `CURLOPT_RESOLVE`.

## Alternatives Considered
- Keep per-product copies: rejected as it creates the same drift that `qiick/laravel-oidc` was created to end for SSO

## Consequences
- Shared packages eliminate copy-paste drift
- Single source of truth for security-critical code
- Package release policy: orchestrator may cut every package release it needs; 1.0.0 needs Luca's go after adoption in at least one non-externa product validates public API without breaking changes

## Links
- Part of: Knowledge Base
- Extends: 0019 One OIDC Client for Every Product
- Follows: Build Complete Where Change Is Expensive
- Related: 0016 MCP OAuth Stays Laravel-native
- Superseded by: Standards Register