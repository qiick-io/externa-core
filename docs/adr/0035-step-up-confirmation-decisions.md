# 0035 Step-up Confirmation Decisions

## Status
Accepted

## Context
Decided by Luca on 2026-12-13 for Team Leader item 184. Alternatives and trade-offs from the red-team review. Implementation specified in Fleet Step-up Confirmation Design.

## Decision

### Dangerous Account Actions
- Passkey holders confirm passkey removal, email changes and account deletion with a user-verified passkey, password plus TOTP, or a fresh linked-provider sign-in that meets the stronger assurance rule.
- **Alternative rejected**: Password-only fallback for passkey holders. Also rejected: making a passkey the sole choice when user can supply password plus TOTP.
- Reference: NIST SP 800-63B-4 §§2.2.3 and 5.2; WebAuthn Level 3 §§5.8.6 and 7.2.

### SSO-only Users
- An SSO-only user confirms by signing in again at the linked identity provider, subject to the action's assurance requirement.
- **Alternative rejected**: Requiring a local passkey when the linked provider meets the assurance requirement. An empty method list or a previous SSO session cannot confirm the action.
- Reference: OIDC Core §§2, 3.1.2.1, 3.1.3.7; NIST SP 800-63B-4 §5.2.

### Accounts with Linked SSO and Local Factors
- A fresh sign-in at a linked identity provider can confirm dangerous actions only when the validated ID token asserts MFA or an accepted key-based or OTP method. Accept case-sensitive `amr` values `mfa`, `hwk`, `swk` or `otp`, or an `acr` that exactly matches the agreed MFA level for that issuer.
- Weaker linked-provider sign-in has password-level assurance. It can confirm recent actions and first-factor enrollment where eligible.
- TOTP alone remains eligible only for non-dangerous actions.
- When no eligible method is available, show the available enrollment or recovery path.
- Reference: OIDC Core §2; RFC 8176 §2.

### Lost Passkey
- A saved recovery code works once as step-up to enroll a replacement for a lost passkey, including on an account with linked SSO. Apply the same lost-passkey eligibility and single-use rules to linked and local accounts.
- **Alternative rejected**: Email or staff approval as confirmation; reusing recovery at sign-in to approve subsequent sensitive actions.
- Reference: NIST SP 800-63B-4 §4.2.1.1; WebAuthn Level 3 §7.1.

### Instituta Authoritative Trust
- A human types the source name when increasing trust to Authoritative in editing or onboarding, including when an MCP caller requested the increase.
- **Alternative rejected**: Replacing the typed name with identity confirmation alone and applying an MCP request immediately.
- Reference: NIST SP 800-63B-4 §3.2.8; Instituta source trust contract.

### Staff Impersonation
- Staff can never initiate, confirm or execute sensitive actions while impersonating.
- **Alternative rejected**: Allowing step-up with the impersonator's own factor and recording the staff ID as the only additional control.
- Reference: NIST SP 800-63B-4 §§5.1 and 5.2.

### Five-minute Freshness
- Step-up is fresh for five minutes after verification. Both protected settings pages and their action routes check freshness.
- **Alternative rejected**: Retaining Laravel's three-hour default for these checks and relying on page-entry confirmation for later action submissions.
- Reference: NIST SP 800-63B-4 §§2.2.3 and 5.2.

### Password-only Email Change and Account Deletion
- An account whose only method is a usable password can change its email or delete the account with a fresh, single-use password confirmation bound to that action. The strong-method requirement applies to those actions once the account has an enrolled passkey or confirmed TOTP.

## Consequences
- Clear eligibility rules for each user type and action class
- Five-minute freshness window limits stolen session risk
- Recovery code path for lost passkey
- Typed source name for Instituta Authoritative trust
- Staff impersonation prohibited for sensitive actions

## Links
- Refines: 0033 Step-up Confirmation Standard
- Answers: 0034 Security and Release Standards Decisions
- Related: 0030 Instituta AI-first Source Management over MCP
- Implemented by: Fleet Step-up Confirmation Design