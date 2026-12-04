# Known accessibility issues

Gaps found during the VPAT® 2.5 INT Accessibility Conformance Report for Externa 1.5.8 (audit of 3 December 2026), with remediation status as of the 1.6 work on #903. Severity: **Critical** (blocks primary task for AT or keyboard users), **Serious** (major barrier on a common path), **Moderate** (workaround exists or limited surface), **Low** (edge / third-party residual).

See [acr-vpat-int.md](./acr-vpat-int.md) for the full conformance report. Item-edit field widgets are covered by the extended Pest Browser axe smoke (`tests/Browser/A11ySmokeBrowserTest.php`).

| ID | Severity | Status | Where | Gap | Criteria | Evidence | Notes |
| -- | -------- | ------ | ----- | --- | -------- | -------- | ----- |
| KI-01 | Serious | **Fixed** | Item edit · Code field | CodeMirror `role="textbox"` had no accessible name | WCAG 4.1.2, 1.3.1 | `EditorView.contentAttributes` `aria-labelledby` / `aria-label` in `item-field-rich-inputs.tsx` | Field label id `data_{name}-label` |
| KI-02 | Serious | **Fixed** | Item edit · Slider field | Radix slider thumb had no accessible name | WCAG 4.1.2, 1.3.1 | `aria-labelledby` / `aria-label` forwarded on `Slider` from `SliderFieldInput` | |
| KI-03 | Critical | **Fixed** | Item edit · Multiselect | Combobox trigger failed axe `button-name` | WCAG 4.1.2, 2.4.6 | Explicit `aria-label` + `aria-labelledby` on the trigger | |
| KI-04 | Serious | **Fixed** | Item edit · Markdown | Inner MDEditor textarea not tied to the field label | WCAG 1.3.1, 4.1.2 | `textareaProps['aria-labelledby']` → `{id}-label` | |
| KI-05 | Serious | **Fixed** | Item edit · Color | Read-only hex `<input>` had no accessible name | WCAG 1.3.1, 4.1.2 | `aria-label` (`a11y.hexColour`) + `aria-labelledby` | |
| KI-06 | Serious | **Fixed** | Item edit · Map | Coordinate entry was map/pointer-only | WCAG 2.1.1, 2.5.7 | Editable lat/lng (and multipoint rows) beside the map | Locale keys `collections.map.latitude*` |
| KI-07 | Serious | **Fixed** | Field layout · Kanban · Calendar · appearance sidebar | Sortable drag handles without move controls | WCAG 2.5.7, 2.1.1 | `ReorderButtons` beside handles; field layout sibling swap; kanban within-column; calendar ±1 day; sidebar modules | Blocks / M2A already had move up/down |
| KI-08 | Moderate | **Fixed** | Dashboard charts | Recharts bars lacked a textual data table | WCAG 1.1.1, 1.3.1 | Summary table under every `DashboardBarChart` | |
| KI-09 | Moderate | **Mitigated** | TipTap WYSIWYG | `contenteditable` / toolbar vary by AT; residual third-party limits | WCAG 4.1.2, 2.1.1 | Wrapper `aria-labelledby` + existing `a11y.*` toolbar names; prefer plain-text types when rich text is not required | See `docs/a11y-third-party-limits.md` |
| KI-10 | Low | **Open** | Product-wide | No user-controlled font size / dyslexia-oriented font preference | WCAG 1.4.4 (browser zoom Supports; in-app preference missing) | app-ui appearance preferences do not yet ship text size / font | Leave documented until app-ui supports it |

## Already mitigated (not open gaps)

- Skip link, single `main#main-content`, labelled main nav: `resources/js/components/skip-to-content.tsx`, `resources/js/layouts/app/app-sidebar-layout.tsx`.
- Focus after Inertia navigation: `resources/js/hooks/use-focus-after-navigation.ts`, `resources/js/lib/focus-page-main.ts`.
- Live announcements: `resources/js/lib/live-announcer.ts`, settings save bar, toasts, upload indicator.
- Theme token contrast (light / dark / high-contrast): `docs/a11y-contrast-pairs.md`; `npm run a11y:contrast` all pairs pass.
- Password reveal control named: `resources/js/components/password-input.tsx`.
- Blocks field-type move up/down: `resources/js/components/collections/field-settings/type-settings/blocks-settings-editor.tsx` (locale keys `collections.fieldSettings.blocks.moveUp` / `moveDown`).
- M2A / item blocks move up/down: `item-field-m2a-input.tsx`, `item-field-blocks-input.tsx`.

## Audit artefacts

- Pest Browser axe smoke (critical/serious level 1): `tests/Browser/A11ySmokeBrowserTest.php` — shell routes plus item edit with every non-layout field type in light and dark.
- Theme-token contrast check: `npm run a11y:contrast`.
