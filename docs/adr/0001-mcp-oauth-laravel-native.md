# 0001 MCP OAuth stays Laravel-native

## Status

Accepted

## Date

2026-11-20

## Context

Remote MCP clients expect OAuth 2.1 with PKCE, protected-resource metadata and usually dynamic client registration. Externa already authenticates machine clients with API keys. The open design question was whether each product should be its own authorization server (Passport + `laravel/mcp`) or whether a central identity product should issue MCP tokens for every app.

## Decision

Externa is the OAuth authorization server for its own `/mcp` endpoint. It uses Laravel Passport and `laravel/mcp` as shipped (`Mcp::oauthRoutes()`, `mcp:use` scope), with a consent view that narrows the grant to the same entitlements API keys use. PKCE S256 only; device and client-credentials grants stay off. Dynamic client registration stays open but governed (rate limits, exact redirect URIs, admin block list, consent every time). Missing Passport keys fail closed. A separate central MCP authorization server is not part of the plan.

## Alternatives considered

- Central MCP authorization server in another product: rejected so a single-product install does not depend on a second service, and so two token paths do not have to be maintained.
- Closing dynamic client registration: rejected because major connectors rely on it; governance replaces a hard close.

## Consequences

OAuth grants and API keys share one authorizer. Install and upgrade must provision Passport keys; OAuth cannot be enabled without them. Shared package extraction happens only when a second product needs the same code.

## Links

- [laravel/mcp](https://github.com/laravel/mcp)
- Related fleet notes: [qiick-io/app-ui `docs/adr/`](https://github.com/qiick-io/app-ui/tree/develop/docs/adr)
