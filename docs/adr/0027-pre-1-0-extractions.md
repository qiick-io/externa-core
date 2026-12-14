# 0027 Pre-1.0 Extractions

## Status
Accepted

## Context
Luca approved, on 2026-11-23, four extractions that touch tables and must land before the qiick packages' `1.0.0`: principals in `qiick/laravel-access` design, `qiick/laravel-audit` design, `qiick/laravel-settings` design and standard agent conversations. The Team Leader bot recorded the "standard and safe" choices inline in those designs under Luca's delegation.

## Decision
- **Principals move into `qiick/laravel-access`**. The package owns the `principals` migration and a config-driven organisation rule (`organisation_required`, `instance_types`); products keep organisations, memberships, invitations, branding, organisation MFA and Instituta's grants. Supersedes the design's earlier "no package tables" position for `principals`.
- **The organisation FK on `principals.organisation_id` is restrict, never cascade**. Deleting an organisation is a product job: deactivate every principal of the organisation with `deactivation_reason = offboarded`, revoke every key they own (api-keys reason `owner`), then delete the organisation. Principal and audit rows stay as evidence. Signaculum and instituta change their `create_` migrations.
- **`api_keys.owner_principal_id` ends as restrict and NOT NULL in signaculum, instituta and excubia**. Only instituta has that shape today; signaculum and excubia are nullable `nullOnDelete` and change it in their pre-release create migrations, backfilling or revoking null owners first. Externa 1.x stays nullable and becomes NOT NULL in v2.
- **laravel-audit keeps externa's existing table through additive columns, with no in-place widening**. A Spatie v5 four-engine spike is the first implementation step; a hard-coded causer write forces a required override of the logging action. `schema_version` has one meaning: `0` = legacy externa row with bigint `api_key_id`, `1` = current format with UUIDs, future values additive. Free-text `description` inside the anonymiser's erasure scrub.
- **laravel-settings has no `public_id`**. The natural key `(scope, scope_id, group, key)` is the public identity, the bigint never leaves the database, and a nullable `public_id` can be added later additively. `settings_dedupe_archive` stays externa's migration artefact until v2, and no organisation-scoped key is needed before 1.0.
- **Conversation storage stays laravel/ai's published migration, with no new qiick package**. Conformance forbids edits to the vendor tables. In instituta, conversations are isolated per organisation through an additive side table `agent_conversation_contexts` with a restrict FK to `organisations`; the context row is written by decorating the container's `ConversationStore` binding, in the same transaction as the conversation, with no organisation-free conversation committed. Other products with organisations and conversations use the same side table.
- **Externa's adoption of all four extractions is additive and reversible**. New tables and guarded nullable columns, re-runnable backfills with `--verify`, `down()` dropping only what `up()` added, no legacy row rewritten or deleted. Each adoption is **blocked on the relevant package's `1.0.0`**, because an externa release ships only stable packages (0024).
- **Audit retention is 365 days by default and 730 days for the security log (`auth`)**. `audit.retention_days = 365` is the general floor; the `auth` log has a longer 730-day floor. The purge runs a 365-day pass with `auth` excluded and a separate 730-day pass for `auth`, so the two floors cannot be conflated.

## Consequences
- Four extractions defined with clear ownership boundaries
- Externa adoption sequenced: waits for package 1.0.0, additive and reversible
- Audit retention policy set with separate floors for general and security logs

## Links
- Refines: 0024 Package Migrations Before Stable
- Refines: 0011 Fleet Core Schema
- Refines: 0014 Core Hardening
- Related: qiick/laravel-access design
- Related: qiick/laravel-audit design
- Related: qiick/laravel-settings design
- Related: Agent Conversations Design
- Part of: Knowledge Base