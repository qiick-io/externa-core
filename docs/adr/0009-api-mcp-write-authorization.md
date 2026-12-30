# 0009 API and MCP write authorization by resource scope

## Status

Accepted

## Date

2026-12-05

## Context

Global environment switches that enabled or disabled API or MCP writes sat beside per-key resource scopes. That duplicated policy and made effective access hard to explain: a key could look writable while a switch refused the call, or the reverse.

## Decision

API and MCP write access is decided by the key's resource write permission and the creator's role. Retire global write switches. REST and MCP use the same resource and action vocabulary; tools check effective access at discovery and at invocation. Separate controls such as human approval for dangerous operations remain their own requirements.

## Alternatives considered

- Keep global write switches as a second gate: rejected; two sources of truth for the same decision.
- Different scope languages for REST and MCP: rejected; that rebuilt the divergence the shared vocabulary closed.

## Consequences

Operators reason about one permission model. Feature flags that only muted writes go away. Approval, audit and similar gates stay explicit where a write is dangerous.

## Links

- Resource-scope contract: [app-ui `docs/api-keys.md`](https://github.com/qiick-io/app-ui/blob/develop/docs/api-keys.md#permission-vocabulary)
