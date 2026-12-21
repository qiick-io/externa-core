<!-- Generated from qiick-io/app-ui standards: do not edit, run the sync. -->

# UI (qiick app UI)

No agent invents a layout, a component, a colour or a component position in a qiick app. The only exceptions are explicit overrides (rule 2).

## Loading and errors

Keep route progress active and show table skeletons while a table is awaiting its first rows. Use the shared error page for 403, 404, 500 and 503 and reload with a toast after 419. Default to server-confirmed UI; optimistic updates only for low-risk single-record toggles with rollback (`toast.error` on failure) — never for secrets, money, permissions or irreversible deletes ([empty-states.md](https://github.com/qiick-io/app-ui/blob/develop/docs/empty-states.md#optimistic-updates)).

## Before any UI change

Patterns come in two tiers. **Core** patterns bind every qiick app. **Optional** patterns are accepted solutions that bind only the apps that adopt them, by listing them in `qiick-standards.json` `patterns`. Optional patterns adopted in this repo: none.

1. Find the pattern in the tables and read its page. Each one names the registry items and links to its app-ui examples or starter files.
2. Install it from the `@qiick` registry with `npx shadcn add @qiick/<name>`; do not rewrite it. The registry list: https://github.com/qiick-io/app-ui/blob/develop/registry/README.md
3. Use the app-ui starter files or composition examples linked from the pattern page for the application-specific wiring.
4. When a screen needs what an optional pattern solves and this app has not adopted it, ask the maintainer to adopt it (add it to `patterns`). Do not build a variant of your own.
5. If no core or optional pattern fits, **stop and ask the maintainer**. A new solution is proposed in app-ui as an optional pattern, never designed inside one app.

## Authenticated shell

Name the main navigation entry **Dashboard**. The Assistant is optional. Multi-organisation products can adopt the sidebar organisation switcher. Use `NavUser` to show the release and linked commit under the user. Put **Report a Bug** in the shared user menu.

## Hard rules

1. **Source of truth.** Use the `@qiick` registry and the app-ui starter files and composition examples linked from each pattern.
2. **Overrides.** An intentional difference from the registry is listed in the app's `app-ui.overrides.json` with a reason per file. Any other difference fails the drift check in CI.
3. **Primitives.** shadcn components only (the registry `ui` items). Icons: `lucide-react` only. No Headless UI or other component libraries.
4. **Colours.** Theme tokens only (`bg-primary`, `text-muted-foreground`, `border-sidebar-border`, …). No hex and no raw palette classes (`bg-teal-600`, `text-neutral-500`) in `className`; no arbitrary font sizes (`text-[11px]`).
    - AI surfaces use the violet `ai` token set (`bg-ai`, `text-ai-text`, `border-ai-border`, …), never the brand primary.
    - Status colours (`success`, `warning`, `destructive`, `info`) carry status only; never use one as a brand or primary colour.
5. **Control scale.** `sm` 24px, default 32px, `lg` 40px. The default (32px) everywhere: headers, toolbars, forms, settings. `sm` only for compact inline actions (table row icons, chips); `lg` for rare large CTAs.
6. **Accessibility.** [WCAG 2.2 AA](https://www.w3.org/TR/WCAG22/) in light, dark and high contrast. Keep keyboard focus visible and unobscured, label icon-only controls, and use targets at least 24 × 24 CSS pixels or meet a documented WCAG exception. Check every UI change in light and dark. Use the [shared browser checks](https://github.com/qiick-io/app-ui/blob/develop/docs/accessibility.md) for the new criteria and verify the product flows they cover.
7. **Positions are part of the pattern.** Where a control sits (primary action far right, filters left, pagination counter left / pages centre / rows per page right, …) is copied like the code.
8. **Presence.** shadcn `AvatarBadge` inside the `Avatar`, bottom-right. Users: green online, solid grey offline (never transparent). The realtime badge on the signed-in user: green connected, amber connecting, grey disabled, red only when the connection is lost. Member lists show avatars without presence, then `AvatarGroupCount` "+N".
9. **List pages use the filter bar.** One row of the `FilterBar` (`@qiick/filter-bar`) in a fixed order: search on the left (the only growing element), then right-aligned views dropdown (when defined) → time range → columns / view menu → Filters, always last. Priority+ overflow measured on the bar (no breakpoints): as it narrows, the control next to Filters moves into the Filters menu first, one at a time with its whole UI, and the search last (Filters then opens on it); the Filters badge counts the moved controls' non-default values. Active filters as removable chips under it. The bar **never disappears** and keeps the same row when the list is empty: no results for the current filters keeps every control enabled with `FilterBarNoResults` in place of the table (Clear all filters, widen the time range); first use (no record ever) renders it with `isDisabled` (controls `aria-disabled`) above the onboarding empty state. Row actions sit in the table's last column and are always visible, never revealed on hover. Every filter lives in the Filters menu, and table sorting in the column headers (a sort control only for grid or card views, in the view menu): no standalone filter or sort controls, no wrapping rows of buttons, no segmented controls for filters or views, no icon-only views. Page primary actions stay in the page header.

10. **Shared date and time controls (F48).** Use `@qiick/date-picker` or `@qiick/date-range-picker`. Products cannot use browser inputs of type `date`, `datetime-local`, `time`, `month` or `week`.
11. **Shared data tables (F49).** Use `@qiick/data-table`. Keep the record's primary column (usually Name) on the left and Actions on the right. Let the table panel scroll horizontally while the page fits the viewport. Keep headers and rows aligned and focus visible in light, dark and high contrast.
12. **Shared select and combobox controls (F50).** Short fixed lists (about ten options or fewer) use `@qiick/select`. Long or searchable lists (time zones, countries, users, projects, anything over ~10 or loaded from the server) use `@qiick/combobox` (Popover + Command with search). Multi-choice uses `@qiick/paginated-multi-select`. Native `<select>` / `NativeSelect` is forbidden in product UI except where [forms.md](https://github.com/qiick-io/app-ui/blob/develop/docs/forms.md#selection-controls) names an exception. Selected state in every single-choice menu and picker is a check mark at the end of the row (as Select), never a radio dot; navigation keeps the active background.
13. **Permissions in the UI.** Hide actions the principal cannot run. Disable with a tooltip only for a temporary blocker the user should discover — never for a permanent permission miss ([roles-and-permissions.md](https://github.com/qiick-io/app-ui/blob/develop/docs/roles-and-permissions.md#hide-vs-disable)).
14. **Confirm vs undo.** Easily reversible changes may commit and offer Undo on the success toast; hard-to-reverse, bulk, security-sensitive or irreversible work uses `ConfirmDestructiveDialog`. Never both ([destructive-actions.md](https://github.com/qiick-io/app-ui/blob/develop/docs/destructive-actions.md)).
15. **Copy and microcopy.** Sentence case for headings, buttons, tabs, menus and empty titles; plain error wording (what happened and how to fix it); clipboard through `@qiick/clipboard` with one success surface ([theme.md](https://github.com/qiick-io/app-ui/blob/develop/docs/theme.md#capitalisation-and-microcopy), [forms.md](https://github.com/qiick-io/app-ui/blob/develop/docs/forms.md), [notifications.md](https://github.com/qiick-io/app-ui/blob/develop/docs/notifications.md#copy-to-clipboard)).
16. **Links, search, lists.** Links navigate; buttons change state. External URLs use `@qiick/external-link` (localized new-tab disclosure). List search: `@qiick/use-debounced-search` (300 ms, 2 characters, URL seed, AbortSignal). Offset pagination for tables; infinite scroll only for media grids. Prefer measure-based overflow; `sm` (640px) when a viewport split is required ([page.md](https://github.com/qiick-io/app-ui/blob/develop/docs/page.md#links-vs-buttons), [list-page.md](https://github.com/qiick-io/app-ui/blob/develop/docs/list-page.md)).
17. **Focus, banners, session.** Overlays restore focus via `use-return-focus`; after destroying the invoker, move focus to the table status or next row. Page Alerts are durable on-screen conditions (one banner). Keep 419 → reload + toast; sensitive settings use Fortify step-up ([accessibility.md](https://github.com/qiick-io/app-ui/blob/develop/docs/accessibility.md), [notifications.md](https://github.com/qiick-io/app-ui/blob/develop/docs/notifications.md#banners-page-level-alert), [error-pages.md](https://github.com/qiick-io/app-ui/blob/develop/docs/error-pages.md)).
18. **Dates, numbers, mail.** UTC / ISO-8601 on the wire; `formatDateTime` / `formatRelativeTime` / `formatNumber` / `formatBytes` / `formatMoney` in the UI. Transactional mail: branded header, one CTA, text fallback, no marketing footers on security mail ([theme.md](https://github.com/qiick-io/app-ui/blob/develop/docs/theme.md#formatting-and-localization), [settings.md](https://github.com/qiick-io/app-ui/blob/develop/docs/settings.md#instance--mail)).

Standards drift checks F48, F49 and F50. A product exception needs `reason`, `decision` and `review_by` under `conventions.divergences.F48`, `F49` or `F50`.

## Dashboard and long forms

Dashboard widgets follow product needs. Use the shared KPI tile and compact empty panel where applicable. Every product also shows the admin-only instance health card last on the overview (app-ui `docs/dashboard.md`). Long forms use the shared unsaved-changes guard.

## Theme

Tokens come from the `@qiick/theme` registry item: one shared base (surfaces, the two-tone shell, text, borders) plus brand-only presets (Teal = Externa, Blue = Excubia, Rose = Signaculum). Each product imports one brand preset over the shared base and keeps the shared surface tokens. Translate UI copy through react-i18next in English, Italian and German. Use `@qiick/format` for locale-aware display formatting. This repo's preset: **Ottanio**.

## Account provisioning

Keep public registration disabled. Closed first-run setup renders the dedicated sign-in page. Products that invite members use the shared acceptance and credential enrollment flow. The Roles page is shared, with Signaculum's organisation access model recorded as a divergence. A released product that keeps Fortify registration until a later major documents `divergences.fortify-registration` (`reason`, `decision`, `review_by`); see [auth.md](../../docs/auth.md).

## Core pattern pages

| Pattern                                                          | Page                                                                                  |
| ---------------------------------------------------------------- | ------------------------------------------------------------------------------------- |
| App shell: two-tone sidebar, header, user menu, presence         | https://github.com/qiick-io/app-ui/blob/develop/docs/shell.md                         |
| Page: `PageLayout`, header actions, view tabs, segmented filters | https://github.com/qiick-io/app-ui/blob/develop/docs/page.md                          |
| List page: toolbar, selection bar, overflow, table, pagination   | https://github.com/qiick-io/app-ui/blob/develop/docs/list-page.md                     |
| Settings page: secondary nav, form, Save bar                     | https://github.com/qiick-io/app-ui/blob/develop/docs/settings.md                      |
| Forms: page vs drawer vs dialog, `Field`, selection controls     | https://github.com/qiick-io/app-ui/blob/develop/docs/forms.md                         |
| Date and time pickers                                            | https://github.com/qiick-io/app-ui/blob/develop/docs/date-picker.md                   |
| Detail page: record header, status, fields                       | https://github.com/qiick-io/app-ui/blob/develop/docs/detail-page.md                   |
| Auth pages and SSO                                               | https://github.com/qiick-io/app-ui/blob/develop/docs/auth.md                          |
| Error pages 403 / 404 / 500 / 503                                | https://github.com/qiick-io/app-ui/blob/develop/docs/error-pages.md                   |
| Empty, loading and recoverable error states                      | https://github.com/qiick-io/app-ui/blob/develop/docs/empty-states.md                  |
| Destructive actions                                              | https://github.com/qiick-io/app-ui/blob/develop/docs/destructive-actions.md           |
| API keys: storage, scopes, show-once secret, rotation, key list  | https://github.com/qiick-io/app-ui/blob/develop/docs/api-keys.md                      |
| Dashboard cards                                                  | https://github.com/qiick-io/app-ui/blob/develop/docs/dashboard.md                     |
| Charts and key numbers: KPI tiles, compositions, time series     | https://github.com/qiick-io/app-ui/blob/develop/docs/charts.md                        |
| Notifications: toasts, bell and drawer                           | https://github.com/qiick-io/app-ui/blob/develop/docs/notifications.md                 |
| Chat and Assistant                                               | https://github.com/qiick-io/app-ui/blob/develop/docs/chat-and-assistant.md            |
| Files grid                                                       | https://github.com/qiick-io/app-ui/blob/develop/docs/files-grid.md                    |
| Theme: tokens, presets, control scale                            | https://github.com/qiick-io/app-ui/blob/develop/docs/theme.md                         |
| Command palette and global search (Cmd/Ctrl+K)                   | https://github.com/qiick-io/app-ui/blob/develop/docs/command-palette.md               |
| Keyboard shortcuts and the ? help dialog                         | https://github.com/qiick-io/app-ui/blob/develop/docs/keyboard-shortcuts.md            |
| API and MCP reference links                                      | https://github.com/qiick-io/app-ui/blob/develop/docs/api.md#reference-and-mcp-clients |

## Optional pattern pages

Adopt one by adding its name (with its variant when it has variants) to `patterns` in `qiick-standards.json`, then re-running the sync. What an optional pattern is and how its page is written: https://github.com/qiick-io/app-ui/blob/develop/docs/optional/README.md

| Optional pattern                                           | Name in `patterns`                               | Page                                                                                |
| ---------------------------------------------------------- | ------------------------------------------------ | ----------------------------------------------------------------------------------- |
| Grouped view tabs with counts                              | `grouped-tabs:sub-menu`, `grouped-tabs:two-rows` | https://github.com/qiick-io/app-ui/blob/develop/docs/optional/grouped-tabs.md       |
| Inbox list: saved views, bulk actions, item detail         | `inbox-list:side-panel`, `inbox-list:full-page`  | https://github.com/qiick-io/app-ui/blob/develop/docs/optional/inbox-list.md         |
| Outbound webhook settings                                  | `outbound-webhooks`                              | https://github.com/qiick-io/app-ui/blob/develop/docs/optional/webhooks.md           |
| Resumable file uploads                                     | `resumable-upload`                               | https://github.com/qiick-io/app-ui/blob/develop/docs/optional/upload.md             |
| Sidebar filter, pinned and needs-attention entity lists    | `sidebar-entities`                               | https://github.com/qiick-io/app-ui/blob/develop/docs/optional/sidebar-entities.md   |
| Sidebar navigation with children: submenus, sections, tree | `sidebar-nav`                                    | https://github.com/qiick-io/app-ui/blob/develop/docs/optional/sidebar-nav.md        |
| Table cell details: lists inside table cells               | `table-cell-details`                             | https://github.com/qiick-io/app-ui/blob/develop/docs/optional/table-cell-details.md |
| Table density preference                                   | `table-density`                                  | https://github.com/qiick-io/app-ui/blob/develop/docs/optional/table-density.md      |
| Text preferences                                           | `text-preferences`                               | https://github.com/qiick-io/app-ui/blob/develop/docs/optional/text-preferences.md   |
| Timeline: ordered steps with status and chips              | `timeline`                                       | https://github.com/qiick-io/app-ui/blob/develop/docs/optional/timeline.md           |
| Sidebar organisation switcher                              | `org-switcher`                                   | https://github.com/qiick-io/app-ui/blob/develop/docs/optional/org-switcher.md       |
