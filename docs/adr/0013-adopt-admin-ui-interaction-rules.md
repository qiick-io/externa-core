# 0013 Adopt admin UI interaction rules

## Status

Accepted

## Date

2026-12-16

## Context

App-ui [ADR 0021](https://github.com/qiick-io/app-ui/blob/develop/docs/adr/0021-align-admin-ui-interactions.md) and PR [#474](https://github.com/qiick-io/app-ui/pull/474) codified the approved admin interaction rules from the Externa UI audit. Externa still had hand-rolled drawer footers, Connected apps tabs without URL links, flash toasts deduped by text, and permanent-delete dialogs missing typed confirmation for several bulk and single-record flows.

## Decision

Adopt the shared compositions on Externa for this slice:

- Drawer create/edit footers for Users, Groups and Collections use `FormFooterActions` with verb + object submit labels and a required-fields hint plus ` *` markers; create Roles expose `aria-required` on the combobox.
- Connected apps personal/admin tabs are URL-backed links (`?tab=clients` exact); Space and Enter activate the Link-backed tabs.
- Redirect flash is bridged into Inertia’s one-shot `flash` channel and announced from each `router.on('flash')` delivery, so identical copy still toasts twice and history restore cannot replay a spent delivery; routine AI tool settings saves keep only the inline Saved signal.
- Permanent deletion asks for the record name (single) or a localized phrase with the submitted ID count (bulk) / unfiltered trash total (empty trash). Actionable failures stay inside the open confirmation for retry or cancel; dismissal is ignored while the request is pending.
- Typed confirmation for this rollout is a UI safeguard. Server recheck of the typed phrase is deferred (same scope as Instituta’s Phase 2 UI rules PR).

Sibling work already covered elsewhere (row navigation, slug helpers, themed outline actions, API key permissions / date picker) stays out of this change.

## Alternatives considered

- Keep text-based flash dedupe: identical success messages from separate redirects stay silent.
- Concatenate selected record names for bulk typed confirmation: brittle for large selections and rejected by ADR 0021.
- Hand-rolled Cancel/Save button rows: duplicates the shared footer accessibility and pending behaviour.
- Wire server confirmation of the typed phrase in the same PR: expands every bulk/force request contract; tracked as follow-up after the UI gate.

## Consequences

Operators get consistent confirmations and shareable Connected apps tab URLs. Further list-page FilterBar / DataTable migrations remain follow-up. No permission behaviour changes. Server-side typed-confirmation recheck remains outstanding.

## Links

- [Externa Core #989](https://github.com/qiick-io/externa-core/pull/989)
- [App UI #474](https://github.com/qiick-io/app-ui/pull/474)
- [App UI ADR 0021](https://github.com/qiick-io/app-ui/blob/develop/docs/adr/0021-align-admin-ui-interactions.md)
- Team Leader item Phase 2 UI rules (Externa)
