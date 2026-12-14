# 0032 Externa 1.5.10 and the Full Upgrade Gate

## Status
Accepted

## Context
Externa 1.5.10 (security hotfix: vite-plus 1.5.1 and the passkey libraries) was released on 2026-12-08.

## Decision
- The full upgrade gate passed before release: from v1.0.0, 1.2.3, 1.3.0, 1.4.0, 1.5.3, 1.5.8 and 1.5.9 on SQLite, and from v1.5.9 on MySQL and PostgreSQL.
- The full gate runs even for a dependency-only patch.
- v1.5.9 is added to the gate's list of source versions. The list is now v1.0.0, 1.2.3, 1.3.0, 1.4.0, 1.5.3, 1.5.8 and 1.5.9.

## Consequences
- Every patch release validates upgrades from all supported historical versions
- Gate list grows with each minor release
- SQLite, MySQL and PostgreSQL all tested

## Links
- Follows: Release Process
- Related: Externa Overview