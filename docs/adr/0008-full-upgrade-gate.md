# 0008 Full upgrade gate on every release

## Status

Accepted

## Date

2026-12-08

## Context

Externa supports operators who upgrade from several historical 1.x tags across SQLite, MySQL and PostgreSQL. A dependency-only patch can still break an upgrade path if migrations, installers or package pins change under the hood.

## Decision

Run the full upgrade gate before every Externa release, including dependency-only patches. Source versions on the gate include v1.0.0, 1.2.3, 1.3.0, 1.4.0, 1.5.3, 1.5.8 and 1.5.9 (SQLite for that set; MySQL and PostgreSQL at least from v1.5.9). Add new released patch lines to the source list when they ship.

## Alternatives considered

- Skip the full gate for dependency-only patches: rejected; those releases still reach production operators.
- Gate only from the previous patch: rejected; older supported tags must keep upgrading cleanly.

## Consequences

Release time grows with the matrix, but upgrade regressions are caught before the tag. The source-version list is part of the release checklist.

## Links

- [Release v1.5.10](https://github.com/qiick-io/externa-core/releases/tag/v1.5.10)
