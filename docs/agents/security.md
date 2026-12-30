> **Managed file.** Generated from qiick-io/app-ui standards. Do not edit in product repos; change `standards/` in app-ui and run the sync from your pinned app-ui ref.

# Security rules

- **F19 Security policy:** every repo has a `SECURITY.md` (supported versions, how to report, response time) and GitHub private vulnerability reporting switched on, because the policy sends reporters there.
- **F56 HSTS:** every product sends `Strict-Transport-Security: max-age=31536000` in production over HTTPS, without `includeSubDomains` and without `preload` (decision 2026-12-15). Prefer the app header by default; a host-level header is acceptable when the app one is off, never both with different values.
- **F31 Security discovery:** every deployed product and the three marketing sites serve an RFC 9116 `/.well-known/security.txt` with a private reporting contact, an expiry within a year, `Preferred-Languages: en, it`, and a policy link.
- **F34 ASVS 5.0 L2:** every product uses `docs/asvs.md` as its security checklist. Record a status and evidence for every OWASP ASVS 5.0.0 Level 1 and Level 2 requirement, including why an item does not apply and which qiick package owns any inherited control.
- **F41 CVE for every advisory:** a published security advisory carries a CVE ID, assigned under the CVE counting rules by GitHub (a CNA) or the relevant CNA before the advisory is published; `SECURITY.md` says so, and the security-release procedure below has the step.
- **F42 OWASP API Top 10 and CWE Top 25:** every product keeps `docs/security-traceability.md`, one row per OWASP API Security Top 10 2023 risk and per 2025 CWE Top 25 weakness, with a status and the test or control that covers it.
- **F47 Third-party browser origins:** products self-host browser dependencies, including fonts, bundled libraries and Reverb. Each product commits `standards/third-party-origins.json` with a reason for every third-party origin the browser needs. Standards drift checks browser sources and CSP, and the same check runs on production CSS and JavaScript after the build.

Which of these rules CI checks, and from when, is in the [data and operations rules](operations.md#where-each-rule-is).

## F19 Security policy and private reporting

**Rule.** Every repo has `SECURITY.md` at its root (or in `.github/`) with three sections: **Supported versions** (which versions get security fixes), **Reporting a vulnerability** (GitHub private vulnerability reporting on the repo's Security tab, never a public issue; acknowledgement within 72 hours) and what the repo treats as critical. "Private vulnerability reporting" is on in the repo's settings. A fix ships as a patch release with a `Security` entry in the CHANGELOG and a GitHub security advisory; a finding that spans packages is coordinated in each repo's advisory. A repo without one starts from `standards/templates/SECURITY.md`.

**Why.** On 2026-11-25, 16 of the 19 repos had a `SECURITY.md` and almost all of them told reporters to use private vulnerability reporting, but it was switched on in three (excubia-app, externa-core, excubia-core): a reporter who followed the policy found no button and had only a public issue left. app-ui, externa-bruno and two starters had no policy at all.

**Checked by.** F19 in the conventions check: `SECURITY.md` exists and has the supported versions and reporting sections. `scripts/check-repo-settings.mjs`: private vulnerability reporting is enabled (`gh api repos/<repo>/private-vulnerability-reporting`).

**Exceptions.** A private repo (foruli-core) cannot receive outside reports; its policy names the maintainer as the only channel, and the setting check skips it.

## F56 HTTP Strict Transport Security

**Rule.** Every product answers production HTTPS with exactly:

```http
Strict-Transport-Security: max-age=31536000
```

One year (`31536000` seconds). No `includeSubDomains`. No `preload`. Set the header in the app by default so any host that terminates TLS in front of the app still gets HSTS (products on `qiick/laravel-http-basics` use `config/http-basics.php` → `security.hsts.max_age_seconds`; products with their own `SetSecurityHeadersMiddleware` send the same value on secure requests). A host-level header (Laravel Cloud response headers, the reverse proxy, Cloudflare) is acceptable when the app header is off (`max_age_seconds` `0`, or the middleware never sets HSTS). Never send the header from both layers with different values. `preload` is a one-way choice for the whole domain: only the maintainer decides it.

Send HSTS only on requests the app (or host) treats as HTTPS. Behind a TLS proxy that means trusted proxies (`TRUSTED_PROXIES`, or the platform's built-in trust such as Laravel Cloud). Document the chosen layer in `docs/runbooks/deploy.md` when the product relies on the host instead of the app.

**Why.** Excubia already sends one-year HSTS from the app (merged in excubia-app #742). Instituta production reached the same value through a Laravel Cloud response header because its config left HSTS to the proxy. The old standards pack said HSTS belonged only on the reverse proxy, so self-hosted and app-only installs could ship without it. Luca approved one year without preload on 2026-12-15 ([ADR](https://github.com/qiick-io/app-ui/blob/develop/docs/adr/0001-hsts-one-year-without-preload.md)).

**Checked by.** Review and the product's security-header feature test: on an HTTPS request the response carries `Strict-Transport-Security: max-age=31536000` when the app owns the header, or the deploy runbook names the host-level setting when the app leaves it off. ASVS rows that cover HSTS cite this rule. No static conventions check yet: host-level compliance is not visible in the git tree.

**Exceptions.** Local and non-TLS installs send no HSTS. A product that must use a different max-age or directives writes a `conventions.divergences` entry for F56 with reason, decision and `review_by`. Adding `preload` or `includeSubDomains` needs an explicit maintainer decision, not a divergence alone.

## F31 Security discovery

Serve `/.well-known/security.txt` over HTTPS with `Content-Type: text/plain; charset=utf-8`. Keep it in the deployment's public files, reachable before authentication, locale redirects and catch-all routes. Public repositories use the repository's `https://github.com/qiick-io/<repo>/security/advisories/new` for `Contact` and an HTTPS link to its `SECURITY.md` for `Policy`. Use a UTC RFC 3339 timestamp for `Expires`, at most 365 days out, and renew it as a source change. Set `Preferred-Languages: en, it`. See [RFC 9116](https://www.rfc-editor.org/rfc/rfc9116.html).

The three sites with private source repositories, `qiick-website`, `qiick-docs`, and `lucagiardi-website`, use the public app-ui repository's private reporting form and the Websites section of its `SECURITY.md`.

TODO: Add a `security@` mailbox as a second `Contact` once the maintainer sets it up.

**Checked by.** `fleet-security-check.yml` validates the source file and policy, fails on expired or invalid dates, and emits a warning when 30 days or less remain. Run it on pull requests and weekly. Verify the deployed URL by requesting it anonymously and checking for status 200, the UTF-8 content type and the reporting contact. GitHub's [private reporting form](https://docs.github.com/en/code-security/how-tos/report-and-fix-vulnerabilities/configure-vulnerability-reporting/configure-for-a-repository) needs the maintainer to enable it on the public repository.

## F34 ASVS 5.0 L2

**Rule.** Use [OWASP ASVS 5.0.0](https://asvs.owasp.org/downloads/) Level 2 as the single product security checklist. Start from the [ASVS register template](https://github.com/qiick-io/app-ui/blob/develop/standards/templates/asvs.md) and keep one row per Level 1 and Level 2 requirement with its versioned OWASP ID. Keep an out-of-scope row with the reason it does not apply. Review affected rows when a surface, runtime setting, dependency or supporting test changes.

Record **Met** when evidence covers the entire requirement, **Partial** when evidence covers part of it, **Not applicable** when the relevant feature or architecture is out of scope, and **Gap** when the requirement lacks a substantiated control. Cite the test name, source file or deployment setting and describe what it proves or what remains to verify. Track each Gap with a GitHub issue titled `[asvs]` and link it in the row. Follow F19 for sensitive details and use a public issue only for safe remediation tracking. A filled register records the current assessment and can contain open gaps.

**Mapping F12.** Map the properties and covering tests in a package's `docs/security-checklist.md` to the corresponding ASVS requirement IDs. Confirm the installed version and that the product's runtime configuration and call sites use the tested path. Name the Composer package in the **Owner package** column and link to its versioned F12 row or named test, along with any product evidence. A package entry can support several ASVS rows, and a row can inherit evidence from multiple packages. Keep **Partial** if the inherited evidence covers only part of the product requirement.

**Checked by.** F34 (_app_) in standards drift checks for `docs/asvs.md`, complete and unique Level 1 and Level 2 IDs, a supported status and non-empty evidence in every row, and an issue reference in every Gap row. Use a GitHub issue URL or a local `#123` reference. Review verifies the issue prefix and whether the evidence and scope justify the status.

## F41 CVE for every security advisory

**Rule.** Every fix of a vulnerability follows this procedure, the qiick reading of ISO/IEC 29147 (disclosure) and ISO/IEC 30111 (handling):

1. **Acknowledge** the private report within 72 hours (F19) and agree a disclosure date with the reporter.
2. **Draft the advisory** on the repo's Security tab from the report: affected and patched versions, severity (CVSS 4.0), the CWE, credit to the reporter.
3. **Request a CVE** on the draft advisory (**Request CVE**): GitHub is a CVE Numbering Authority for public repositories. The [CNA counting rules](https://www.cve.org/ResourcesSupport/AllResources/CNARules/) decide how many IDs: one per independently fixable vulnerability, so a flaw in a shared package that several products inherit gets one CVE, listed as affecting each product in the advisory (GitHub supports several affected packages and an existing CVE ID). Coordinate with the CNA that owns an affected upstream component, and use another CNA (MITRE as CNA of last resort) for a private repository, where GitHub cannot assign one. The advisory is not published until the ID is assigned.
4. **Fix in the advisory's temporary private fork**, with a test that fails without the fix, then merge and release a patch on every supported line (F38) with a `Security` CHANGELOG entry naming the CVE.
5. **Publish the advisory** with the release, so the CVE, the GitHub Advisory Database and Dependabot alerts reach every operator; tell the reporter.
6. **Write down** the timeline (report, acknowledgement, fix, release, publication) in the advisory's description, and a severe or actively exploited issue in the incident log (F30).

`SECURITY.md` says that every published advisory carries a CVE ID.

**Why.** On 2026-11-29 the fleet had 11 advisories, all in externa-core, and none of the 6 published ones had a CVE ID. Without one, scanners that read the CVE list (Composer audit sources, distribution trackers, the operator's own tooling) never hear of the fix, and the CRA (F38) expects disclosed vulnerabilities to be identifiable.

**Checked by.** F41 in the conventions check: `SECURITY.md` mentions the CVE. `scripts/check-repo-settings.mjs` in app-ui: every published advisory of the repo has a `cve_id`, and an advisory list it cannot read is reported as such, never as empty. Advisories published before 2026-11-29 without one (six in externa-core) are remediated by requesting the ID on each, tracked in that repo's adoption issue; GitHub accepts CVE requests on published advisories.

**Exceptions.** An advisory for a vulnerability that never reached a release (found and fixed between two releases) needs no advisory and no CVE; the CHANGELOG `Security` entry is enough.

## F42 OWASP API Security Top 10 and CWE Top 25 traceability

**Rule.** Every product keeps `docs/security-traceability.md` (from `standards/templates/security-traceability.md`) with two tables: one row per [OWASP API Security Top 10 2023](https://owasp.org/API-Security/editions/2023/en/0x11-t10/) risk (`API1:2023` … `API10:2023`) and one row per weakness of the [2025 CWE Top 25](https://cwe.mitre.org/top25/archive/2025/2025_cwe_top25.html). Each row has a **Status** (**Covered**, **Partial**, **Not applicable**, **Gap**), the **Evidence** (the test, conformance check, ASVS row (F34) or package control that proves it, or why it does not apply) and, for a Gap, the issue (a safe public issue, or the private advisory when the gap itself is sensitive, F19). The page maps; the ASVS register stays the full checklist. A CodeQL alert closed as a false positive or accepted risk names its CWE and the row it belongs to.

**Why.** On 2026-11-29 no product mapped either list, although CodeQL already reports CWE IDs in 11 repos and excubia-app had an ASVS assessment. The two lists are what customers' security questionnaires and API reviews ask about first; one page per product answers them from evidence instead of from memory, and makes a broken object-level authorization (API1, CWE-639) a tracked gap rather than a surprise.

**Checked by.** F42 (_app_): `docs/security-traceability.md` lists every API and CWE ID of the template exactly once (GitHub Markdown tables, outer pipes optional, `\|` inside a cell), with a supported status and non-empty evidence, and in every Gap row a public issue or, for a gap that would tell an attacker where to look, a private advisory reference (`GHSA-…` or "private advisory"), as F19 requires.

**Exceptions.** Memory-safety weaknesses (CWE-787, CWE-125, CWE-416, CWE-120, CWE-121, CWE-122, CWE-476) are **Not applicable** for PHP and TypeScript code with that reason; the row stays.

## F47 Third-party browser origins

**Rule.** Serve fonts, scripts, stylesheets and other browser resources from the product's own deployment. Use relative URLs for same-origin assets, bundle fonts and dependencies, and use the deployment's own Reverb host. Developer-only Vite and operator-configured first-party storage and Reverb endpoints are part of that deployment. Third-party resources, including CDNs, tracking, avatars, map tiles and frames, require a reason in the product-owned `standards/third-party-origins.json`. Review destinations that are assembled at runtime, including redirects and optional integrations, when reviewing the feature that loads them.

Commit an empty allowlist as `{ "origins": {} }`. Use canonical origins as keys (scheme, host and optional non-default port), without a path or trailing slash. Wildcards are forbidden. A Leaflet tile URL may use `{s}.` as the first hostname label in the key when the provider uses a subdomain template. The template entry covers that literal template only. Protocol-relative URLs and CSP host sources without a scheme require entries for both HTTP and HTTPS. Prefer absolute HTTPS URLs for third-party resources.

```json
{
    "origins": {
        "https://{s}.tile.openstreetmap.org": "The collection coordinate picker loads these basemap tiles."
    }
}
```

Signaculum also records an `oidcFrontchannelLogout` reason next to `origins`. Each signed-in relying party supplies a registered `frontchannel_logout_uri`. The logout page loads that URI in a hidden iframe, and that response's `frame-src` includes the applicable client origins and `'self'`. The entry documents this one runtime load path. [OpenID Connect Front-Channel Logout 1.0](https://openid.net/specs/openid-connect-frontchannel-1_0.html#OPLogout).

**Checked by.** Standards drift checks every `"app": true` repository, even before it adopts the wider `conventions` checks. It scans literal destinations at browser load sites in Blade, CSS, JS and TS/TSX, and explicit external hosts in CSP configuration and middleware. Navigation links, CSP keywords and schemes without a host do not name a browser load destination. Deployment-specific CSP and URLs still need review because the static check only sees committed source and built assets.

After `npm run build`, run `node scripts/check-browser-origins.mjs --require-build` from the product root to check the client assets in `public/build`. The standards sync installs this command and the reusable `php-quality.yml` runs it after building. Products with their own build job run the same command after that job's build step. Add the product allowlist before updating its standards pin.
