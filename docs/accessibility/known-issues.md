# Known accessibility issues

Gaps found during the VPAT® 2.5 INT Accessibility Conformance Report for Externa 1.5.8 (audit of 3 December 2026). Severity: **Critical** (blocks primary task for AT or keyboard users), **Serious** (major barrier on a common path), **Moderate** (workaround exists or limited surface), **Low** (edge / third-party residual).

See [acr-vpat-int.md](./acr-vpat-int.md) for the full conformance report. Do not treat a green axe smoke on shell routes as coverage of these item-field widgets.

| ID | Severity | Where | Gap | Criteria | Evidence | Suggested fix |
| -- | -------- | ----- | --- | -------- | -------- | ------------- |
| KI-01 | Serious | Item edit · Code field | CodeMirror `role="textbox"` (`.cm-content`) has no accessible name | WCAG 4.1.2, 1.3.1 | axe `aria-input-field-name` on `/collections/{id}/items/{id}` light+dark; `resources/js/components/collections/item-field-rich-inputs.tsx:158` | Pass `aria-label` / `aria-labelledby` through `@uiw/react-codemirror` (or label the wrapper and point `aria-labelledby` at the field title). |
| KI-02 | Serious | Item edit · Slider field | Radix slider thumb has no accessible name | WCAG 4.1.2, 1.3.1 | axe `aria-input-field-name` on slider thumb; `resources/js/components/ui/slider.tsx:50`, `resources/js/components/collections/item-field-choice-inputs.tsx:614` | Forward `aria-label` / `aria-labelledby` from `SliderFieldInput` onto `Slider` / each thumb. |
| KI-03 | Critical | Item edit · Multiselect | Combobox trigger fails axe `button-name` (no reliable accessible name) | WCAG 4.1.2, 2.4.6 | axe `button-name` on `PopoverTrigger` with `focus-visible:ring-offset-0`; `resources/js/components/collections/item-field-choice-inputs.tsx:990` | Add an explicit `aria-label` (field name + “options”) and keep the visible summary as `aria-describedby` or labelled content. |
| KI-04 | Serious | Item edit · Markdown | Inner `@uiw/react-md-editor` textarea (`#data_{name}-textarea`) is not associated with the field label | WCAG 1.3.1, 4.1.2 | axe `label`; `resources/js/components/collections/rich-inputs/markdown-field-input.tsx:419` | Set `textareaProps['aria-labelledby']` to the `FieldLabel` id, or wrap so the visible label is programmatically tied. |
| KI-05 | Serious | Item edit · Color | Read-only hex `<input>` (`.px-0`) has no accessible name | WCAG 1.3.1, 4.1.2 | axe `label`; `resources/js/components/collections/item-field-rich-inputs.tsx:337` | `aria-label` (e.g. “Hex colour”) or `aria-labelledby` to the field label; keep the native `type="color"` labelled via `id`. |
| KI-06 | Serious | Item edit · Map | Coordinate entry is pointer/map-first; lat/lng reach the form only as hidden inputs | WCAG 2.1.1, 2.5.7 | Code review; `resources/js/components/collections/map-coordinate-input.tsx:352`–`480`; documented in `docs/a11y-third-party-limits.md` | Expose editable numeric lat/lng (and search) inputs beside the map for every point. |
| KI-07 | Serious | Collection field layout · Kanban · Calendar · sidebar appearance | SortableJS drag handles without equivalent move controls on several surfaces | WCAG 2.5.7, 2.1.1 | `resources/js/components/collections/fields-list/field-tree.tsx:87`; kanban/calendar Sortable; blocks settings already have move up/down | Add Move up / Move down (or keyboard reorder) next to every drag handle; keep handle decorative when buttons exist. |
| KI-08 | Moderate | Dashboard charts | Recharts bars use `accessibilityLayer` but no textual data table / summary next to the chart | WCAG 1.1.1, 1.3.1 | `resources/js/components/dashboard/dashboard-bar-chart.tsx:30`; used from `dashboard-insights-section.tsx`, `dashboard-health-panel.tsx` | Add a visually available (or expandable) data table / summary using the same series. |
| KI-09 | Moderate | TipTap WYSIWYG | `contenteditable` surface and toolbar patterns vary by AT; residual third-party limits | WCAG 4.1.2, 2.1.1 | `resources/js/components/collections/rich-inputs/wysiwyg-field-input.tsx:337`; `docs/a11y-third-party-limits.md` | Keep labelled wrappers and `a11y.*` toolbar names; prefer plain-text field types when rich text is not required. |
| KI-10 | Low | Product-wide | No user-controlled font size / dyslexia-oriented font preference yet | WCAG 1.4.4 (browser zoom Supports; in-app preference missing) | Product docs note “Still open: font size / dyslexia fonts” | Ship appearance preferences for text size / font and verify reflow at 400% / 320 CSS px. |

## Already mitigated (not open gaps)

- Skip link, single `main#main-content`, labelled main nav: `resources/js/components/skip-to-content.tsx:6`, `resources/js/layouts/app/app-sidebar-layout.tsx:29`.
- Focus after Inertia navigation: `resources/js/hooks/use-focus-after-navigation.ts`, `resources/js/lib/focus-page-main.ts`.
- Live announcements: `resources/js/lib/live-announcer.ts:11`, settings save bar, toasts, upload indicator.
- Theme token contrast (light / dark / high-contrast): `docs/a11y-contrast-pairs.md`; `npm run a11y:contrast` all pairs pass.
- Password reveal control named: `resources/js/components/password-input.tsx:147`.
- Blocks field-type move up/down: `resources/js/components/collections/field-settings/type-settings/blocks-settings-editor.tsx` (locale keys `collections.fieldSettings.blocks.moveUp` / `moveDown`).

## Audit artefacts

- Pest Browser axe smoke (critical/serious level 1): `tests/Browser/A11ySmokeBrowserTest.php` — 10 related a11y browser tests passed on this worktree before the ACR write-up.
- Ad-hoc Playwright + axe-core (WCAG 2.x A/AA tags) on login, dashboard, collections, items list, item edit, files, profile, appearance, project, roles, API keys, users, and `/` in light and dark: only item edit reported violations (KI-01–KI-05).
