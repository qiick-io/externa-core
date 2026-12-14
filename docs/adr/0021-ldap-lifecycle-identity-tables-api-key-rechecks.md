# 0021 LDAP Lifecycle, Identity Tables and API Key Re-checks

## Status
Accepted

## Context
Independent reviews of `signaculum-core` #225 and `externa-core` #815 raised three points for Luca's decision on 2026-11-22.

## Decision
- **An account linked to LDAP cannot delete itself in Signaculum**. The directory owns the lifecycle of those accounts: they are deleted or disabled in LDAP. Self-deletion is refused with a clear message, and LDAP sync never restores a soft-deleted user. Before this, the next sync brought a self-deleted user back as active, and relying parties received `user.deleted` followed by `user.updated`.
- **`signaculum-core` is exempt from conformance check C3**, the external identities table (`user_identities`) for SSO logins. Signaculum is the identity provider: its users are local, and `users.subject` is both the public id and the OIDC `sub`. This refines 0011.
- **Plain API keys are re-checked against their owner's current permissions on every call only from `externa-core` API v2**, with an upgrade note. In 1.x the use-time re-check applies only to OAuth grants, so 1.5 keys keep their behaviour. The other products, which are unreleased, may adopt the re-check for every key from the start.

## Alternatives Considered
- Allow LDAP self-deletion: rejected as it causes sync issues and relying party confusion
- Require `user_identities` for Signaculum: rejected as Signaculum is the IdP, not a client
- Re-check all API keys in 1.x: rejected as it would change behaviour for existing keys

## Consequences
- LDAP account lifecycle managed by directory only
- Signaculum exempt from SSO identity table conformance
- Externa API v2 gets stricter key validation; unreleased products can adopt from start

## Links
- Refines: 0011 Fleet Core Schema
- Follows: 0016 MCP OAuth Stays Laravel-native
- Follows: 0014 Core Hardening
- Part of: Knowledge Base