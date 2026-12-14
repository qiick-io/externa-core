# 0022 Answers on the MCP-OAuth and Access Package Designs

## Status
Accepted

## Context
The designs for `qiick/laravel-mcp-oauth` and `qiick/laravel-access` left questions for Luca, and the Package Adoption Plan 2026-11 left one open point. On 2026-11-22 Luca approved every recommendation.

## Decision (qiick/laravel-mcp-oauth)
- externa-core moves its MCP OAuth code into the package **before** the release that first ships OAuth, so released code is never thrown away.
- The admin switch that turns OAuth on is stored in **each product's own settings store**.
- In instituta-core, an OAuth grant is an `api_keys` row bound to the principal. When a user belongs to several organisations, the **consent screen asks which one**, since `principals.organisation_id` is required (see 0025).
- The consent, admin and "Connected apps" pages become **`app-ui` registry components**.
- The package depends **only on interfaces**. It uses `qiick/laravel-access` to detect API actors once that package exists, and does not depend on `qiick/laravel-api-keys`. (Amended 2026-11-24 for outbound HTTP: the package now depends on `qiick/laravel-outbound` to fetch CIMD documents; the rest holds.)
- Its 0.x releases are cut by the orchestrator, under the package release policy.
- Revoked clients and revoked grants are **kept for 90 days** for audit, then deleted.
- excubia-app and instituta-core re-check **every** API key at use time (scopes ∩ owner's current permissions) from their first release.

## Decision (qiick/laravel-access)
- Jobs and commands with no credential behind them **keep the super-admin pass in v1**.
- In externa-core v2, keys with no owner are **kept only for the `public` role**. This breaks clients, so it waits for v2.
- In externa-core, the package's `Gate::before` is switched on by default **one minor release after a shadow comparison with zero mismatches**. The key's own `role_id` stops authorizing **only in v2**.
- A denial-only event (for the activity log or security monitoring) comes **after v1** of the package.
- instituta-core turns on Spatie teams **when per-organisation roles arrive**.
- The access conformance checks are numbered **after C70**, the last number already used by the fleet-contracts cross-review list.

## Decision (Adoption Plan)
- API key expiry notices belong in `qiick/laravel-api-keys`. Where the activity log lives is decided by the `qiick/laravel-access` design.

## Consequences
- Package designs finalized with clear boundaries
- Externa migration path defined for zero-breaking adoption
- Conformance check numbering coordinated across fleet

## Links
- Follows: 0022 MCP OAuth Package and No Identical Code Across Products
- Follows: 0020 Authorization Package qiick/laravel-access
- Refines: Package Adoption Plan 2026-11
- Part of: Knowledge Base