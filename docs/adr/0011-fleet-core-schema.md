# 0011 Fleet Core Schema

## Status
Accepted

## Context
Luca wants a core schema that never needs a table rewrite or costly data migration later. Two independent read-only audits inventoried the users, auth, tenancy, settings, activity and API-key tables of externa-core, excubia-app, signaculum-core and instituta-core, then stress-tested a target schema against fifteen future features.

## Decision
- The test for "decide now" is whether the change later would rewrite an existing table. New tables are additive at any time. Shapes that existing rows depend on are fixed now: id types, morph columns, owners, tenancy and permission pivots.
- **Public IDs are UUID v7** for users, organisations and principals, using Laravel's native `HasUuids` (RFC 9562, time-ordered). Internal `users.id` stays bigint everywhere and is never rewritten. `users.public_id uuid UNIQUE` is the id exposed outside the database. In signaculum-core the existing `subject` column **is** that public id (declared divergence: it is also the OIDC `sub`), so there is no second UUID column. instituta-core moves from ULID to UUID while unreleased.
- **Per-organisation roles use Spatie Permission teams**: `teams => true` with `team_foreign_key = organisation_id`, enabled before roles exist in an organisation. Enabling them later goes through `permission:setup-teams`, which rebuilds primary keys of `model_has_roles` and `model_has_permissions` — exactly the rewrite this note exists to avoid. signaculum-core's JSON roles on memberships stay as a declared divergence (they feed OIDC claims).
- **SSO identity is `user_identities(issuer, subject)` everywhere**, as `qiick/laravel-oidc` ships. No `oidc_sub` column on `users`; excubia-app drops its unused one.
- **`users` never carries `organisation_id`**. Belonging to an organisation is a membership row (`organisation_user`, unique on organisation and user), so a user can be in many organisations and move between them without touching `users`.
- **Activity log morphs are `string(64)`**, holding bigint, UUID and ULID ids alike. Every activity row also has a nullable, indexed `organisation_id`. `api_key_id` stays in `properties`.
- **API keys are owned by a principal**: `owner_principal_id` → `principals(id uuid, type user|service, user_id nullable, organisation_id nullable, name, deactivated_at)`. Every user has a principal row. `created_by` stays a user foreign key. The `qiick/laravel-api-keys` package stays contract-only and does not ship this table.
- **`users` baseline**: `public_id`, `timezone` (default `UTC`) and `locale`; `username` nullable, unique and lowercase; nullable `password` for passwordless, SSO and LDAP; `softDeletes` with erasure by later anonymising job. Product preferences stay product columns or settings.
- **Settings are scoped** with externa-core's shape: `(scope, scope_id, group, key)` unique, with `scope_id` a string so it can hold UUIDs. Products with flat keys move to `scope = instance`.

## Alternatives Considered
- Bigint public IDs: rejected as they leak internal sequence and don't work across databases
- ULID for public IDs: rejected in favor of UUID v7 (time-ordered, standard)
- `organisation_id` on `users`: rejected as it prevents multi-org membership
- `morphs` as bigint: rejected as it can't hold UUID/ULID

## Consequences
- Spike verified: Spatie teams with UUID `organisation_id` work on every engine (PostgreSQL, MySQL, MariaDB, SQLite)
- Mixed role holders (bigint `User` and UUID `Principal`) only work if `User::$keyType = 'string'`, which would break externa-core's public API — therefore only users hold Spatie roles
- Lockout state (columns on `users` or `login_lockouts` table) is additive, not urgent
- Rollout order: spike → excubia-app, signaculum-core, instituta-core (unreleased/beta, breaking migrations fine) → externa-core last (additive migrations only, rehearsed on all four engines with populated 1.x data)

## Links
- Refines: 0012 Roles, Groups, Initial Admin and Username
- Refines: 0013 Shared Packages for API Keys and Outbound HTTP
- Follows: Standards Register
- Part of: qiick Overview