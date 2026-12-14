# 0005 qiick Auth Contract (Local Users and Optional SSO)

## Status
Accepted

## Context
Every qiick app works on its own with local accounts, and SSO is optional. Someone who self-hosts several qiick apps should log in to all of them with one account, without one password per app. The same person can have completely different roles in each app. Future qiick products will be built on the architecture of the current core apps, including login, so the contract has to be fixed now.

## Decision
Every qiick app implements the same auth contract:
1. **Any standard OIDC provider** — apps speak plain OIDC, no dependency on Signaculum specifically
2. **Identity is central, authorization is local** — provider only says who the user is (`sub`, verified email, name); roles and permissions live in each app's database per app; no global `role` claim
3. **Same user model** — `email` unique with `email_verified_at`; `password` nullable; `oidc_sub` nullable and unique; `is_active` exists
4. **Three login modes** — local only (default), local plus SSO, SSO only (with break-glass path via `create-user` Artisan command and `.env` flag)
5. **Account linking** — match by `sub` then verified email; refuse if email belongs to user linked to different `sub`; local users can link/unlink SSO from security settings (unlink only if password exists)
6. **Provisioning** — JIT creation off by default; when on, uses app's allowed domains and default role; optional mapping from provider groups to local roles per app
7. **2FA and logout** — with SSO, MFA belongs to provider; app's "2FA required" applies to local only; logout ends app session, can optionally end provider session (RP-initiated); back-channel logout later
8. **Identical surface in every app** — same `oidc_*` setting keys, routes, `OIDC_*` env names, labels and screens
9. **Shared package** — until Signaculum exists, excubia-app copies OIDC client code from externa-core; when Signaculum is built, code is extracted into `qiick/signaculum-client` and both adopt it

## Alternatives Considered
- Each app implements its own auth: rejected as it creates drift and future products would inherit inconsistencies
- Global role claim: rejected as apps must have independent authorization

## Consequences
- Consistent auth experience across all qiick apps
- Shared package eliminates copy-paste drift
- Externa-core already covers most of the contract; missing: SSO-only mode with break-glass, link/unlink in settings, RP-initiated logout

## Links
- Refines: qiick Overview (optional SSO alongside local auth)
- Related: 2026-10-22 qiick Cloud Architecture
- Related: 0004 Excubia Core and App Split
- Superseded by: 0019 One OIDC Client for Every Product (for package extraction)
- Amends: qiick Fleet Matrix (temporary OIDC copy until Signaculum)