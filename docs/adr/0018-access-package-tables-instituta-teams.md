# 0018 Access Package Tables and Instituta Teams

## Status
Accepted

## Context
The `qiick/laravel-access` standards review asked Luca four questions and resolved that the package owns no tables: products own the group tables, and the package ships a reference schema and conformance checks. On 2026-11-22 Luca accepted all four recommendations and made two changes.

## Decision
- **`SuperAdminGuard` is in 1.0**.
- **Break-glass applies to direct super-admins only, but ignores the team filter**.
- **Expired group memberships are kept**.
- **Instituta turns Spatie teams on NOW, in its create_ migrations, while it is unreleased**. The team column is named `organisation_id`, as in 0011, not `team_id`.
- Under 0026, **`team_foreign_key` is also aligned to `organisation_id` in other products, but only where possible without data loss**. Signaculum and excubia are unreleased, so they align in their create_ migrations. externa 1.x is excluded: it keeps `team_id` until v2, or until an additive path exists.
- **The group tables ship as laravel-access package migrations**, the same way as laravel-oidc and laravel-outbound. Covers groups and memberships, with `expires_at`, `public_id`, `metadata` and the rest. Package loads mandatory tables; optional ones published under a tag.
- **Spatie's own tables stay Spatie's, and the package never edits them**.
- **For externa 1.x the path is additive and loses no data**: new package tables, re-runnable data copy from externa's current `user_groups` / `user_group_user` tables, old tables kept until v2.
- **Products that already have group tables and are pre-1.0** (excubia, signaculum, instituta) recreate their schema on the package tables.
- **In externa-core 1.x, `qiick/laravel-access` adopts externa's existing `user_groups`, `user_group_user` and `user_group_role` tables as they are**. A column-by-column check found them identical to the package's shape, except for missing additive pieces. One additive externa migration adds: `user_groups.public_id` (nullable → backfill → unique NOT NULL), `user_groups.metadata`, `user_group_user.expires_at`, missing indexes. Only externa sets `access.migrations.load = false`. Package conformance check verifies shape matches. Table names are fixed, standard ones, not configurable. No data copy, no interim names, no rename in v2.

## Alternatives Considered
- Package owns no tables (reference schema only): rejected as conformance checks didn't catch a super-admin bypass for API actors
- Separate table for instance keys: rejected as it would double the API key code

## Consequences
- Group tables standardized across fleet via package migrations
- Externa 1.x gets additive migration path with no data loss
- Pre-1.0 products recreate on package tables
- Spatie tables remain untouched by the package

## Links
- Supersedes first R1 of qiick/laravel-access standards review
- Refines: qiick/laravel-access design
- Refines: 0011 Fleet Core Schema
- Follows: 0026 Standard Names in Base Packages
- Follows: 0024 Package Migrations Before Stable
- Follows: 0022 MCP OAuth Package and No Identical Code Across Products
- Related: 0020 Authorization Package qiick/laravel-access
- Related: qiick/laravel-outbound standards review
- Part of: Knowledge Base