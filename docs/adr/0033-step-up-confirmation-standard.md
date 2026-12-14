# 0033 Step-up Confirmation Standard

## Status
Accepted

## Context
Every product needs a shared "confirm it's you" modal and confirmation flow. Laravel's default `password.confirm` only asks for the password.

## Decision
- Every product uses one shared "confirm it's you" modal and confirmation flow. The Fleet Step-up Confirmation Design supersedes the original single-endpoint plan with separate begin and verify endpoints.
- The methods cascade: passkey, then authenticator (TOTP) code, then password, with a "use another method" option. The unrestricted fallback is superseded by action-specific eligibility in the 2026-12-13 decisions (0035).
- Step-up is used for sensitive actions and for protected settings areas.
- Step-up fields live only in the confirmation modal (app-ui UI rule 17, see 0031).
- Confirmation lifetime: resolved on 2026-12-13 at five minutes (0035).

## Alternatives Considered
- Password-only confirmation: rejected as insufficient for sensitive actions
- Single endpoint: rejected in favor of begin/verify separation

## Consequences
- Unified step-up UX across all qiick products
- Passkey-first method cascade
- Modal-only fields prevent leakage in page markup

## Links
- Related: 0031 App UI Standards Adopted
- Related: 0035 Step-up Confirmation Decisions
- Related: 0030 Instituta AI-first Source Management over MCP
- Refined by: 0035 Step-up Confirmation Decisions