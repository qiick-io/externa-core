# 0003 CMS query dialect `qiick-cms-query/1`

## Status

Accepted

## Date

2026-11-20

## Context

Externa already publishes a list/filter/sort/include query shape for its headless CMS API. Introducing a second dialect (or adopting a third-party query builder as the public contract) would force clients and documentation to diverge.

## Decision

The dialect Externa publishes, named `qiick-cms-query/1` (`filter[...]` with operators, `sort`, `include`), is the product query contract. It is documented in OpenAPI. An unknown operator returns 422. In API v2, `include` must not change a property's JSON type: an expanded relation uses its own key, never replaces an id in place.

## Alternatives considered

- Adopt `spatie/laravel-query-builder` as the public dialect: rejected; Externa's existing shape is already shipped and documented.
- Allow a second product-specific dialect beside this one: rejected; one named dialect keeps clients and conformance simple.

## Consequences

Standards and other products that mirror Externa's list API reuse this dialect. OpenAPI and conformance checks treat unknown operators as errors. Relation expansion rules tighten in v2.

## Links

- OpenAPI documents in this repository
- Related fleet notes: [qiick-io/app-ui `docs/adr/`](https://github.com/qiick-io/app-ui/tree/develop/docs/adr)
