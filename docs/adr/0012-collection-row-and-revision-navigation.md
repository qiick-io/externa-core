# 0012 Collection row and revision navigation

## Status

Accepted

## Date

2026-12-16

## Context

Collection rows already opened their content, but navigation used a simulated link and Edit was a standalone icon. Revision history also repeated its parent link beside its filters.

## Decision

Use the collection name as the row link and put Edit in the row actions menu. Item rows keep their editor as their leaf destination. Use the item breadcrumb to return from revision history.

## Alternatives considered

Keep focus and link roles on table rows. That makes table navigation and independently focusable actions harder to use together.

## Consequences

Singleton collections still open their single content item. Selection and trash actions keep their independent controls.

## Links

- [Fleet decision and implementation](https://github.com/qiick-io/app-ui/pull/473)
- [Product implementation](https://github.com/qiick-io/externa-core/pulls?q=is%3Apr+head%3Afix%2Flist-page-row-navigation)
