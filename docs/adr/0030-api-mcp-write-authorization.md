# 0030 API and MCP Write Authorization

## Status
Accepted

## Context
The November decision kept AI tools read-only by default with writes behind a kill switch. Luca: an AI that can only read is practically useless for real work, such as creating collections and fields in Externa, or resolving and assigning exceptions in Excubia. qiick products are meant to be AI-first.

## Decision
- **API and MCP write access is decided by the key's resource write permission and its creator's role.** Retire global env write switches. Excubia removes its AI and MCP write switches during the resource-scope rollout.
- The app-ui resource-scope contract uses the same resource and action for REST and MCP. Tools check effective access at discovery and invocation.
- This supersedes the global write-switch portion of the November decision. Endpoint availability and per-operation requirements (human approval, audit, proposal self-acceptance prevention) remain separate.

## Alternatives Considered
- Keep global write switches: rejected as they don't align with resource-scoped permissions
- Per-tool approval: retained as separate from authorization

## Consequences
- Write authorization unified with existing resource-scope model
- Global env switches removed
- MCP and REST use same permission vocabulary

## Links
- Supersedes: 0022 AI Write Tools on by Default (global write switch portion)
- Related: Fleet Environment Variable Inventory