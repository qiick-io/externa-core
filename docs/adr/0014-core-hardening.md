# 0014 Core Hardening

## Status
Accepted

## Context
The core of every app must be super solid and deliberately overkill now, so that no future feature needs an expensive migration because a field was forgotten today. A second dual audit was run with a conformance matrix, 28-feature stress test, overkill target schema and executable checks.

## Decision
- **Instance super-admin is not a Spatie team assignment**. With `teams => true`, the team column is part of the PK of `model_has_roles`. If no team is set, `assignRole` fails on NOT NULL and `hasRole` reads `whereNull` on pivot, so always false. The instance `super-admin` is resolved by the fleet's `EffectivePermissionResolverService` without the team filter, from direct roles and instance-level groups. `Gate::before` uses that resolver. Organisation roles use teams through middleware that runs `setPermissionsTeamId($organisationId)` before `SubstituteBindings`, then `forgetCachedPermissions()` and `unsetRelation('roles'|'permissions')` on a switch. No default or fake organisation.
- **Future-dated columns are `dateTime`, never MySQL `TIMESTAMP`** (ends 2038-01-19). Covers `api_keys.expires_at`, `previous_key_valid_until`, invitation expiry, legal-hold-until, scheduled-at. Past-event stamps follow Laravel's defaults.
- **Foreign-key actions never erase evidence**:
  - Membership pivots, group pivots, `user_identities.user_id` → cascade
  - `principals.user_id` → null (principal row stays for audit, `deactivated_at` set)
  - `api_keys.owner_principal_id` → restrict, or null plus revoke job; never silent cascade
  - `api_keys.created_by` → null
  - Activity morphs → no foreign key; erasure anonymises or purges through a job
- **No internal bigint id leaves the database**. APIs, webhooks and audit properties expose UUIDs only: `users.public_id` (Signaculum `subject`), `api_keys.uuid`, organisation and principal UUIDs. `activity_log.properties.api_key_id` holds the key's **public UUID**.
- **Soft-deleted users release their unique values by anonymisation**. On delete or erasure, `email` and `username` are rewritten to a unique tombstone value.
- **Uniqueness never relies on NULL**. Applies to scoped settings (`scope_id` NOT NULL, `''` for instance scope) and Spatie global role definitions (NULL hole in unique key). Roles created only through `firstOrCreate` in `<app>:sync-permissions`.
- **Machine errors expose `error`, never `code`**. instituta-core renames its field before freeze.
- **The initial-admin seeder is a no-op when the email exists**, in every environment.
- **Secrets at rest use Laravel's `encrypted` cast** (2FA secrets, webhook secrets, IdP client secrets). Key rotation goes through `APP_PREVIOUS_KEYS`.
- **Every decision ships with a conformance check** in the `app-ui` standards pack. Suite runs against freshly migrated database and built config on PostgreSQL and MySQL. A deliberate break must have been seen to turn each check red. A product may skip a check only with a `divergences` entry in `qiick-standards.json` with reason, decision link and `review_by` date.

## Luca's Decisions (2026-11-20)
- instituta-core folds its **whole** ULID web to UUID v7 now, inside the `create_` migrations.
- DATETIME only for **future-dated** columns. `created_at`, `updated_at`, `deleted_at` follow Laravel's defaults.
- externa-core gets its additive programme in **1.6.0**: `user_identities` with `oidc_sub` backfill and dual read, `public_id`, string activity morphs with `organisation_id`, principals with `owner_principal_id`, settings `scope_id` fix, Spatie teams before any organisation, Standard Webhooks with dual headers. Every migration additive and rehearsed on all four engines with populated 1.x data.
- Legacy windows in externa-core: `ek_` tokens accepted for **12 months** after API-keys package ships, with warning 90 days before end. Legacy `X-Externa-*` webhook headers sent for **6 months or two minor releases**, whichever is longer.

## Alternatives Considered
- MySQL `TIMESTAMP` for future dates: rejected due to 2038 limit
- Cascade deletes for audit: rejected as it erases evidence
- Bigint IDs on wire: rejected as they leak internal sequence

## Consequences
- Schema is hardened against future migrations
- Conformance checks prevent regression
- Externa 1.6.0 programme defined with rehearsed migrations

## Links
- Refines: 0011 Fleet Core Schema
- Refines: 0012 Roles, Groups, Initial Admin and Username
- Follows: 0017 Migrations Freeze at First Stable Release
- Part of: Knowledge Base