# qiick Accessibility Conformance Report

International Edition (Based on VPAT® Version 2.5)

“Voluntary Product Accessibility Template” and “VPAT” are registered service marks of the Information Technology Industry Council (ITI).

| Field | Value |
| --- | --- |
| **Name of Product/Version** | Externa (qiick-io/externa-core) 1.5.8 |
| **Report Date** | 3 December 2026 |
| **Product Description** | Self-hosted headless CMS and admin application (Laravel + Inertia/React): collections and items, media library, users and roles, API keys, AI assistant, chat, and account/project settings. |
| **Contact Information** | Accessibility barriers: open a GitHub issue on [qiick-io/externa-core](https://github.com/qiick-io/externa-core) with the `documentation` or `bug` label, or use the private channel in `SECURITY.md` when personal data is involved. |
| **Notes** | Scope is the Externa **admin UI** and authenticated/public shell routes of this repository as shipped at version 1.5.8 on branch `develop` (commit audited on the worktree after sync with `origin/develop`). Operators’ own published content, custom brands that fail contrast, and third-party OIDC UIs are out of scope. AAA is not evaluated. Companion gap list: [known-issues.md](./known-issues.md). Related operator-facing material: [a11y-screen-reader-checklist.md](../a11y-screen-reader-checklist.md), [a11y-third-party-limits.md](../a11y-third-party-limits.md), [a11y-contrast-pairs.md](../a11y-contrast-pairs.md). |
| **Evaluation Methods Used** | (1) Automated axe-core via Pest Browser (`tests/Browser/A11ySmokeBrowserTest.php`, landmarks/ARIA browser tests) failing on critical/serious. (2) Ad-hoc Playwright + bundled axe-core WCAG 2.x A/AA rules on login, dashboard, collections, items list, item edit (all seeded field types), files, settings (profile, appearance, project), roles, API keys, users, and `/`, in light and dark. (3) Theme-token contrast check (`npm run a11y:contrast`). (4) Keyboard- and screen-reader-relevant code review (labels, focus order, live regions, skip link, drag alternatives, map/chart alternatives). Full VoiceOver/NVDA pass of the release checklist was not re-run for this ACR; residual AT behaviour for TipTap/CodeMirror follows the third-party limits doc. |

## Applicable Standards/Guidelines

| Standard/Guideline | Included In Report |
| --- | --- |
| Web Content Accessibility Guidelines 2.0 | Level A (Yes), Level AA (Yes), Level AAA (No) |
| Web Content Accessibility Guidelines 2.1 | Level A (Yes), Level AA (Yes), Level AAA (No) |
| Web Content Accessibility Guidelines 2.2 | Level A (Yes), Level AA (Yes), Level AAA (No) |
| Revised Section 508 standards published January 18, 2017 and corrected January 22, 2018 | Yes |
| EN 301 549 Accessibility requirements for ICT products and services – V3.1.1 (2019-11) AND V3.2.1 (2021-03) | Yes (chapters 9–12) |

## Terms

The terms used in the Conformance Level information are defined as follows:

- **Supports**: The functionality of the product has at least one method that meets the criterion without known defects or meets with equivalent facilitation.
- **Partially Supports**: Some functionality of the product does not meet the criterion.
- **Does Not Support**: The majority of product functionality does not meet the criterion.
- **Not Applicable**: The criterion is not relevant to the product.
- **Not Evaluated**: The product has not been evaluated against the criterion. This can only be used in WCAG Level AAA criteria.

---

## WCAG 2.x Report

Tables cover WCAG 2.0, 2.1, and 2.2 success criteria at Levels A and AA. Criteria marked “2.1 and 2.2” or “2.2 only” apply when that version is in scope.

### Table 1: Success Criteria, Level A

| Criteria | Conformance Level | Remarks and Explanations |
| --- | --- | --- |
| **1.1.1 Non-text Content** | Partially Supports | Decorative icons use `aria-hidden`; file-type glyphs are decorative (`docs/a11y-third-party-limits.md`). Dashboard bar charts (`resources/js/components/dashboard/dashboard-bar-chart.tsx:30`) expose Recharts `accessibilityLayer` but lack an adjacent data table/summary ([KI-08](./known-issues.md)). |
| **1.2.1 Audio-only and Video-only (Prerecorded)** | Not Applicable | Product UI does not ship prerecorded audio-only or video-only media. |
| **1.2.2 Captions (Prerecorded)** | Not Applicable | No prerecorded synchronized media in the product UI. |
| **1.2.3 Audio Description or Media Alternative (Prerecorded)** | Not Applicable | No prerecorded synchronized media in the product UI. |
| **1.3.1 Info and Relationships** | Partially Supports | Shell forms and admin lists use labels, table headers, and field wrappers. Item-edit gaps: CodeMirror unnamed textbox ([KI-01](./known-issues.md), `item-field-rich-inputs.tsx:158`), slider thumb unnamed ([KI-02](./known-issues.md), `ui/slider.tsx:50`), markdown textarea not tied to label ([KI-04](./known-issues.md), `markdown-field-input.tsx:419`), color hex input unlabeled ([KI-05](./known-issues.md), `item-field-rich-inputs.tsx:337`). |
| **1.3.2 Meaningful Sequence** | Supports | Document order matches reading order in shell layouts; skip link targets `#main-content` (`skip-to-content.tsx:11`). |
| **1.3.3 Sensory Characteristics** | Supports | Instructions do not rely on shape, size, or location alone; status uses text and semantic tokens. |
| **1.4.1 Use of Color** | Supports | Status badges/alerts combine colour with text; nav active state uses non-colour cues (`docs/a11y-contrast-pairs.md`). |
| **1.4.2 Audio Control** | Not Applicable | No auto-playing audio. |
| **2.1.1 Keyboard** | Partially Supports | Primary admin flows are keyboard operable (smoke + code review). Map point placement is pointer-oriented with only hidden lat/lng ([KI-06](./known-issues.md), `map-coordinate-input.tsx:454`). Several SortableJS surfaces lack move-up/down alternatives ([KI-07](./known-issues.md), `field-tree.tsx:87`). |
| **2.1.2 No Keyboard Trap** | Supports | Dialogs, sheets, menus dismiss with Escape; reduce-motion overlay unmount covered by `A11yFocusAnnouncementsBrowserTest`. |
| **2.1.4 Character Key Shortcuts** (2.1 and 2.2) | Supports | No single-character shortcuts that activate without modifiers in product chrome. |
| **2.2.1 Timing Adjustable** | Supports | No short session timeouts that cannot be extended for essential reading/input beyond platform auth. |
| **2.2.2 Pause, Stop, Hide** | Supports | No essential moving content without control; reduce-motion supported (`app.css` prefers-reduced-motion / `html.reduce-motion`). |
| **2.3.1 Three Flashes or Below Threshold** | Supports | UI does not flash. |
| **2.4.1 Bypass Blocks** | Supports | Skip to content is first focusable control (`skip-to-content.tsx:6`; layouts `app-sidebar-layout.tsx:29`, `auth-simple-layout.tsx:32`). |
| **2.4.2 Page Titled** | Supports | Inertia pages set document titles via app head conventions. |
| **2.4.3 Focus Order** | Supports | Focus moves to `#main-content` after navigation (`use-focus-after-navigation.ts`); overlays restore focus (Radix). |
| **2.4.4 Link Purpose (In Context)** | Supports | Icon-only controls use translated `aria-label` / `a11y.*` keys. |
| **2.5.1 Pointer Gestures** (2.1 and 2.2) | Supports | No multipoint or path-based gestures required. |
| **2.5.2 Pointer Cancellation** (2.1 and 2.2) | Supports | Standard click/tap activation on controls. |
| **2.5.3 Label in Name** (2.1 and 2.2) | Partially Supports | Most controls match visible text. Multiselect combobox failed axe `button-name` on item edit ([KI-03](./known-issues.md), `item-field-choice-inputs.tsx:990`). |
| **2.5.4 Motion Actuation** (2.1 and 2.2) | Not Applicable | No device-motion actuation. |
| **3.1.1 Language of Page** | Supports | `<html lang>` follows UI locale. |
| **3.2.1 On Focus** | Supports | Focus does not trigger unexpected context changes. |
| **3.2.2 On Input** | Supports | Changing inputs does not unexpectedly change context without user action. |
| **3.2.6 Consistent Help** (2.2 only) | Supports | Help/documentation entry points, when present, keep consistent placement across authenticated layouts. |
| **3.3.1 Error Identification** | Supports | Validation surfaces `aria-invalid` / field errors on auth and admin forms (ARIA browser tests). |
| **3.3.2 Labels or Instructions** | Partially Supports | Shell and most fields labelled. Item markdown/color/code/slider naming gaps: [KI-01](./known-issues.md)–[KI-05](./known-issues.md). |
| **3.3.7 Redundant Entry** (2.2 only) | Supports | Multi-step auth (e.g. 2FA) does not re-ask previously entered username/password. |
| **4.1.1 Parsing** | Supports | WCAG 2.2 notes parsing obsolete for modern browsers; markup is well-formed React/HTML. |
| **4.1.2 Name, Role, Value** | Partially Supports | Landmarks and native controls support name/role/value. Failures on item edit: CodeMirror, slider thumb, multiselect trigger, markdown textarea, color hex ([KI-01](./known-issues.md)–[KI-05](./known-issues.md)). |

### Table 2: Success Criteria, Level AA

| Criteria | Conformance Level | Remarks and Explanations |
| --- | --- | --- |
| **1.2.4 Captions (Live)** | Not Applicable | No live synchronized media. |
| **1.2.5 Audio Description (Prerecorded)** | Not Applicable | No prerecorded synchronized media. |
| **1.3.4 Orientation** (2.1 and 2.2) | Supports | Layouts work in portrait and landscape. |
| **1.3.5 Identify Input Purpose** (2.1 and 2.2) | Supports | Auth and profile inputs use appropriate autocomplete where applicable. |
| **1.4.3 Contrast (Minimum)** | Supports | Documented token pairs pass ≥4.5:1 text / ≥3:1 UI (`docs/a11y-contrast-pairs.md`; `npm run a11y:contrast`). Custom brand focus ring falls back when below 3:1. |
| **1.4.4 Resize Text** | Partially Supports | Browser zoom supported; no in-app text-size / dyslexia font preference yet ([KI-10](./known-issues.md)). |
| **1.4.5 Images of Text** | Supports | UI text is real text, not images of text. |
| **1.4.10 Reflow** (2.1 and 2.2) | Supports | Responsive layouts; checklist includes 400% / ~320 CSS px review (`docs/a11y-screen-reader-checklist.md`). |
| **1.4.11 Non-text Contrast** (2.1 and 2.2) | Supports | Focus ring and input borders meet ≥3:1 in light/dark/high-contrast tokens. |
| **1.4.12 Text Spacing** (2.1 and 2.2) | Supports | Content remains usable with increased text spacing. |
| **1.4.13 Content on Hover or Focus** (2.1 and 2.2) | Supports | Tooltips/hover cards are dismissible and do not obscure pointer-only content permanently. |
| **2.4.5 Multiple Ways** | Supports | Navigation via sidebar, command/search patterns, and direct URLs. |
| **2.4.6 Headings and Labels** | Partially Supports | Page headings and field labels generally present; item-edit naming gaps [KI-01](./known-issues.md)–[KI-05](./known-issues.md). |
| **2.4.7 Focus Visible** | Supports | Visible focus rings on controls (`ring` tokens). |
| **2.4.11 Focus Not Obscured (Minimum)** (2.2 only) | Supports | Sticky chrome and overlays reviewed via shared WCAG 2.2 practices; focus returns from dialogs/sheets. |
| **2.5.7 Dragging Movements** (2.2 only) | Partially Supports | Blocks settings provide move up/down. Collection field layout, kanban, calendar, and some appearance lists rely on drag without equivalent ([KI-07](./known-issues.md)). Map marker placement is pointer-first ([KI-06](./known-issues.md)). |
| **2.5.8 Target Size (Minimum)** (2.2 only) | Supports | Extra axe `target-size` coverage in `A11yAxeRulesBrowserTest`; control scale defaults to 32px. |
| **3.1.2 Language of Parts** | Supports | Content-locale switches carry `lang` where applicable. |
| **3.2.3 Consistent Navigation** | Supports | Sidebar/settings nav consistent across pages. |
| **3.2.4 Consistent Identification** | Supports | Components reuse consistent names and icons. |
| **3.3.3 Error Suggestion** | Supports | Validation messages identify the problem and correction when known. |
| **3.3.4 Error Prevention (Legal, Financial, Data)** | Supports | Destructive actions use confirmation dialogs; discard/save patterns on item forms. |
| **3.3.8 Accessible Authentication (Minimum)** (2.2 only) | Supports | Password paste allowed; password managers supported; passkeys/2FA available without cognitive function tests. |
| **4.1.3 Status Messages** (2.1 and 2.2) | Supports | Live regions for toasts, save bar, uploads, empty status (`live-announcer.ts:11`, `settings-form-actions.tsx:29`, `file-upload-indicator.tsx:171`). |

### Table 3: Success Criteria, Level AAA

| Criteria | Conformance Level | Remarks and Explanations |
| --- | --- | --- |
| All WCAG 2.x Level AAA criteria | Not Evaluated | AAA is out of scope for this report. |

---

## Revised Section 508 Report

### Chapter 3: Functional Performance Criteria (FPC)

| Criteria | Conformance Level | Remarks and Explanations |
| --- | --- | --- |
| 302.1 Without Vision | Partially Supports | Screen-reader-oriented structure exists (landmarks, skip link, live regions). Item field widgets and drag/map gaps limit equivalence ([known-issues.md](./known-issues.md)). |
| 302.2 With Limited Vision | Partially Supports | Contrast modes and zoom; no in-app large-text preference ([KI-10](./known-issues.md)). |
| 302.3 Without Perception of Color | Supports | Status not colour-only. |
| 302.4 Without Hearing | Supports | No hearing-required content in admin UI. |
| 302.5 With Limited Hearing | Supports | No audio-dependent UI. |
| 302.6 Without Speech | Supports | Speech not required. |
| 302.7 With Limited Manipulation | Partially Supports | Keyboard supported for primary tasks; drag-only and map pointer gaps ([KI-06](./known-issues.md), [KI-07](./known-issues.md)). |
| 302.8 With Limited Reach and Strength | Supports | Standard pointer/keyboard targets. |
| 302.9 With Limited Language, Cognitive, and Learning Abilities | Partially Supports | Clear labels and errors generally; complex editors remain demanding (TipTap/CodeMirror). |

### Chapter 4: Hardware

Not Applicable — Externa is software (web application); no hardware ICT is supplied.

### Chapter 5: Software

Externa is a web application accessed through browsers. Criteria that apply only to platform software (502 Interoperability with Assistive Technology for non-web, 503 Applications) are **Not Applicable**; web content is reported via WCAG tables above and Chapter 5 WCAG mapping below.

| Criteria | Conformance Level | Remarks and Explanations |
| --- | --- | --- |
| 501.1 Scope – Incorporation of WCAG 2.0 AA | Partially Supports | See WCAG 2.x tables (product targets WCAG 2.2 AA; residual gaps listed in [known-issues.md](./known-issues.md)). |
| 502 Interoperability with Assistive Technology | Not Applicable | Web content, not platform software. |
| 503 Applications | Not Applicable | Web content, not platform software. |
| 504 Authoring Tools | Partially Supports | Externa is an authoring tool for collections/items/media. Output accessibility depends on operator content. Authoring UI gaps: unnamed rich editors, drag-only reorder, map without numeric inputs ([KI-01](./known-issues.md)–[KI-07](./known-issues.md)). |

### Chapter 6: Support Documentation and Services

| Criteria | Conformance Level | Remarks and Explanations |
| --- | --- | --- |
| 602.2 Accessibility and Compatibility Features | Partially Supports | Accessibility behaviour is documented in-repo (`docs/a11y-*`, this ACR). Operator docs site pages describe preferences; this ACR is the formal report. |
| 602.3 Electronic Support Documentation | Partially Supports | Docs are HTML/Markdown. Conformance of docs.qiick.io content is not fully re-audited in this report. |
| 602.4 Alternate Formats for Non-Electronic Support Documentation | Not Applicable | Support is electronic. |
| 603.2 Information on Accessibility and Compatibility Features | Partially Supports | This ACR and a11y docs; no separate phone support script. |
| 603.3 Accommodation of Communication Needs | Supports | GitHub issues and security contact accept text; no voice-only channel required. |

---

## EN 301 549 Report

### Chapter 9: Web (cross-reference)

Chapter 9 maps to WCAG 2.1 Level AA (EN 301 549 V3.2.1). Externa is evaluated to **WCAG 2.2 A/AA** (superset for web). Conformance for Clause 9 equals the WCAG tables above: **Partially Supports** overall where WCAG rows are Partially Supports; **Supports** / **Not Applicable** otherwise. Do not duplicate every WCAG row here.

| Clause | Conformance Level | Remarks and Explanations |
| --- | --- | --- |
| 9.1–9.4 WCAG 2.1 Level A and AA success criteria | Partially Supports | See WCAG Tables 1–2. Open gaps [KI-01](./known-issues.md)–[KI-10](./known-issues.md). |

### Chapter 10: Non-web documents

| Criteria | Conformance Level | Remarks and Explanations |
| --- | --- | --- |
| 10.x Non-web documents | Not Applicable | Product does not ship non-web electronic documents as the primary ICT. Exported files created by operators are outside this ACR. |

### Chapter 11: Software

| Criteria | Conformance Level | Remarks and Explanations |
| --- | --- | --- |
| 11.1–11.5 Non-web software | Not Applicable | Externa is delivered as web content (Clause 9), not closed non-web software. |

### Chapter 12: Documentation and support services

| Criteria | Conformance Level | Remarks and Explanations |
| --- | --- | --- |
| 12.1.1 Accessibility and compatibility features | Partially Supports | Documented in `docs/a11y-*`, this ACR, and product accessibility notes. |
| 12.1.2 Accessible documentation | Partially Supports | Markdown/HTML documentation; full docs-site audit deferred. |
| 12.2.2 Information on accessibility and compatibility features | Partially Supports | Same as 12.1.1 / Section 508 603.2. |
| 12.2.3 Effective communication | Supports | Text-based GitHub / security channels. |
| 12.2.4 Accessible documentation (support) | Partially Supports | Same as 12.1.2. |

---

## Legal disclaimer

This Accessibility Conformance Report is based on evaluation of Externa 1.5.8 as of 3 December 2026. It is provided for procurement and operator information. Automated testing and code review cannot guarantee the absence of all barriers. Conformance claims apply only to the product version and scope described above. VPAT® is a registered service mark of ITI; this document follows the VPAT® 2.5 International edition structure in Markdown form.
