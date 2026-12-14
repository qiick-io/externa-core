# 0029 Fleet Erasure and CIMD

## Status
Accepted

## Context
The 2026-11-24 analysis found that every package erases personal data its own way: `laravel-oidc` cascades `user_identities` on user delete, `laravel-access` has `PrincipalDirectory::eraseUser()`, `laravel-audit` has `AuditAnonymiser`, and `laravel-mcp-oauth`, `laravel-api-keys` and `laravel-outbound` have no erasure entry point. Also found that `mcp-oauth.cimd.enabled` is read by no code, because there is no fetcher for Client ID Metadata Documents.

## Decision
- **Personal data erasure across qiick packages has no common interface in a new package, and no orchestration copied into the products.** Every package that holds personal data ships an eraser class with **the same shape**, fixed by a qiick standard and checked by a conformance test. The product calls the erasers in order from an orchestrator of a few lines. If a formal interface is ever needed, it is added later, additively.
- **`qiick/laravel-mcp-oauth` depends on `qiick/laravel-outbound`** to fetch Client ID Metadata Documents (CIMD) behind outbound's SSRF guard (`RemoteUrlGuard`), so the SSRF rules stay in one place. **mcp-oauth `1.0.0` includes CIMD.** So **outbound `1.0.0` ships before mcp-oauth `1.0.0`**, and before oidc `1.0.0`, which already depends on outbound.
- **outbound `1.0.0` includes the per-endpoint throttle** (`webhook_endpoints.rate_limit_per_minute`), which moves from SHOULD to 1.0 scope.
- **`instituta-core` moves to PHP 8.4.**

## Erasure Shape (Standardized)
Each participating package ships an eraser class under `src/Erasure/` with method `erase(string $userId, string $userPublicId, string $mode, array $publicIds = [], array $identifiers = [], ?string $organisationId = null, bool $dryRun = false): ErasureReport`. Modes: `delete` removes rows that exist only for this person; `anonymise` keeps rows and scrubs personal columns. Reports list every store with counts and reason codes for kept rows (`legal_obligation`, `security_log`, `consent_evidence`, `encrypted_until_expiry`, `cache_ttl`, `outside_organisation_scope`). Rules: idempotent, one transaction per package, dry run writes nothing, event after commit (`SubjectErasedEvent`), explicit not cascade, caches too, no personal data in exceptions/logs, no eraser deletes the user row.

## Product Orchestrator
Each product owns an `erasure_requests` table with encrypted subject snapshot. Two branches: Branch A (erase person) locks out, revokes credentials, deletes OIDC, cancels outbound, processes product tables, access + user row in one transaction, audit last, atomic close. Branch B (remove from organisation) no lock-out, no user delete, scoped to organisation's principal and its keys/grants/memberships/audit. OIDC, settings, outbound not called in Branch B (declared out of scope).

## What Is Kept (Legal Obligations)
- Audit trail: rows stay, anonymised with constant tombstone (`erased`), `anonymised_at` set; `auth` log 730 days, others 365
- Principals: `erased` tombstone (restrict FKs from keys and audit)
- API keys and grants: revoked rows, personal columns nulled/tombstoned
- Consent records: until `retention_until`, constant tombstone instead of user identifier
- Outbound payloads: encrypted, expiring within 30 days

## Consequences
- Release order: outbound `1.0.0`, then oidc `1.0.0` and mcp-oauth `1.0.0`
- mcp-oauth's CIMD issue no longer blocked by decision; waits for outbound `1.0.0`
- Outbound 1.0 scope grows by per-endpoint throttle
- Standards Register gets erasure row pointing to app-ui standard
- Conformance tests E1–E14 for packages, C17 for products

## Links
- Refines: 0027 Pre-1.0 Extractions
- Amends: 0022 Answers on the mcp-oauth and access package designs
- Related: qiick/laravel-access design
- Related: qiick/laravel-audit design
- Related: qiick/laravel-oidc design
- Related: qiick/laravel-mcp-oauth design
- Related: qiick/laravel-api-keys design
- Related: qiick/laravel-outbound design
- Related: qiick/laravel-http-basics design
- Related: qiick/laravel-settings design
- Part of: Knowledge Base