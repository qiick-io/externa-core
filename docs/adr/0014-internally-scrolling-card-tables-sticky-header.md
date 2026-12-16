# 0014. Internally scrolling card tables keep a sticky header

- Status: Accepted
- Date: 2026-12-16
- Deciders: the maintainer

## Context

Dashboard cards scrolled tables in bare `overflow-auto` regions without sticky `thead`, so headers left the viewport while rows scrolled. Chart summary tables under bar charts had the same gap. The fleet rule in app-ui requires one scroll owner with a pinned header.

## Decision

Adopt `CardTableScroll` for dashboard card tables (insights collections, latest activity, largest files, storage trend) and for chart summary tables. Pass each region's translated card title as `label` so landmarks stay distinct. Rows scroll under a sticky header on the card surface.

## Alternatives rejected

- Adding sticky utility classes only on ad-hoc wrappers: duplicates the shared component and skips scroll-region a11y.
- Waiting for a full registry pin bump before fixing: leaves production dashboards broken meanwhile.

## Consequences

Dashboard card and chart-summary tables match Excuba/app-ui. Drop the local `label` override when Externa's registry pin includes the shared prop.

## Links

- PR: https://github.com/qiick-io/externa-core/pull/988
- Fleet ADR: https://github.com/qiick-io/app-ui/blob/develop/docs/adr/0022-internally-scrolling-tables-sticky-header.md
- Pattern: app-ui `docs/dashboard.md` — Internally scrolling tables
