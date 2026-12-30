> **Managed file.** Generated from qiick-io/app-ui standards. Do not edit in product repos; change `standards/` in app-ui and run the sync from your pinned app-ui ref.

# Backend conventions

How the five layers look in a qiick app. Each topic has a pattern page with its contract and app-ui starting point.

| Topic                                                  | Page                                                                          |
| ------------------------------------------------------ | ----------------------------------------------------------------------------- |
| Auth pages, 2FA, passkeys, SSO through Signaculum      | https://github.com/qiick-io/app-ui/blob/develop/docs/auth.md                  |
| Roles, permissions, policies, `<app>:sync-permissions` | https://github.com/qiick-io/app-ui/blob/develop/docs/roles-and-permissions.md |
| Error pages 403 / 404 / 500 / 503                      | https://github.com/qiick-io/app-ui/blob/develop/docs/error-pages.md           |
| REST API, OpenAPI, rate limits                         | https://github.com/qiick-io/app-ui/blob/develop/docs/api.md                   |
| API keys: storage, scopes, rotation, revocation        | https://github.com/qiick-io/app-ui/blob/develop/docs/api-keys.md              |
| Realtime: Reverb, channels, presence                   | https://github.com/qiick-io/app-ui/blob/develop/docs/realtime.md              |
| Security headers                                       | https://github.com/qiick-io/app-ui/blob/develop/docs/security-headers.md      |
| Logging and activity (audit) log                       | https://github.com/qiick-io/app-ui/blob/develop/docs/logging-and-audit.md     |
| AI backend: providers, tools, approvals                | https://github.com/qiick-io/app-ui/blob/develop/docs/ai-backend.md            |

## Requests and controllers

- Every write takes a `FormRequest` in `app/Http/Requests/<Area>/`: `Store<Model>Request`, `Update<Model>Request`, `Bulk<Model>ActionRequest`; shared rules live in `app/Http/Requests/Concerns/*Trait.php` (`ValidatesListPerPageTrait`, `ValidatesSearchQueryTrait`). `authorize()` checks the permission (or the policy); `rules()` validates the whole payload at the trust boundary.
- A controller method receives the request, builds a `*Data` DTO from `validated()`, calls one `*Action` (write) or `*Service` (read), and returns an Inertia page, a redirect with a flash message, or a `*Resource`. Index pages paginate on the server (`?page`, `?per_page`, `?sort`, `?search`).
- Wayfinder generates the frontend route helpers (`@/routes/...`, `@/actions/App/Http/Controllers/...`): never hard-code a URL in TypeScript.

## Permissions and policies

- Permissions are a string-backed `app/Enums/PermissionEnum.php` (`CanShowUsers = 'can-show-users'`, `can-<verb>-<resource>`), roles a `RoleEnum` (`super-admin`, `admin`, …), stored with `spatie/laravel-permission`.
- `php artisan <app>:sync-permissions` creates the missing permissions from the enum, grants new ones to `admin`, clears the permission cache and writes `resources/js/enums/permission-enum.ts`. `<app>:install` and `<app>:upgrade` run it; never seed permissions by hand.
- Route groups are gated with the `permission:<value>` middleware; record-level decisions (ownership, state) live in `app/Policies/*Policy.php`, called through `Gate::authorize()` or `authorize()`. `Gate::before` grants `super-admin` everything.
- The UI receives `auth.permissions` as a shared Inertia prop and hides what the user cannot do (`useCan()`); disable-with-tooltip is only for temporary blockers, never a permanent permission miss. The server check is the one that counts.

## API

Only when the spec asks for one: REST under `/api/v1`, `*Resource` responses, a hand-written OpenAPI file served at `/api/v1/openapi.json`, named rate limiters. List query params: `page`, `per_page` (cap 100), `sort` (`field` / `-field`), `search`, plus flat snake_case filters (no `filter[...]` nesting unless OpenAPI declares it). Require `Idempotency-Key` on create and other retryable writes (`qiick/laravel-http-basics`). Emit the IETF `RateLimit-Policy` and `RateLimit` fields (`ThrottleRequestsWithRateLimitHeadersMiddleware` from `qiick/laravel-http-basics`), and `Retry-After` on 429; `X-RateLimit-*` is deprecated for one minor. Details: https://github.com/qiick-io/app-ui/blob/develop/docs/api.md. API keys (hashed, `<resource>:(read|write)` scopes shared by REST and MCP, show-once secret, rotation). Show the server-computed effective access in the create drawer and on saved keys, using the intersection of scopes and the principal’s current permissions: https://github.com/qiick-io/app-ui/blob/develop/docs/api-keys.md

## Security

- `SetSecurityHeadersMiddleware` on the `web` group (CSP, `X-Frame-Options`, `X-Content-Type-Options`, `Referrer-Policy`, `Permissions-Policy`), configured in `config/security.php` or `config/http-basics.php`. **F56:** production HTTPS sends `Strict-Transport-Security: max-age=31536000` without `includeSubDomains` or `preload`; prefer the app header, or a host-level header when the app one is off, never both with different values ([security headers](https://github.com/qiick-io/app-ui/blob/develop/docs/security-headers.md), [operations F56](https://github.com/qiick-io/app-ui/blob/develop/standards/rules/security.md#f56-http-strict-transport-security)).
- The strict nonce CSP from `laravel-http-basics` needs a proxy that leaves scripts untouched: behind Cloudflare turn off Rocket Loader, Email Address Obfuscation, Zaraz / auto-injected analytics and Mirage, or pages render blank; verify after deploy that the login page's script tags keep `type="module"` and the nonce (Excubia incident, 2026-11-29). Details: https://github.com/qiick-io/app-ui/blob/develop/docs/security-headers.md
- Rate limiters for login, 2FA, passkeys and sensitive actions; `DB::prohibitDestructiveCommands(app()->isProduction())`; secrets stored encrypted (`encrypted` cast), never logged.
- Outbound URLs that users configure (OIDC issuers, webhooks) are SSRF-validated before the request.
- Pages of a signed-in person send `Cache-Control: no-store`, Inertia responses included, so neither the browser nor a proxy keeps a copy.
- Sign-in forms do not reveal accounts. A password reset request gets the same answer for a known, an unknown and a recently used email, and the mail is sent after the response or from the queue. In SSO-only mode every refused password gets the same answer, and a product's own Fortify callback returns null inside the time box of a wrong password.

## Logging and audit

- Every activity log event type has a label in every shipped locale, enforced by `ActivityEventLabelsTest` for the registry and by the runtime label guard across the Feature suite for events written by application and package code, including event names supplied through variables. Display a human-readable label for an unknown event and log the missing label.
- Every domain model a user can change uses `app/Traits/LogsApplicationActivityTrait.php` (`spatie/laravel-activitylog`: all attributes, only dirty, never empty), excluding secrets (`password`, `two_factor_*`, `remember_token`, key hashes).
- Log names: `default`, `auth`, `settings`, `ai`, plus one per domain area; `ip` and `user_agent` are added to every entry. The activity log is a page behind `can-show-activity-logs`.
- Application logs go to the stock `config/logging.php` channels (`stack` → `single` / `daily`, `stderr` in Docker). No personal data or secrets in log messages.
- CSV exports follow [RFC 4180](https://www.rfc-editor.org/rfc/rfc4180): every cell in double quotes, no escape character. Put an apostrophe before a cell that starts a formula (`=`, `+`, `-`, `@`, tab, CR, LF), and inside a cell after a semicolon, tab or line break when a formula start follows. Plain numbers stay as they are. Use one service for all exports, as `SafeCsvService` does.

## Realtime

Broadcasting is optional: `BROADCAST_CONNECTION=null` must leave the app fully usable. Events are `app/Events/*Event.php` with `ShouldBroadcastNow` and a stable `broadcastAs()`; channels are `App.Models.User.{id}` (private), `online` (presence) and `<resource>.{id}` (presence when people collaborate), each authorised in `routes/channels.php` with `is_active` checked. Details: https://github.com/qiick-io/app-ui/blob/develop/docs/realtime.md

## Permissions and API scopes

Use the [shared permission and API scope catalogue](https://github.com/qiick-io/app-ui/blob/develop/docs/permission-catalogue.md). Resolve effective permissions with `qiick/laravel-access` and authorize resources in product policies.

On a route that names no organisation, the organisation of an API key comes from its stored record. Never take it from a header or another value the client sends.

## Outbound webhooks

If the product adopts multi-endpoint webhook management, follow the [outbound webhook pattern](https://github.com/qiick-io/app-ui/blob/develop/docs/optional/webhooks.md). Use `qiick/laravel-outbound`, one product-owned event catalogue, and an explicitly registered policy for the package model.

## AI

AI writes are on by default: read and reversible write tools work out of the box (in-app with approval, over MCP with the tool's resource write scope), an env switch turns writes off; destructive and security tools are off by default and approved one call at a time, and security actions never reach MCP. Any valid resource scope opens the enabled MCP surface. Each tool checks the same resource scope as REST and the principal's current permissions at discovery and invocation. Every call is logged; tests fake the agent. Details: https://github.com/qiick-io/app-ui/blob/develop/docs/ai-backend.md

## Operations

- `GET /health/live` (process up, no I/O) and `GET /health/ready` (database, cache and queue reachable, `503` otherwise), outside auth, from `routes/health.php`.
- Every Artisan command of the app is in the `<app>:` namespace (`<app>:install`, `<app>:upgrade`, `<app>:sync-permissions`, `<app>:create-user`).
- Notifications to many people run in the queue: one job per event, dispatched after the commit. It reads people in batches, checks each person's access when it writes, and gives each notification a fixed id made from the event and the person, so a retry never notifies twice. Reference: `NotifyOrganisationUsersJob` in `instituta-core`.
