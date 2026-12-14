# 0020 Authorization Package qiick/laravel-access

## Status
Accepted

## Context
0015 Fleet Contracts decided "no authorization package now". Effective permissions, super-admin and teams were to be pinned by conformance checks, and a package extracted only if two products could not keep those checks green without copying code. A read-only audit on 2026-11-22 found that condition met: the effective-permission resolver exists in four copies; `Gate::before` differs in every product; conformance checks did not catch a reported super-admin bypass for API actors. Luca: "the standard matters more than the number of packages."

## Decision
- **New package `qiick/laravel-access`** holds the authorization core every product shares. Supersedes the "No authorization package now" point of 0015.
- **Minimum content**:
  - One `Gate::before` for every product: instance super-admin passes, but **never for API actors**. An API key or OAuth grant gets only its scopes intersected with the owner's current permissions.
  - The effective-permission resolver: roles plus groups, with soft-deleted groups excluded.
  - Enforced two-factor authentication.
  - Interfaces for the domain hooks.
- **Builds on Spatie Permission, Laravel Policies and Gates**, with no permission system of its own.
- **Never a product-specific condition inside the package**. Domain differences stay in products and plug in through interfaces (e.g., `KeyAuthorizer` in `qiick/laravel-api-keys`). Examples: Signaculum's per-organisation roles; Instituta's grants and perimeters; externa's collection ACLs.
- **The activity log is evaluated in the design but kept separate from authorization**.
- **Externa-core is the only released product, so it must move to the package without data loss**. Design includes: migration path for key's own role, collection ACLs and keys with no owner; reversible migrations tested on realistic dump on all four engines; compatibility period following externa's policy.
- **Order**:
  1. Fix confirmed super-admin key bypass in affected products at once, without waiting for the package
  2. Adoption of `qiick/laravel-outbound` continues in parallel
  3. `qiick/laravel-access` design runs in parallel, with review by Cursor and OpenCode, then PR in knowledge
  4. `qiick/laravel-api-keys` adopted after `qiick/laravel-access`, so the use-time check is wired once
  5. excubia-app adopts first; externa-core adopts last, with its migration path

## Alternatives Considered
- Keep conformance checks only: rejected as they didn't catch the super-admin bypass
- Product-specific conditions in package: rejected as it defeats the purpose of a shared package

## Consequences
- Single source of truth for authorization logic
- Domain differences handled via interfaces
- Externa migration path defined for zero-data-loss adoption

## Links
- Supersedes part of: 0015 Fleet Contracts
- Follows: 0022 MCP OAuth Package and No Identical Code Across Products
- Follows: 0014 Core Hardening
- Part of: Knowledge Base