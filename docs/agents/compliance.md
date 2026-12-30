> **Managed file.** Generated from qiick-io/app-ui standards. Do not edit in product repos; change `standards/` in app-ui and run the sync from your pinned app-ui ref.

# Privacy and regulation

- **F29 Privacy:** every product keeps `docs/privacy.md`: the personal data it stores (table and column), why, for how long, which processors and outbound destinations receive any of it, and how a person's data is exported and erased. No telemetry, ever, unless the operator turns it on.
- **F37 GDPR records, privacy by default and export** (_required before the first stable release_): `docs/privacy.md` also holds the **Records of processing** (GDPR Art. 30) and **Privacy by default** (Art. 25) sections, and a person's data is exported by one `<Package>Exporter` per package that mirrors its eraser, run by the product's export orchestrator, which serves the access (Art. 15) and portability (Art. 20) answers from it.
- **F38 EU Cyber Resilience Act** (_required before the first stable release_): `SECURITY.md` declares the support period (the current major gets every fix, the previous one security fixes only for 6 months) and a **Security updates** section (free, separate security releases, how users are told); every repo attaches an SBOM to its releases (F33, F36) and handles vulnerabilities as F19 and F41 say.
- **F57 CRA classification and Art. 14 reporting** (decision 2026-12-10): every public `GOVERNANCE.md` **Regulatory role** states the current non-commercial FOSS classification (natural-person publisher, nothing monetized in the EU), what still applies (vulnerability handling; contingent Art. 14 / Art. 24 reporting), and revisit triggers.
- **F40 AI Act and accessibility statements** (_required before the first stable release_): every product publishes `docs/accessibility-statement.md` (EAA / EN 301 549, from the WCAG 2.2 AA checks of the UI rules); a product with AI features also publishes `docs/ai-transparency.md` (EU AI Act Art. 50: what is AI-generated, which provider, what the operator must tell users).

Which of these rules CI checks, and from when, is in the [data and operations rules](operations.md#where-each-rule-is).

## F29 Privacy

**Rule.** Every product keeps `docs/privacy.md` (from `standards/templates/privacy.md`) with:

- **Personal data:** a table of every table and column that holds personal data (name, email, IP address, user agent, free text a person typed, files they uploaded), with the purpose and the retention (F9: the prune command, or "until the account is erased").
- **Processors and outbound destinations:** every service that receives any of it (mail provider, storage, an AI provider, an OIDC provider, a webhook target the operator configures), and what it receives.
- **Export and erasure:** how a person's data is exported (format, command or screen) and erased, and what is kept after erasure and why (the activity log, anonymised).
- **Telemetry:** none by default. A feature that sends anything off the server is off until the operator turns it on, and this page names it.

A PR that adds a column or an outbound call with personal data updates the page in the same PR.

**Why.** On 2026-11-25 no product had a privacy page, although every one stores emails, IP addresses (the activity log adds `ip` and `user_agent` to every entry, the backend rules) and user content, and several send data to AI providers and mail services that the operator chooses. An operator who must answer a data protection request, or write their own record of processing, has to read the code today.

**Checked by.** F29 (_app_): `docs/privacy.md` exists with the four sections. Whether it is complete is a review question; the logging check (F10) keeps personal data out of logs.

**Exceptions.** None.

## F37 GDPR records of processing, privacy by default and data export

_Required before the first stable release_ (the fleet's definition: the first CHANGELOG version without a pre-release suffix, `0.8.0` included).

**Rule.** `docs/privacy.md` (F29, from `standards/templates/privacy.md`) also has:

- **Records of processing:** the GDPR Art. 30 record the operator, as controller, copies into their own: each processing activity with its purpose, legal basis (Art. 6), categories of people and data, recipients, transfers outside the EEA and the retention. The page describes the product; the operator fills the organisation's own columns.
- **Privacy by default:** what the product does out of the box (Art. 25): which optional processing is off until the operator turns it on, which fields are optional, the shortest retention the product allows, and that nothing leaves the server unless configured (the telemetry section).
- **Export and erasure:** the export next to the erasure: the screen or `<app>:export-personal-data` command, the format (JSON, UTF-8, one object per package) and what is left out and why. The two rights differ, and the page says which data serves which: **access** (Art. 15) covers all the personal data the product holds about the person, with the purposes, recipients and retention this page lists; **portability** (Art. 20) covers only the data the person provided, processed by automated means on consent or contract, in a machine-readable format. The export marks each store as `provided` (portable) or `observed` (access only); the operator decides what to disclose for each request.

The export **mirrors the erasure contract** (the erasure rules), so the eraser's store list is the inventory both read: every package with a `<Package>Eraser` ships `final class Qiick\<Package>\Export\<Package>Exporter` with

```php
/** @api GDPR Art. 15 / 20 export of one person's data held by this package. */
public function export(
    string $userId,
    string $userPublicId,
    array $publicIds = [],        // list<string>, the same trust boundary as the eraser's
    ?string $organisationId = null,
): array;                         // array<string, array{basis: 'provided'|'observed', rows: list<array<string, scalar|null>>}>: store => rows (a row may carry its own 'basis')
```

The store names are exactly the eraser's (`ErasureReport`), never sub-stores. A store that mixes data the person provided with data the package observed takes `observed`, the conservative floor, and each row carries its own `basis` (`provided` or `observed`), which overrides the store's: an API key, for example, exports a `provided` row (its name, scopes and limits) and an `observed` row (its usage and lifecycle stamps). A row without `basis` has the store's.

It resolves from the container without arguments, reads the same stores the eraser writes (the store names of `ErasureReport`), writes nothing, logs nothing personal, decrypts what the person may read, leaves out secrets (password hashes, token hashes, keys) and returns plain JSON-encodable values. The product's export orchestrator calls every exporter, adds its own tables, and returns one document `{"product": …, "exported_at": "<RFC 3339 UTC>", "packages": {"<package>": {…}}}`; the action is audited like the erasure, without the content.

**Why.** On 2026-11-29 only excubia-app had a privacy page, and its export section said "There is no self-service export yet"; the erasers existed in every package (E1–E14) but nothing could answer an access request. An operator must answer one within a month (Art. 12(3)), and must keep a record of processing (Art. 30) that they can only write from what the product tells them. The same per-package shape as the erasers means the same stores are covered by both, and a new store missing from the export shows up next to its eraser.

**Checked by.** F37, once the CHANGELOG has a stable release: _app_ `docs/privacy.md` has **Records of processing** and **Privacy by default**; _package_ a `src/Erasure/*Eraser.php` has a matching `src/Export/*Exporter.php`, and a test runs the exporter next to its eraser. That test, the repo's export conformance test, proves the exporter returns exactly the eraser's store names, a `basis` on every store, `provided` or `observed` on every row that sets one, JSON scalars only, no secrets, and no writes.

**Exceptions.** A package that stores no personal data has no eraser and needs no exporter.

## F38 EU Cyber Resilience Act

_Required before the first stable release_ (the fleet's definition: the first CHANGELOG version without a pre-release suffix, `0.8.0` included).

**Rule.** Regulation (EU) 2024/2847 (CRA) asks a manufacturer of a product with digital elements to declare how long it gets security updates, to keep an SBOM, to handle vulnerabilities and to ship fixes without delay and free of charge. Each repo:

- **Support period:** one policy for every package and product, written in `SECURITY.md` under **Supported versions**:
    - One major line supports several Laravel versions for as long as that is easy (today Laravel 12 and 13). A new Laravel version is added in a minor release.
    - When keeping the oldest Laravel version becomes a burden, a new major requires a newer one. There are never two full lines.
    - The current major gets every fix. Its **Supported until** cell says `6 months after the next major version ships`.
    - When the next major ships, the previous one gets security fixes only, for 6 months and never past the end of security support of the newest Laravel version it supports. The release that ships the new major writes that end as a calendar date (`YYYY-MM-DD`), and it is never moved to an earlier day.
- **Security updates:** a `SECURITY.md` section with that name says that fixes ship as separate security releases (a patch on every supported line, never bundled with features), free of charge, announced in a GitHub security advisory with a CVE ID (F41) and a `Security` CHANGELOG entry, and how operators are told (repository watch on releases and advisories, Dependabot alerts for Composer and npm).
- **SBOM:** every release attaches a CycloneDX inventory with provenance (F33, F36).
- **Vulnerability handling:** reports go through private vulnerability reporting (F19), and the security-release procedure (F41) runs from triage to the published advisory. An actively exploited vulnerability or a severe incident is reported as Art. 14 requires when the manufacturer regime applies (an early warning within 24 hours; the final vulnerability report clock starts when a corrective or mitigating measure is available), an obligation that applies from 2026-09-11; the incident runbook (F30) and F57 name who does it.

**Why.** The CRA applies in general from 2027-12-11 (Art. 71); the reporting obligations of Art. 14 from 2026-09-11, and the rules on conformity assessment bodies (Chapter IV) from 2026-06-11. It covers products with digital elements placed on the EU market from then on, whatever their version number: the "first stable release" gate is the fleet's own deadline for having the policy written, not the legal trigger. On 2026-11-29 every `SECURITY.md` listed supported versions without an end date, app-ui and externa-core attached no SBOM, and no page said how fixes reach operators.

**Checked by.** F38, once the CHANGELOG has a stable release: every row of the **Supported versions** table whose second column starts with "Yes" has a valid calendar date (`YYYY-MM-DD`) or the text `6 months after the next major version ships`, and `SECURITY.md` has a **Security updates** section. F36 checks the SBOM caller; F19 and F41 the reporting and the CVE. F57 checks the classification and reporting owner in `GOVERNANCE.md`.

**Exceptions.** The CRA regime that applies to a repo (commercial product, open-source steward under Art. 24, or component) is recorded under F57. Under the current F57 classification the CRA manufacturer duties do not apply. If a release ever falls under the CRA, the maintainer sets a dated support period before it (Art. 13(8) and 13(19)). Every repo still follows F38's support period, security updates, SBOM and vulnerability handling so products can rely on their components.

## F57 CRA classification and Art. 14 reporting

**Rule.** Every public repo's `GOVERNANCE.md` is fleet policy for that repository. It has a **Regulatory role** section that records, in public wording:

1. **Current classification.** The outcome under Regulation (EU) 2024/2847 for the current distribution, not an open menu. The fleet default (decision 2026-12-10): the publisher is a natural person and nothing is monetized in the EU, so releases are **non-commercial free and open-source software outside the CRA product-on-the-market scope** (Art. 2(1), Art. 3(23) and recital 18). Art. 3(14) requires a legal person to be an open-source steward, so the steward regime does not apply while the publisher remains a natural person. Say so explicitly.
2. **Reporting owner.** Vulnerability handling under F19, F38 and F41 continues regardless of classification. If a release enters the manufacturer regime, the repository maintainer owns Art. 14 reporting (no deputy yet). Send the early warning and notification to the coordinating CSIRT and ENISA through the Single Reporting Platform without undue delay and no later than 24 and 72 hours after awareness, respectively. Submit the final vulnerability report within 14 days after a corrective or mitigating measure is **available**, and the final incident report within one month after the 72-hour notification. From 2027-12-11, Art. 24(3) applies Art. 14(1) to an open-source steward to the extent it participates in product development. Art. 14(3) and (8) apply to severe incidents affecting systems the steward provides for that development, including the duty to notify affected users where applicable. Record who coordinates reporting if that regime applies.
3. **Revisit triggers.** Revisit when anything is monetized in the EU, when paid EU distribution starts, or when a legal entity is created for the publisher (incorporation).

Copy the filled section from `standards/templates/GOVERNANCE.md` unless a repo has a different, written basis.

**Why.** The 2026-12-10 general standards review found `SECURITY.md` and incident runbooks, but no public governance page stated the non-commercial outcome or who would report under Art. 14 if a product entered scope.

**Checked by.** F57 in the conventions check (staged: warnings until listed in `conventions.adopted`, or until 2027-03-01). Use a **Regulatory role** ATX heading and the **Current classification**, **Reporting owner** and **Revisit triggers** ATX subheadings below it. Each field needs visible content. Comments and fenced examples do not count, and placeholders such as `TBD` fail the check. Review the classification, reporting assignment and triggers against the repository's circumstances. A missing `GOVERNANCE.md` is an F57 finding as well as F43's, so a private repository can diverge both.

**Exceptions.** A private repository diverges F43 and F57 together (reason, decision, `review_by`) when it has no public `GOVERNANCE.md`, and still keeps the same three points somewhere the maintainer can find under pressure.

## F40 AI Act transparency and accessibility statements

_Required before the first stable release_ (the fleet's definition: the first CHANGELOG version without a pre-release suffix, `0.8.0` included).

**Rule.** Every product publishes two statements from `standards/templates/`, linked from its README and its UI's help or footer:

- `docs/accessibility-statement.md` (`accessibility-statement.md`): the European Accessibility Act (Directive (EU) 2019/882) applies to the categories of products and consumer services its Art. 2 lists (an operator decides whether their use of the product is one). [EN 301 549](https://www.etsi.org/standards/get-standards?search=EN+301+549) V3.2.1 is the version harmonised under the Web Accessibility Directive, and its web clauses (chapter 9) are WCAG 2.1 AA; the Commission expects the updated V4.1.1 to cover the EAA once it is cited in the Official Journal. Which version a statement cites, and whether the Act applies, is a legal review question. WCAG 2.2 AA is the fleet's design target (the UI rules); the automated checks find regressions but cannot establish conformance on their own, so the statement reports what was tested and how. Sections **Conformance status**, **Known limitations** (each with its issue), **How it was tested** (the `ui-quality` axe and contrast checks, browser tests in light and dark, the manual review) and **Feedback** (how to report a barrier and the response time). Reviewed at every minor release.
- `docs/ai-transparency.md` (`ai-transparency.md`), when the product has AI features (`app/Ai/`, or a Composer requirement on `laravel/ai`, `prism-php/prism` or an `openai-php/*` client): the EU AI Act (Regulation (EU) 2024/1689) Art. 50 transparency obligations. Art. 50(1) and (2) bind the **provider** of the AI system: design it so people know they are interacting with AI, and mark synthetic output in a machine-readable, detectable way where that paragraph applies. Art. 50(3) and (4) bind the **deployer** (the operator) for emotion recognition, biometric categorisation, deep fakes and published text. Who is the provider of a qiick AI feature (the maintainer, the model vendor, the operator who configures it) is the maintainer's legal decision, recorded on the page. Sections **AI features** (each feature, what it does, the risk category the maintainer assessed), **Providers and data** (the model provider the operator configures, what is sent, cross-reference to the privacy page), **How users are told** (the `ai` token set and AI registry components label AI output in the UI, and how machine-readable marking is done or why it does not apply; a visual style alone does not meet Art. 50(2)) and **Operator duties** (the deployer duties of Art. 50(3) and (4) that may apply, and when human review is required).

**Why.** On 2026-11-29 no product had either statement. The EAA applies to services provided to consumers from 2025-06-28, and the AI Act's Art. 50 transparency obligations from 2026-08-02. The UI rules set WCAG 2.2 AA as the design target and check regressions automatically, and they label AI output with the `ai` tokens; neither is a conformance claim. The statements are what an operator shows a user, a customer or a market surveillance authority, with what was tested and what is known to fall short, and the operator cannot write them without the product's own account.

**Checked by.** F40 (_app_), once the CHANGELOG has a stable release: `docs/accessibility-statement.md` with its four sections, and with AI features `docs/ai-transparency.md` with its four sections.

**Exceptions.** A product without a UI writes **Conformance status** as "no user interface" and keeps the page, so the operator has the answer in writing.
