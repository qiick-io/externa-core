# 0019 Irreversible Down() for the Externa Owner Backfill

## Status
Accepted

## Context
The migration `2026_10_31_135404_add_owner_id_to_api_keys_table` is in the released `externa-core` v1.5.0. Its `down()` deleted `owner_id`, and with it every registered owner; running the backfill again would invent new ones. In production `migrate:rollback` was already refused by `AppServiceProvider`. The risk was a manual rollback, or a rollback in staging.

## Decision
**Option A**: Change **only** `down()`, which throws an irreversibility exception with the message `"ripristina il backup"`. `up()` stays byte for byte identical to the v1.5.0 version, and a test enforces this by failing CI if it changes. No data and no schema change.

## Alternatives Considered
- Create a new migration to fix: rejected as the migration is already released
- Allow rollback with data loss: rejected as it would invent new owners on re-run

## Consequences
- Released in `externa-core` v1.5.1 (release notes, PR #838, merge commit `383fdbe`), with a line in `UPGRADING`
- The exception is not a precedent: every other change to a released migration needs a new explicit ok from Luca

## Links
- Follows: 0024 Package Migrations Before Stable
- Part of: Knowledge Base