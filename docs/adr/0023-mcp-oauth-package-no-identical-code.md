# 0023 MCP OAuth Package and No Identical Code Across Products

## Status
Accepted

## Context
0016 MCP OAuth Stays Laravel-native made every product the OAuth authorization server of its own `/mcp`. It said shared code would be extracted to a package "only when a second product needs it". externa-core #815 and #816 implement the pattern, and independent reviews found and closed several security problems: host block bypassed by Unicode spellings, concurrent reuse of a refresh token, re-consent leaving stale tokens usable. Copying that code would create the drift the fleet is trying to remove. Luca: "Se ci serve per standardizzare facciamo anche quel pacchetto e togliamoci il pensiero. Meno codice copiato identico c'è fra i progetti meglio è."

## Decision
- **Every product ships the same MCP OAuth core**, installed but **off by default**; an admin switches it on. API keys stay on as today. Off by default because with OAuth on, dynamic client registration is a public endpoint, and Passport keys must exist.
- **New package `qiick/laravel-mcp-oauth`** holds the shared code:
  - Consent
  - Governed dynamic client registration
  - Redirect URI rules (ASCII hosts, exact match, loopback)
  - Host blocking
  - Refresh-token family revocation with atomic reuse detection
  - RFC 6750 errors
  - Fail-closed Passport keys
  - Admin pages' backend
  It builds on Passport and `laravel/mcp` as Laravel ships them (0016). Products keep their own entitlement model: the package maps `mcp:use` to a product grant through a contract.
- **Order**:
  1. Merge externa-core #815 and #816
  2. Design the package, reviewed by Cursor and OpenCode
  3. Extract it
  4. Adopt it in every product with `/mcp`, externa-core included
- **Code that would be identical across products goes into a qiick package**, not into copies. This supersedes the "extract only when a second product needs it" wording for the whole fleet. A recipe in the `app-ui` standards pack is still the right tool for configuration and conventions that are not runtime code.

## Alternatives Considered
- Extract only when second product needs it: rejected as it would create drift before extraction
- Copy code with manual sync: rejected as it doesn't scale

## Consequences
- Single source of truth for MCP OAuth security fixes
- All products benefit from security fixes immediately
- Package extracted after externa-core proves the pattern
- Standards pack recipes handle configuration/conventions

## Links
- Refines: 0016 MCP OAuth Stays Laravel-native
- Refines: 0015 Fleet Contracts
- Follows: 0013 Shared Packages for API Keys and Outbound HTTP
- Part of: Knowledge Base