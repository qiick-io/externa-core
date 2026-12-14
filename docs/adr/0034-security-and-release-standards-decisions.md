# 0034 Security and Release Standards Decisions

## Status
Accepted

## Context
Luca's answers to the "needs Luca decision" questions in the 2026-12-10 gap audits.

## Decision
- **Signaculum and laravel-mcp-oauth access tokens adopt RFC 9068** (JWT profile for access tokens) before the packages' RC. Tokens carry header `typ: at+jwt` and claims `iss`, `aud` (the resource), a public `sub`, `client_id` and `scope`. Resource servers check `typ`, `iss` and `aud`.
- **Passwords follow NIST SP 800-63B-4** in every product: minimum 15 characters by default, no composition rules, a local blocklist on by default, and the HIBP k-anonymity check opt-in.
- **Client ID Metadata Documents are on by default in laravel-mcp-oauth 1.0.**
- **Externa webhooks move to Standard Webhooks in two steps**: next minor sends Standard Webhooks headers next to legacy ones; following minor removes `X-Externa-Signature`.
- **EU CRA classification basis (current)**: Luca publishes qiick releases as a natural person. Nothing is monetized in the EU for now. Luca reports to ENISA if ever needed; no deputy yet.
- **OpenVEX is the default VEX format**. CSAF is produced only on a downstream request.
- Step-up confirmation lifetime resolved on 2026-12-13 at five minutes (0035).

## Consequences
- JWT access tokens standardized across packages
- Strong password policy aligned with NIST
- CIMD enabled by default for MCP OAuth
- Externa webhook migration path with clear deprecation
- CRA compliance baseline established
- VEX format standardized

## Links
- Answers: Security and Identity Standards Gap Audit 2026-12-10
- Answers: Fleet General Standards Gap Audit 2026-12-10
- Related: Standards Register
- Related: 0033 Step-up Confirmation Standard