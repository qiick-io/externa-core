> **Managed file.** Generated from qiick-io/app-ui standards. Do not edit in product repos; change `standards/` in app-ui and run the sync from your pinned app-ui ref.

# Identity and token standards

- **F58 OAuth 2.0 Security BCP (RFC 9700)** (decision 2026-12-10): OAuth servers and clients follow RFC 9700 (PKCE S256 with downgrade check, multi-issuer mix-up defence, exact redirect match, public-client refresh rotation, independent sender-constrained access-token recommendation, no bearer tokens in URI query).
- **F59 JWT BCP (RFC 8725)** (decision 2026-12-10): JWT issuers and verifiers follow RFC 8725 (reject `alg: none` on signed profiles, issuer-bound keys, mutually exclusive validation per JWT kind; distinct keys and explicit `typ` are options, not both mandatory).
- **F60 MCP authorization** (decision 2026-12-10): MCP servers, resources and clients follow the 2026-07-28 MCP authorization spec (including client issuer recording and authorization-response validation); CIMD on by default in `laravel-mcp-oauth` 1.0.
- **F61 OIDC RP-Initiated and Back-Channel Logout** (decision 2026-12-10): OP and RP implement RP-Initiated and Back-Channel Logout (confirmation when the hint is missing or mismatched; back-channel retry only on recoverable failures; optional front-channel per its own spec and F47).

Which of these rules CI checks, and from when, is in the [data and operations rules](operations.md#where-each-rule-is).

## F58 OAuth 2.0 Security BCP (RFC 9700)

**Rule.** Every OAuth 2.0 authorization server and confidential or public client in the fleet follows [RFC 9700](https://www.rfc-editor.org/rfc/rfc9700.html) (OAuth 2.0 Security Best Current Practice), approved for the fleet on 2026-12-10:

- **PKCE:** S256 for all authorization-code clients; `plain` is refused. Authorization servers enforce the [§2.1.1](https://www.rfc-editor.org/rfc/rfc9700.html#section-2.1.1) downgrade check (refuse a `code_verifier` when no challenge was registered for the code).
- **Mix-up defence:** clients that can use more than one authorization server protect against issuer mix-up ([§2.1](https://www.rfc-editor.org/rfc/rfc9700.html#section-2.1)), for example with [RFC 9207](https://www.rfc-editor.org/rfc/rfc9207.html) `iss` in the authorization response and matching discovery.
- **Grants:** the implicit grant stays off (fleet choice). The resource-owner password grant stays off for OAuth clients; first-party password sign-in and F52 password policy are unchanged.
- **Redirect URIs:** exact string match (loopback port variation only where RFC 8252 allows it).
- **Refresh tokens (public clients):** rotate on use with reuse detection that revokes the family ([§2.2.2](https://www.rfc-editor.org/rfc/rfc9700.html#section-2.2.2)).
- **Access tokens:** [§2.2.1](https://www.rfc-editor.org/rfc/rfc9700.html#section-2.2.1) recommends sender-constrained access tokens (DPoP or mTLS). That recommendation is independent of refresh-token rotation; the fleet may adopt it later without treating rotation as a substitute.
- **Lifetimes:** short access tokens; refresh tokens and authorization codes stay within the bounds the issuer documents.
- **CSRF:** clients send `state` (and OpenID clients `nonce`) with single-use, time-bounded storage.
- **Bearer tokens:** send in the `Authorization` request header. Do not put access tokens in URI query strings ([§4.3.2](https://www.rfc-editor.org/rfc/rfc9700.html#section-4.3.2)). OpenID Connect UserInfo may still accept a form-body token where [OIDC Core §5.3.1](https://openid.net/specs/openid-connect-core-1_0.html#UserInfoRequest) allows it.

**Why.** The 2026-12-10 security audit pinned RFC 9700 as the fleet OAuth baseline. Most issuers already matched it; the rule stops a future grant, redirect or multi-issuer client change from shipping without the BCP.

**Checked by.** Package and product security checklists (F12) and their red-first tests; review of authorization and token endpoints. No fleet-wide static conventions check yet: the controls live in package and product code that a source scan cannot name safely across repos.

**Exceptions.** A protocol surface that must diverge documents the RFC section and the compensating control in its F12 checklist.

## F59 JWT BCP (RFC 8725)

**Rule.** Every JWT issuer and verifier in the fleet follows [RFC 8725](https://www.rfc-editor.org/rfc/rfc8725.html) (JSON Web Token Best Current Practice), approved for the fleet on 2026-12-10:

- **Algorithms:** an explicit allowlist. For signed-token profiles, reject `alg: none` regardless of key configuration ([§3.2](https://www.rfc-editor.org/rfc/rfc8725.html#section-3.2)). Refuse `HS*` when the trusted key is asymmetric.
- **Keys:** bind verification to issuer-trusted keys. Follow the profile's key distribution for `kid` and JWKS refresh (for example fetch/refetch from a trusted JWKS when that profile distributes keys that way) ([§3.8](https://www.rfc-editor.org/rfc/rfc8725.html#section-3.8)).
- **Claims:** validate `iss`, `aud`, `exp`, and `nbf` / `iat` when the profile requires them; refuse untrusted audiences.
- **Cross-JWT confusion:** when one issuer mints more than one JWT kind, validation rules for each kind must be mutually exclusive ([§3.12](https://www.rfc-editor.org/rfc/rfc8725.html#section-3.12)). Distinct signing keys and explicit `typ` values are two ways to achieve that; either or both may be used. Explicit types are recommended for new JWT uses ([§3.11](https://www.rfc-editor.org/rfc/rfc8725.html#section-3.11)). OIDC ID tokens may omit `typ` or use a generic value when the relying party applies the OIDC Core profile checks; do not require distinct keys solely because ID and logout tokens share an issuer signing key.
- **RFC 9068 access tokens:** issuers default to `typ` `at+jwt` (or the equivalent `application/at+jwt` media type spelling on the wire). Verifiers accept either spelling and still check `iss`, `aud`, `exp`, `iat`, `jti` and the signature ([RFC 9068 §§2 and 4](https://www.rfc-editor.org/rfc/rfc9068.html#section-2)).

**Why.** The 2026-12-10 audit needed a JWT baseline that matches RFC 8725 without breaking existing OIDC ID-token and shared-signing-key deployments.

**Checked by.** F12 security checklists and named tests in the OIDC and OAuth packages; review of JWT validators. No fleet-wide static conventions check yet: typing and allowlists are package-specific.

**Exceptions.** A verifier that cannot yet require `typ` on tokens already in the wild documents the mutually exclusive profile checks it does enforce in its F12 row until the next breaking token version.

## F60 MCP authorization (revision 2026-07-28)

**Rule.** Every MCP OAuth authorization server, protected resource and MCP client in the fleet follows the [MCP authorization specification revision 2026-07-28](https://modelcontextprotocol.io/specification/2026-07-28/basic/authorization), approved for the fleet on 2026-12-10:

**Servers and resources**

- Protected Resource Metadata (RFC 9728). Fleet choice: include `resource_metadata` in `WWW-Authenticate` on both 401 and 403.
- Resource indicators (RFC 8707) on authorize and token requests; audience checked on every call; no token passthrough. Fleet choice: one audience per access token.
- PKCE S256, advertised in `code_challenge_methods_supported`.
- Authorization responses: servers **should** include RFC 9207 `iss` on success and error redirects and **must** advertise support when they send it.
- Scope challenges: 403 `insufficient_scope` with `scope` and `resource_metadata`.
- Bearer access tokens on protected resource requests use the `Authorization` request header.
- MCP and its OAuth server are **on by default** with secure defaults, and an administrator can turn them off in the UI (decision 2026-12-07). No environment variable turns them on.
- Open client registration answers 404 until the first administrator account exists.
- **Client ID Metadata Documents** are **on by default** in `laravel-mcp-oauth` 1.0 (decision 2026-12-10); fetches go through the outbound SSRF guard.
- Dynamic Client Registration (RFC 7591) may stay for compatibility but is deprecated in that MCP revision; document the deprecation where DCR is still exposed.

**Clients**

- Discover the authorization server through RFC 9728 Protected Resource Metadata. Support both RFC 8414 and OpenID Connect Discovery, validate the authorization-server metadata before use, and record its issuer.
- Validate `iss` on both success and error responses. Reject an absent `iss` if metadata advertises `authorization_response_iss_parameter_supported: true`. Compare any supplied `iss` exactly with the recorded issuer after form decoding. A mismatch requires rejecting the response before exchanging the code or acting on or displaying an error. Compare the strings without URL normalization.
- Send the canonical MCP resource URI as the RFC 8707 `resource` parameter on authorization and token requests. Send the bearer token in the `Authorization` header on every protected HTTP request.

**Access tokens (RFC 9068 highlights for Signaculum and `laravel-mcp-oauth` before RC):** `typ` `at+jwt` (or `application/at+jwt`), `iss`, `aud` (the resource), public `sub`, `client_id`, `scope`, plus mandatory `exp`, `iat`, `jti` and signature validation; resource servers check `typ`, `iss` and `aud`. Full profile: [RFC 9068 §§2 and 4](https://www.rfc-editor.org/rfc/rfc9068.html#section-2) and [ADR 0010](https://github.com/qiick-io/app-ui/blob/develop/docs/adr/0010-security-and-release-defaults.md).

**Why.** MCP connectors expect discovery metadata, audience-bound tokens and issuer-checked authorization responses. Leaving Client ID Metadata Documents off by default forced every product to opt in; the 2026-12-10 decision flips the default for 1.0.

**Checked by.** The `laravel-mcp-oauth` package tests and product MCP conformance; F12 rows for MCP OAuth properties. No additional conventions static check: the default lives in the package config and is verified there.

**Exceptions.** A product that still ships a local MCP OAuth stack until it adopts `laravel-mcp-oauth` keeps feature parity with this rule, including CIMD when it exposes dynamic client metadata.

## F61 OIDC RP-Initiated and Back-Channel Logout

**Rule.** Every OpenID Provider and relying party in the fleet implements [OpenID Connect RP-Initiated Logout 1.0](https://openid.net/specs/openid-connect-rpinitiated-1_0.html) and [OpenID Connect Back-Channel Logout 1.0](https://openid.net/specs/openid-connect-backchannel-1_0.html), approved for the fleet on 2026-12-10:

- **Provider (RP-Initiated §§2–3):** publish `end_session_endpoint`, match `post_logout_redirect_uri` exactly against the registered list, and return `state` when supplied. Verify that the OP issued any `id_token_hint` and that a supplied `client_id` matches the client for which the token was issued. The OP should accept an expired hint if the RP identified by `aud` or `sid` has a current or recent session at the OP. Obtain end-user confirmation when no hint is provided or the hint does not belong to the current OP session with the RP or the signed-in user. If the hint is absent, redirect only if the OP confirms the legitimacy of the registered target by other means.
- **Provider (Back-Channel §§2.4–2.7):** logout tokens carry `iss`, `aud`, `iat`, `exp`, `jti`, `events`, `sid` and/or `sub`, no `nonce`. Fleet policy: `typ: logout+jwt`. Retry only potentially recoverable failures and allow time for recovery before retransmitting. Log failures.
- **Relying party:** sends `id_token_hint`, `client_id`, `post_logout_redirect_uri` and `state`; checks `state` on return. Validates the logout token (§2.6), rejects replays (`jti`), and keeps revocations durable (fleet policy may be stricter than the minimum).
- **Front-channel logout** ([Front-Channel Logout 1.0 §§2–4](https://openid.net/specs/openid-connect-frontchannel-1_0.html)) remains optional behind an explicit config flag; iframe origins follow F47 when used.

**Why.** Session termination across the fleet's SSO products has to mean the same thing on every relying party. The 2026-12-10 audit treated these specs as the logout baseline next to RFC 9700 and RFC 8725.

**Checked by.** Signaculum and `laravel-oidc` tests (F12); review of discovery documents and logout routes. No fleet-wide static conventions check yet.

**Exceptions.** A relying party that only clears its own session and never federates logout documents that limit in its F12 checklist.
