# 0017 Migrations Freeze at First Stable Release

## Status
Accepted

## Context
The `app-ui` check `migrations-frozen` treats every migration already on `main`, on the latest `v*` tag (betas included) or listed in `database/migrations/.frozen` as untouchable. Products that only ship betas piled up `add_…` / `alter_…` migrations for schema they could still have written correctly. On 2026-11-20 it caused a real defect: instituta-core #368 restored a frozen `create_` migration and re-applied the change in a new one, and a fresh install on MySQL 8.4 then failed before the new migration could run.

## Decision
- **Migrations freeze at the first stable release**, a `v*` tag without a pre-release suffix (`v1.0.0`, not `v1.0.0-beta.3` or `-rc.1`). Until then a schema change edits the `create_…` migration of that table, and whoever has a database recreates it (`migrate:fresh --seed`). After it, migrations are forward-only: never edited, renamed or deleted.
- Before the first stable release, any `add_…` / `alter_…` / `drop_…` migrations accumulated during the betas are **folded into the `create_…` migrations**, so a product ships its 1.0 with one migration per table.
- **Betas say it**: a beta's release notes state that an upgrade may require recreating the database.
- This includes `excubia-app`, even though it runs in production for dogfooding. Losing that data on a schema change is acceptable.
- `externa-core` is stable (1.x) and stays frozen. `excubia-core` is a package with no app schema of its own.
- The `.frozen` baseline files in products without a stable release are removed. They froze migrations before any stable release, which this decision undoes.

## Alternatives Considered
- Freeze at first beta: rejected as it prevents schema fixes during beta
- Never freeze: rejected as it leads to migration pile-up and defects

## Consequences
- `app-ui`'s `migrations-frozen.sh` freezes only against the latest **stable** tag (and the `main` commit of that tag), and passes when no stable tag exists
- instituta-core #368 goes back to editing the `create_` migrations directly
- signaculum-core folds this week's migrations into its `create_` migrations before 1.0: timezone, organisation on activity, scoped settings, principals, roles and username

## Links
- Refines: Build Complete Where Change Is Expensive
- Part of: Knowledge Base