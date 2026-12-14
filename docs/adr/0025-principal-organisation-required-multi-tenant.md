# 0025 Principal Organisation Is Required in Multi-Tenant Products

## Status
Accepted

## Context
0011 Fleet Core Schema defines `principals.organisation_id` as nullable, so a principal could live at instance level, outside every organisation. The review of `instituta-core` #386 found that Instituta makes the column NOT NULL. Every principal there, human or service, belongs to one organisation. The instance super-admin does not need an instance-level principal: it is resolved outside the organisations (0014). Loosening NOT NULL to nullable later is additive and loses no data, while tightening nullable to NOT NULL needs a data clean-up.

## Decision
- **In a product with organisations, `principals.organisation_id` is NOT NULL.** Every principal and every API key it owns belongs to exactly one organisation, and isolation between organisations has no instance-level exception. This becomes the fleet standard and refines 0011.
- **An instance-level principal needs its own decision note.** An example is a service account that works across all organisations. Making the column nullable is the additive change for that case.
- `instituta-core` already follows this rule.
- Whether `signaculum-core`'s principals already carry an organisation is not verified yet. Its conformance run will show it, and it adopts this rule before 1.0.
- `externa-core` and `excubia-app` have no organisations today, so the rule does not apply yet: their principals carry no organisation. When either product adds organisations, it adds `principals.organisation_id` as NOT NULL from the start, together with Spatie teams, as 0011 requires.
- Conformance check C2 asserts NOT NULL on `principals.organisation_id` in products with `hasOrganisations: true`. The app-ui suite is changed to match, and Instituta's C2 divergence is removed once it does.

## Alternatives Considered
- Keep nullable for future instance-level principals: rejected as tightening later needs data clean-up; additive nullable is easier
- Separate table for instance principals: rejected as it complicates the model

## Consequences
- Clear fleet standard: multi-tenant products require organisation on every principal
- Instance-level principals are explicit exceptions with their own decision notes
- Conformance check enforces the rule

## Links
- Refines: 0011 Fleet Core Schema
- Follows: 0014 Core Hardening
- Part of: Knowledge Base