# 0014. Internally scrolling card tables keep a sticky header

- Status: Accepted
- Date: 2026-12-16
- Deciders: the maintainer

## Context

Dashboard cards scrolled tables in bare `overflow-auto` regions without sticky `thead`, so headers left the viewport while rows scrolled. The fleet rule in app-ui requires one scroll owner with a pinned header.

## Decision

Adopt `CardTableScroll` for dashboard card tables (insights collections, latest activity, largest files, storage trend). Rows scroll under a sticky header on the card surface.

## Alternatives rejected

- Adding sticky utility classes only on ad-hoc wrappers: duplicates the shared component and skips scroll-region a11y.
- Waiting for a full registry pin bump before fixing: leaves production dashboards broken meanwhile.

## Consequences

Dashboard card tables match Excuba/app-ui. Drop the local copy when Externa installs `@qiick/card-table-scroll` from a pin that includes the sticky-header docs.

## Links

- Fleet ADR: [app-ui docs/adr/0001-internally-scrolling-tables-sticky-header.md](https://github.com/qiick-io/app-ui/blob/develop/docs/adr/0001-internally-scrolling-tables-sticky-header.md)
