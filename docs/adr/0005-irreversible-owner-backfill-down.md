# 0005 Irreversible `down()` for the API-key owner backfill

## Status

Accepted

## Date

2026-11-22

## Context

Migration `2026_10_31_135404_add_owner_id_to_api_keys_table` shipped in Externa v1.5.0. Its `down()` dropped `owner_id` and would erase registered owners; re-running the backfill would invent new ones. Production already refused `migrate:rollback`, but a manual rollback in staging remained a risk. Released migrations are normally never edited.

## Decision

As an explicit one-off exception, change only `down()` so it throws an irreversibility exception that tells the operator to restore from backup. Leave `up()` byte-identical to the v1.5.0 version, enforced by a CI test. No schema or data change on upgrade.

## Alternatives considered

- Ship a new forward migration only: rejected; the dangerous `down()` would remain on the released migration.
- Allow rollback with owner loss: rejected; a later backfill would invent owners.

## Consequences

Shipped in Externa v1.5.1 with an `UPGRADING` note. The exception is not a precedent; any other edit to a released migration needs a fresh explicit approval.

## Links

- [Release v1.5.1](https://github.com/qiick-io/externa-core/releases/tag/v1.5.1)
- [PR #838](https://github.com/qiick-io/externa-core/pull/838)
