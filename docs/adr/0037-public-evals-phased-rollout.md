# 0037 Public Evals Phased Rollout

## Status
Accepted

## Context
Public evals infrastructure needs to be de-risked before full rollout.

## Decision
Public evals run in three phases:
- **Phase 1**: Deterministic evals on Instituta via MCP in public CI.
- **Phase 2**: LLM judge evals using local models only (no paid API keys).
- **Phase 3**: Publish results.
- Externa evals are deferred to a later phase after Instituta is stable.

## Reason
This phased approach de-risks the eval infrastructure. Phase 1 validates the CI pipeline and MCP integration with fast, deterministic checks. Phase 2 adds semantic quality gates without external dependencies or costs. Phase 3 makes results visible. Externa is separated because its domain is broader and its eval criteria are still being defined.

## Consequences
- CI pipeline and MCP integration validated first
- No paid API keys required for evals
- Externa evals deferred until Instituta stable and criteria defined
- Tracked in qiick-io/instituta-core #658

## Links
- Related: 0030 Instituta is the Shared Brain for All Agents
- Related: 0030 Instituta AI-first Source Management over MCP