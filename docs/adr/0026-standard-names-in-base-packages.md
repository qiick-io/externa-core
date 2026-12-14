# 0026 Standard Names in Base Packages

## Status
Accepted

## Context
The `qiick/laravel-mcp-oauth` standards completeness review first gave every new package table a `mcp_oauth_` prefix, because `signaculum-core` `develop` already has a table named `oauth_pushed_authorization_requests`. On 2026-11-22 Luca accepted the review's recommendations but changed the table names, and set a general rule for every base package.

## Decision
- **Base packages use the most standard and best names, and the products adapt, not the other way round, as long as that is possible.** This covers table names, and so a package does not take a prefix just to avoid a name a product already uses.
- **Constraint 1**: Passport's own tables are never altered, and no package table collides with them. In `laravel/passport` 13.12.0 these are `oauth_auth_codes`, `oauth_access_tokens`, `oauth_refresh_tokens`, `oauth_clients` and `oauth_device_codes`. `oauth_personal_access_clients` from older Passport versions is avoided too.
- **Constraint 2**: A released product must not lose data. `externa-core` 1.x is released, so its released tables are never renamed in a way that loses data. Its OAuth is unreleased, so renames there are allowed.
- Signaculum is unreleased, so Signaculum renames its own `oauth_pushed_authorization_requests`, and the package keeps the standard name. Editing Signaculum's `create_` migration is allowed.
- A more specific name stays only where the concept is genuinely specific. A protocol prefix is the precise name for a protocol-specific concept, as in Passport's `oauth_` tables.

## Consequences
- `qiick/laravel-mcp-oauth` uses `oauth_client_metadata`, `oauth_blocked_redirect_hosts`, `oauth_consent_records`, and later `oauth_pushed_authorization_requests`, `oauth_token_metadata`, `oauth_dpop_proofs` and `oauth_audit_events`. No table keeps the `mcp_oauth_` prefix. Package's config, command and publish-tag namespaces stay `mcp-oauth`.
- Signaculum renames its PAR table, with `signaculum_pushed_authorization_requests` proposed (qiick-io/signaculum-core#238).
- `externa-core` needs no rename: its only OAuth table of its own, `oauth_blocked_redirect_hosts`, already has the standard name.
- `qiick/laravel-oidc` keeps the protocol-neutral `user_identities` and names its new logout revocation table `oidc_logout_revocations`, because that concept is specific to OIDC.
- Each package's reference schema and conformance check lists its table names and confirms none is a Passport table.

## Links
- Refines: 0024 Package Migrations Before Stable
- Refines: 0011 Fleet Core Schema
- Related: qiick/laravel-mcp-oauth standards completeness review
- Related: laravel-oidc standards completeness review
- Related: qiick/laravel-mcp-oauth design
- Part of: Knowledge Base