# 0002 Public identifiers: dual in v1, UUID-only in v2

## Status

Accepted

## Date

2026-11-20

## Context

Externa's first stable API line exposes integer primary keys on the wire. Other qiick products that are not yet stable can publish UUID-only APIs from day one. Changing Externa's public identifiers without a deprecation window would break existing clients.

## Decision

Keep `/api/v1` compatible: URLs accept bigint or UUID, and responses carry both. Mark the bigint as deprecated with `Deprecation` and `Sunset` headers (and related link relations) for at least twelve months. Introduce `/api/v2` that exposes only UUIDs, including filter, sort and GraphQL `ID` alignment. OpenAPI 3.1 remains the hand-written source of truth for the HTTP contract.

## Alternatives considered

- Break v1 immediately to UUID-only: rejected; stable clients need a sunset window.
- Keep bigint forever on the public wire: rejected; the fleet standard is UUID on every external contract.

## Consequences

Clients must migrate before Sunset. Deprecation headers appear on bigint responses. GraphQL and REST stay aligned on the identifier model for each API major version.

## Links

- Tracked in [qiick-io/externa-core#827](https://github.com/qiick-io/externa-core/issues/827)
- Related fleet notes: [qiick-io/app-ui `docs/adr/`](https://github.com/qiick-io/app-ui/tree/develop/docs/adr)
