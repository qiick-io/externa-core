# 0007 Releases ship only stable Composer packages

## Status

Accepted

## Date

2026-11-22

## Context

Externa is on a stable 1.x line with frozen app migrations. Shared qiick packages that Externa will require still ship their own migrations. Pulling a beta package into an Externa release would freeze that package's schema under Externa's upgrade promises while the package was still disposable.

## Decision

An Externa release must not require a Composer package that is still in beta. A package must publish a stable `1.0.0` (no pre-release suffix) before an Externa release depends on it, unless there is an explicit one-off exception. Once a package ships inside an Externa release, that package's migrations are frozen the same way Externa's are: only additive forward migrations afterwards.

## Alternatives considered

- Allow beta packages inside Externa releases: rejected; operators would inherit disposable schema under a stable product tag.
- Freeze package migrations from the first beta: rejected for packages; until 1.0.0 they may edit `create_` migrations like other unreleased schema.

## Consequences

Adoption of shared packages is gated on their stable tags. Externa's upgrade path stays additive after each release that pinned a package.

## Links

- Related fleet notes: [qiick-io/app-ui `docs/adr/`](https://github.com/qiick-io/app-ui/tree/develop/docs/adr)
