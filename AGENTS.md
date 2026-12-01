<!-- qiick-standards:begin. Generated from qiick-io/app-ui standards: do not edit inside this block, run the sync (see qiick-standards.json). -->

# qiick standards

These rules bind every agent and contributor in this repo from the first task. They are the same in every qiick repo (source: https://github.com/qiick-io/app-ui/tree/develop/standards), and CI fails when this block differs from the source. Rules for this repo only live outside this block; where they are more specific, they win. Starting a new qiick product: https://github.com/qiick-io/app-ui/blob/develop/docs/new-product.md.

## Stack

Every qiick app runs the same stack, so code, rules and registry items move between apps unchanged. A new app starts here; an existing app that differs converges on it, one PR per change. Steps from an empty repo to a green CI: https://github.com/qiick-io/app-ui/blob/develop/docs/new-product.md

### Runtime defaults

- **Database:** SQLite by default (install, tests, CI); MySQL 8 and PostgreSQL 17 supported and tested in CI. No vendor-specific SQL outside a driver check.
- **Queue:** the `database` driver by default; **Horizon** (`laravel/horizon`) when Redis is configured. Slow work (mail, AI, imports, webhooks) is a queued `*Job`.
- **Realtime:** **Reverb** (`laravel/reverb`) with `laravel-echo` + `pusher-js`; broadcasting is optional and the UI works without it (realtime badge grey).
- **Cache / session:** `database` by default, Redis when configured.
- **Locales:** `en`, `it`, `de` from the first commit: every UI string through `t('…')`, every key in all three locale files.
- **Self-hosting:** an app is installed with `composer create-project` and `php artisan <app>:install`, updated with `<app>:upgrade` (see the distribution rules).

### Frontend toolchain

**Vite+** (`vite-plus`: `vp dev`, `vp build`, `vp check` with Oxlint and Oxfmt), as the Laravel React starter kit ships it. excubia-app is the reference and sets the lint rules: an app that differs converges on it, never the other way round, and no app moves from Vite+ back to plain Vite, ESLint or Prettier. externa-core still runs ESLint + Prettier and moves to Vite+ in 1.5.0 (externa-core#609).

### Local development

A local PHP environment (Flock, Laravel Herd or Valet) serves the app at `https://<app>.test` and runs its database and Redis; `composer run dev` starts Vite, the queue worker and Pail. Nothing in a repo depends on one tool: PHP comes from `PATH` (or `PHP_BINARY`), Vite HTTPS from `VITE_DEV_SERVER_KEY` / `VITE_DEV_SERVER_CERT`, Reverb from `php artisan reverb:start`. No Sail or Docker for day-to-day work: Docker is the distribution image, not the dev environment.

- **One database per app**, named after it (`externa_core`, `excubia_app`). Local data is disposable: for a clean state, empty and re-seed it (`php artisan migrate:fresh --seed`); never create per-version or per-branch copies. Before dropping a database, check which `.env` files use it. Production databases only when the maintainer says so.
- **Clean up after a task.** Worktrees, clones, local sites or workspaces and extra databases are fine while a task needs them; when its PR is merged or the work is dropped, remove them (`git worktree remove`, unlink the site, drop the database) after checking for unpushed work.

**Details:** `.qiick/standards/stack.md`. Read it before bootstrapping an app, or adding, removing or upgrading a dependency, the lint / format setup or the quality-gate scripts.

## Code standard

Every file follows classic craftsmanship, including files nobody reads line by line: self-explanatory names, English documentation of _why_ and of domain invariants, clean structure with breathing room, and no duplication.

### Simplest thing that works

Stop at the first rung that holds: YAGNI, standard library, platform, installed dependency, one line, then the minimum code.

- No unrequested abstractions, dependencies or boilerplate. A new Composer or npm dependency needs the maintainer's OK.
- Deletion over addition. Boring over clever. Fewest files possible.
- Mark an intentional shortcut with a `ponytail:` comment that names the ceiling and the upgrade path.
- Never lazy about trust-boundary validation, data-loss prevention, security, accessibility, or anything explicitly requested.
- Non-trivial logic leaves one runnable check behind (a test).

### Current sources, not memory

Before writing framework or library code, or copying a component from an upstream registry (shadcn, AI Elements), read the current official page for the installed version. Training data and old copies go stale: until 2026-11-09 the registry's AI Elements were a superseded release, and nobody had compared them with the current pages. A file copied from upstream names its source page in its header comment, and the registry README records the source and date of every upstream item.

### Names: full words

- No single letters (`x`, `e`, `q`) and no abbreviations (`cfg`, `res`, `req`, `val`, `arr`, `tmp`, `idx`, `usr`, `ctx`, `def`, `cb`). Full words even at 30+ characters (`$collectionFieldDefinition`, `handleFormSubmissionError`).
- **Descriptive names:** a name says what the thing is or does, never a cryptic abbreviation, acronym or internal code (`handleF35()`, `processC26()`, `doStuff()`, `$mgr`). Standard protocol acronyms stay (`Http`, `Oidc`, `Uuid`, `Url`).
- `i`, `j`, `k` only as indices of tight numeric loops; prefer `foreach ($collectionItems as $collectionItem)`, `for...of`, `.map()`.
- **Booleans** (variables, columns, custom props, boolean-returning methods) start with `is`, `has`, `can` or `should` (`$isEmailVerified`, `canManageCollection()`, `shouldBroadcastImmediately`). Exempt: names fixed by a framework or library contract (see [Contracts](#contracts-never-break-them)).
- **Collections** use specific plurals (`$publishedArticles`) or explicit maps (`$usersIndexedById`), never `$data`, `$list`, `$arr`.
- **Every class kind keeps its role suffix,** in products and packages alike: `*Service`, `*Action`, `*Event`, `*Enum`, `*Trait`, `*Middleware`, `*Command`, `*Contract` for interfaces, and `*Controller`, `*Data`, `*Job`, … (decision of 2026-11-29). Only Eloquent models use bare nouns. The full table is in the details.
- **Spelling: `organisation`**, never `organization`, in class, method, variable, column, config and translation-key names and in our own prose (`organisation_id`, `OrganisationService`). A name fixed by a framework or library contract keeps its upstream spelling.
- **Never rename framework or package scaffolding:** files native to Laravel or published by a package keep their upstream names: Fortify actions (`app/Actions/Fortify/*`), starter-kit files (`HandleInertiaRequests`, `HandleAppearance`, `app/Concerns/*`), default service providers, vendor-published files (Spatie, Horizon, Telescope, Pennant, Passport), and frontend primitives (`shadcn/ui` files in `components/ui/`). They are listed in the repo's `tests/Arch/naming-architecture.php`, never renamed.

### Architecture: five layers

1. **Thin controllers.** At most the 5 resource methods or one `__invoke`, about 10 to 15 lines each, doing three things: receive a typed `*Request`, call an `*Action` / `*Service` with a `*Data` DTO, return a `*Resource`, JSON or an Inertia page. No business logic, no `DB` facade.
2. **Domain layer.** Writes in `app/Actions/*Action.php`, orchestration and reads in `app/Services/*Service.php`, typed `readonly` DTOs in `app/Data/*Data.php` instead of `array<string, mixed>` between controllers, actions, services and jobs.
3. **Clean models.** Relationships, `casts()`, accessors / mutators, scopes (or an `app/Builders/*Builder.php`), table constants. Never HTTP calls, disk or S3 work, or multi-step orchestration in a model.
4. **Authorization in Policies**, called through `Gate::authorize()` or a FormRequest `authorize()`, not scattered checks.
5. **One domain for every surface.** The Inertia UI, the REST / GraphQL API, MCP / AI tools and the CLI call the same `*Action` and `*Service` classes; domain logic is never duplicated per surface.

The Pest architecture test (`tests/Arch/NamingArchitectureTest.php`) enforces the suffixes, readonly DTOs, `declare(strict_types=1)`, no debugging helpers, no `env()` outside `config/`, no `DB` facade in controllers, and at most five public methods per controller (existing debt ratcheted in `naming-architecture.php`).

### Formatting

- Curly braces on every `if`, `else`, `for`, `foreach`, `while`, `do`. No single-line braceless control statements.
- A blank line before and after control-flow blocks (`if`, `return`, `for`, `foreach`, `while`, `switch`, `try`, `throw`); ESLint `@stylistic/padding-line-between-statements` and Pint enforce it where configured.
- `declare(strict_types=1);` in every PHP file you write or touch.
- No `dd`, `dump`, `ray`, `var_dump`, `console.log` left behind. No `env()` outside `config/`.
- Strict DRY: extract shared validation rules, scopes, DTO shapes and UI primitives instead of copying blocks.

### Size: a tripwire, not a score

- A frontend file holds at most **600** lines of code and a function (component, hook) at most **300**; blank lines and comments do not count, so documentation never pushes a file over. Generated Wayfinder output (`resources/js/actions`, `routes`, `wayfinder`) and `components/ui` are excluded.
- The limits exist because the fleet grew dozens of god components nobody planned. They catch that shape of problem; they do not measure quality, and a file under them is not fine for that reason.
- `max-lines` and `max-lines-per-function` are ratcheted warnings, never errors: today's outliers are listed in `qiick-lint-baseline.json` and a new one fails. An honest exception is baselined with `--update` and its reason in the PR. The ratchet counts files and functions over the limit, not lines, so a listed file can still grow: when you touch one, move code out, not in.

### Documentation (English PHPDoc / JSDoc)

This replaces the "comment only exceptionally complex logic" default of Laravel Boost and similar guidelines.

- **Class, component and hook docblock** (mandatory): the unit's responsibility and why it exists.
- **Method and function docblock** for what the signature cannot say:
    1. Array shapes and generics for PHPStan / Larastan (`@param array{title: string, slug: string} $validatedPayload`, `@return Collection<int, CollectionItem>`).
    2. Side effects: queued jobs, dispatched events, filesystem / S3 writes, external HTTP calls.
    3. Business invariants, why a guard exists, `@throws` conditions.
- No noise that restates the code (`// set loading to true`).
- **Comments never cite private design docs** (the maintainer's knowledge base, internal briefs, chat threads or review transcripts): readers of a public repo cannot open them. Write the reason itself in the comment; a link to a public issue, pull request or official upstream page is fine.

### Contracts: never break them

1. **Migrations freeze at the first stable release** (decision 2026-11-20). A stable release is a `v<major>.<minor>.<patch>` tag with no pre-release suffix (`v1.0.0` yes; `v1.0.0-beta.3`, `-rc.1` no). Until then, edit the `create_…` migration of the table (anyone with a local database runs `migrate:fresh --seed`); fold any `add_…` / `alter_…` / `drop_…` migrations accumulated during the betas into those `create_…` migrations so 1.0 ships one migration per table; beta release notes warn that an upgrade may need a fresh database. After the first stable tag, migrations are forward-only: never edit, rename or delete one in `database/migrations/` (existing self-hosted installs would no longer upgrade); a schema or stored-data change is a new migration with a safe backfill. The reusable `migrations-frozen.yml` passes with no stable tag (ignoring `origin/main`, pre-release tags and any `.frozen` baseline); once a stable tag exists it fails when a migration on `main`, on the latest _stable_ tag or in `database/migrations/.frozen` changes.
2. **Framework method contracts keep their names** (no `is` / `has` prefix forced on them): `FormRequest::authorize()`, Policy methods (`viewAny`, `view`, `create`, `update`, `delete`, `restore`, `forceDelete`), `Rule::passes()` / `ValidationRule::validate()`, `broadcastWhen()`, `shouldQueue()`.
3. **Native and library props keep their names:** `disabled`, `required`, `checked`, `open`, `defaultOpen`, `readOnly`, `asChild`, `modal`, `preserveScroll`, `preserveState`, `replace` (DOM, React, Radix / shadcn, Inertia). The prefix rule applies only to our own props and state.
4. **Wire formats stay stable** when a PHP class is renamed: REST JSON keys, GraphQL type and field names, webhook payloads, `broadcastAs()` names, Inertia page paths, named routes, morph maps (`Relation::enforceMorphMap`), queued job class names. Enum backing values stay identical.
5. **Convention-driven directories** (`app/GraphQL/`, `app/Ai/`, MCP tools) keep the names their resolver expects unless the resolver mapping changes in the same PR.
6. **Mechanical renames and behaviour changes never share a PR.** Land the `git mv` + import updates first with green tests, then extract or change logic in a separate PR.

**Details:** `.qiick/standards/code.md`. Read it before creating or renaming a file, class, enum, job, command or other PHP / TypeScript unit.

## graphify

When this workspace has `graphify-out/graph.json`:

- For codebase or architecture questions, first run `graphify query "<question>"` (or `graphify path "<A>" "<B>"` / `graphify explain "<concept>"`). These return a scoped subgraph, usually much smaller than `GRAPH_REPORT.md` or raw grep.
- If `graphify-out/wiki/index.md` exists, navigate it instead of reading raw files.
- Read `graphify-out/GRAPH_REPORT.md` only for broad architecture review or when query/path/explain do not surface enough context.
- After modifying code files, run `graphify update .` (AST-only, no API cost). Do not run it for doc-only or config-only changes with no code edits.
- If `graphify-out/graph.json` does not exist, skip the above; do not invent a graph.

`graphify-out/` is local and never committed; the graph is rebuilt by local git hooks (`graphify hook install`), and the merge-driver line that command writes to `.gitattributes` must not be committed.

## Backend conventions

How the five layers look in a qiick app. Each topic has a page with the externa-core (or excubia-app) files to copy; read it before touching that area.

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

### Requests and controllers

- Every write takes a `FormRequest` in `app/Http/Requests/<Area>/`: `Store<Model>Request`, `Update<Model>Request`, `Bulk<Model>ActionRequest`; shared rules live in `app/Http/Requests/Concerns/*Trait.php` (`ValidatesListPerPageTrait`, `ValidatesSearchQueryTrait`). `authorize()` checks the permission (or the policy); `rules()` validates the whole payload at the trust boundary.
- A controller method receives the request, builds a `*Data` DTO from `validated()`, calls one `*Action` (write) or `*Service` (read), and returns an Inertia page, a redirect with a flash message, or a `*Resource`. Index pages paginate on the server (`?page`, `?per_page`, `?sort`, `?search`).
- Wayfinder generates the frontend route helpers (`@/routes/...`, `@/actions/App/Http/Controllers/...`): never hard-code a URL in TypeScript.

### Permissions and policies

- Permissions are a string-backed `app/Enums/PermissionEnum.php` (`CanShowUsers = 'can-show-users'`, `can-<verb>-<resource>`), roles a `RoleEnum` (`super-admin`, `admin`, …), stored with `spatie/laravel-permission`.
- `php artisan <app>:sync-permissions` creates the missing permissions from the enum, grants new ones to `admin`, clears the permission cache and writes `resources/js/enums/permission-enum.ts`. `<app>:install` and `<app>:upgrade` run it; never seed permissions by hand.
- Route groups are gated with the `permission:<value>` middleware; record-level decisions (ownership, state) live in `app/Policies/*Policy.php`, called through `Gate::authorize()` or `authorize()`. `Gate::before` grants `super-admin` everything.
- The UI receives `auth.permissions` as a shared Inertia prop and hides what the user cannot do (`useCan()`); the server check is the one that counts.

**Details:** `.qiick/standards/backend.md`. Read it before adding or changing an API, security headers or rate limits, activity logging, broadcasting, AI tools, health endpoints or Artisan commands.

## Fleet conventions

One answer per topic for every qiick package and product (decision of 2026-11-24): where two repos solve the same problem, they solve it the same way. A repo that differs writes the exception down with its reason; an unwritten difference is a defect. `F<n>` is the convention's id in the decision and in the checks.

- **F1 Config:** `config/<package>.php` is published with every nested key present; a key missing from an older published copy takes the shipped default; a value present but invalid stops the boot with an error that names the key.
- **F2 `<package>:check`:** every package has one; it validates the config and the environment and exits non-zero, for the deploy pipeline; data-dependent failures print the exact fix command and `UPGRADING.md` lists the clean-up before that release.
- **F3 Off means off:** a feature switched off in config registers nothing: no route, listener, binding, schedule or migration.
- **F4 No static state:** no mutable `static` property or variable; per-request data in `scoped` bindings, so Octane and queue workers start each request and job clean.
- **F5 Events** end with `Event`, in the past tense (`WebhookSignedEvent`).
- **F6 Commands** are `<package>:<verb>` (one namespace, kebab-case verb); every command that deletes has `--dry-run`.
- **F7 Environment variables** a package reads carry its prefix (`HTTP_BASICS_`, `MCP_OAUTH_`).
- **F8 Columns:** `public_id` UUID for anything that leaves the database, `metadata` JSON, `schema_version` for versioned rows, UTC timestamps, `dateTime` for every date column (never MySQL `TIMESTAMP`), `organisation_id` lowercase UUID, index names within 63 characters, binary NO PAD collation for case-sensitive identifiers, and an index on every foreign key.
- **F9 Retention:** data that expires has a prune command scheduled at least daily with `onOneServer()`, deleting in chunks, with `--dry-run`.
- **F10 Logs:** structured context with the same keys everywhere (`request_id`, `organisation_id`, `public_id`), snake_case; never personal data or secrets.
- **F11 Errors:** one JSON error shape (`message`, `error`, optional `errors`) and one fleet registry of `error` codes in app-ui (`standards/error-codes.json`), without collisions.
- **F14 Test fakes** for products ship in the package's `Testing` namespace (`src/Testing/`).
- **F12 Package files:** `docs/public-api.md` (with its test and the deprecation policy), `docs/security-checklist.md` mapped to tests, `docs/decisions/YYYY-MM-DD-<slug>.md`, `UPGRADING.md` per version, `CHANGELOG.md` with compare links, `docs/dependencies.md`.
- **F13 Release order:** a package is released after the packages it depends on; a `1.x` (pre-releases included) never depends on a `0.x`, and a stable release never on a pre-release.
- **F18 Products** share one structure: `docs/beta-readiness.md` (the fleet checklist), `<app>:install` and `<app>:upgrade`, SQLite by default in `.env.example`, tests pinned to an in-memory database, and the package adoption table.
- **F35 Upgrade clear-first config cache:** `<app>:upgrade` never trusts a config cache it did not build: clears first, re-checks before migrate, never rebuilds `config:cache` (deploy pipeline does), never relays child output, then `queue:restart` (separately divergible from F18).
- **F25 Strict Laravel:** products boot with strict models, destructive commands prohibited and HTTPS forced in production, immutable dates and the password defaults; every PHP repo's tests stop stray HTTP requests and processes.
- **F27 Public APIs:** an API is versioned in its path (`/api/v1`), described by a hand-written OpenAPI file that a test compares with the routes, answers errors in the F11 shape, and retires a version only after announcing it with `Deprecation` and `Sunset` headers.
- **F39 OpenAPI 3.1:** every OpenAPI file declares `openapi: 3.1.x` (JSON Schema 2020-12, never 3.0 or Swagger 2.0), and conformance C26 matches it with the routes in both directions: no route missing from the file, no documented operation without a route.
- **F28 UI quality:** a product with a UI calls the shared `ui-quality` and drift checks, and proves its screens in a browser test in light and dark.
- **F15–F17** (repository settings, labels and project, agent rules) are in the repository rules. **F19–F24, F26, F29–F34, F36–F38 and F40–F42** (security, supply chain, privacy, EU regulations and operations) are in the security, data and operations rules; **F43–F46** (governance files, licensing, reviews and docs, periodic cross-review) in the repository rules.

With a `conventions` object in `qiick-standards.json`, `app-ui-drift / standards` runs the static checks of these rules; an exception is a `conventions.divergences` entry with `reason`, `decision` and `review_by`.

**Details:** `.qiick/standards/conventions.md`. Read it before adding or changing a package's config, commands, events, migrations, logging, error codes, retention, test fakes, docs files or Composer requirements, preparing a release, changing a product's install or beta checklist, changing the app's service providers or test setup, an HTTP API or a product's UI checks, or writing down an exception to a fleet convention.

## Personal data erasure

GDPR erasure across qiick packages and products: one eraser of the same shape in every package that holds personal data, and one resumable orchestrator in each product. There is no shared interface package. A formal interface may be added later, but only additively. Binding decision: `knowledge/decisions/2026-11-24-fleet-erasure-and-cimd` (the maintainer, 2026-11-24).

- **Packages:** `final class Qiick\<Package>\Erasure\<Package>Eraser` with `erase(string $userId, string $userPublicId, string $mode, array $publicIds = [], array $identifiers = [], ?string $organisationId = null, bool $dryRun = false): ErasureReport`. It must be idempotent, use one transaction per package, never delete the user row, and put no personal data in reports, events, logs or exception messages. The suite in `tests/Erasure/`, synced once the package sets `"erasure": true`, proves E1–E14.
- **Products:** user deletion goes only through the erasure orchestrator, which writes a resumable `erasure_requests` row first and runs the erasers in the standard order. The fleet conformance check C17 proves it. Nothing else calls an eraser or `PrincipalDirectory::eraseUser()`.

**Details:** `.qiick/standards/erasure.md`. Read it before writing or changing an eraser, a package store that holds personal data, a user deletion path, the erasure orchestrator or tests/Erasure.

## Users

Every qiick product keeps its own `users` table, but the columns that carry security stay the same shape in every product (the maintainer, 2026-12-01; baseline in `knowledge/decisions/2026-11-19-fleet-core-schema`). Groups, memberships and roles are not part of this page: they live in `qiick/laravel-access`.

- **Email:** stored lower-case and trimmed by `App\Traits\NormalisesUserEmailTrait` (synced, do not edit) on the user model, and unique case-insensitively in the database on every engine, so no write path (a FormRequest, an SSO or LDAP sync, a seeder) can create `Mario@x.it` next to `mario@x.it`. Fortify runs with `lowercase_usernames => true`.
- **Shape:** copy the columns from the migration stub `standards/php/users/0001_01_01_000000_create_users_table.php` in app-ui; product-only columns are free. Conformance C1, C78 and C79 prove the migrated table.

**Details:** `.qiick/standards/users.md`. Read it before creating or changing the users table, its migration, the User model, user factories or seeders, sign-in, registration, SSO or directory provisioning.

## Testing

- Pest for PHP (`*Test.php`), Vitest or `node:test` for TypeScript / scripts. Test behaviour, not private structure.
- Every behaviour change adds or updates a test that fails without the change. Pure copy, styling or layout changes need none.
- Never delete, skip or weaken an existing test to get green; ask the maintainer first.
- No real network, AI provider or external process in tests: `Http::fake()`, `Process::fake()`, recorded fixtures, fake providers.
- Use model factories (and their states) for test data.
- UI flows that only a browser proves (navigation, dialogs, keyboard, focus) get a Pest browser test (`tests/Browser`, `pestphp/pest-plugin-browser`) where the repo has the plugin; check light and dark.
- `tests/Arch/NamingArchitectureTest.php` stays green. A new class satisfies its role suffix; scaffolding is listed in `tests/Arch/naming-architecture.php`, never renamed.
- Run the narrowest tests while iterating (`--filter`, a file path), and the repo's full quality gate (listed in its own section) before every push.

## Git, commits and pull requests

- **English everywhere in the repo:** code, comments, docs, commit messages, issues, pull requests.
- **Conventional Commits:** `type(scope): summary` in the imperative, lower case, no trailing period. Types: `feat`, `fix`, `refactor`, `perf`, `docs`, `test`, `chore`, `ci`, `build`, `security`. `!` or a `BREAKING CHANGE:` footer for breaking changes. commitlint checks PR titles in CI through the reusable `qiick-io/app-ui/.github/workflows/pr-title.yml` (check `pr-title / commitlint`), which every repo calls on `pull_request` with the `edited` type.
- **One issue, one branch, one pull request.** Branch from `develop` as `<type>/<issue>-<kebab-slug>` (`feat/42-project-registration`). Never commit directly to `develop` or `main`.
- Pull requests target `develop` and are **squash-merged**, so the PR title becomes the commit: make it a valid Conventional Commit. The body says what changed, why, and `Closes #<issue>`.
- **Every issue and pull request gets its metadata when it is created:** assignee (the maintainer), labels from the repo's set, the milestone of the release it belongs to, and the repo's GitHub project when it has one.
- **Branch protection** (every public repo): `develop` and `main` change only through a pull request with green required checks; admins are not exempt. When a PR is behind its base, update the branch (`gh pr update-branch`) and wait for the checks again. `main` takes **merge commits** only (a ruleset): release PRs, and the merge of `main` back into `develop` after a tag, which is a pull request too.
- **Reviews** label every comment with Conventional Comments (`suggestion (non-blocking): …`, `issue (blocking): …`; F45 in the repository rules).
- Never force-push a shared branch, never `--no-verify`, never `--admin` or any branch-protection bypass.
- No attribution or `Co-authored-by` trailers for tools or agents.
- Never commit `.env`, secrets, tokens, personal phone numbers or email addresses; only `.env.example`.
- Nothing personal in tracked files: no absolute local paths (`/Users/…`), no one's own editor or agent configuration (keep it in `.gitignore`), and "the maintainer" instead of people's names in code, comments and docs. Describe what code does rather than which product it imitates; naming a product is fine where it is an integration (an importer, a compatible endpoint).
- Ask the maintainer before: a new dependency, anything outside the issue's scope, repo settings (branch protection, required checks, secrets), paid services or accounts.

## Repository settings and agent rules

Every qiick repo is configured the same way, so a check name, a label or a merge button means the same thing everywhere (fleet conventions F15–F17, decision of 2026-11-24), and presents itself the same way to contributors and auditors (F43–F46, decisions of 2026-11-29).

- **F15 Settings:** default branch `develop`; `develop` and `main` protected the same way (pull request, required checks with the same names on both, "up to date" on, admins included, no force push or deletion); squash merge with the PR title as the commit, merge commits for `main`, no rebase merge; head branches deleted after merge; every action and reusable workflow pinned by full commit SHA with the version in a comment.
- **F16 Labels and project:** the fleet label set (`priority:P0`–`priority:P3`, `security`, `schema`, `documentation`, `bug`, `enhancement`, …) exists in every repo, and every repo is linked to its GitHub project.
- **F17 Agents** working in a repo:
    - watch CI at most once every 3 minutes, never in a tight loop;
    - never `pkill` / `killall`: stop only processes you started, by PID;
    - read the `.env` in use before every `migrate` (which connection, which database), and only ever migrate the database of your own worktree;
    - run `gh` as the maintainer's account (`gh auth status` shows it active) and never as a second account logged in on the machine;
    - no `Co-authored-by` or other attribution trailers (see the git rules).
- **F43 Governance and OpenSSF Best Practices:** every public repo has `GOVERNANCE.md`, `CODE_OF_CONDUCT.md` (Contributor Covenant 2.1) and `CONTRIBUTING.md` from `standards/templates/`, and holds the [OpenSSF Best Practices](https://www.bestpractices.dev) **passing** badge in its README (silver is the next goal); the badge level is checked in review.
- **F44 REUSE / SPDX licensing:** every repo has a `REUSE.toml` that gives every file a copyright and an SPDX licence (a file's own header wins), annotates every copied upstream file with its own licence, keeps its licence texts in `LICENSES/`, and passes `reuse lint` in CI through the reusable `reuse.yml`.
- **F45 Reviews and docs:** review comments follow [Conventional Comments](https://conventionalcomments.org) (`praise:`, `nitpick:`, `suggestion:`, `issue:`, `todo:`, `question:`, `thought:`, `chore:`, `note:`, with `(blocking)` or `(non-blocking)`); the `docs/` index (`docs/README.md`) is organised by [Diátaxis](https://diataxis.fr) into **Tutorials**, **How-to guides**, **Reference** and **Explanation**; the `security` commit type is accepted by `pr-title / commitlint`.

- **F46 Periodic cross-review:** every qiick repo gets a read-only review on a daily rotation by the Reviewer bot, run by two different model families, covering code quality, naming, comments, the app-ui standards and security smells; findings go to the coordinator, who opens the issues. The security packages also get a weekly review by a frontier model.

`scripts/check-repo-settings.mjs` in app-ui checks F15 and F16 through `gh api`; F15's action pins are also checked in the repo itself by the conventions check, and F43–F45 by the conventions check where they are files.

**Details:** `.qiick/standards/repository.md`. Read it before changing repository settings, branch protection, labels or a workflow's `uses:` pins, writing agent instructions for a repo, changing GOVERNANCE.md, CODE_OF_CONDUCT.md, CONTRIBUTING.md, REUSE.toml or licence headers, reviewing a pull request, restructuring docs/, or changing the periodic review rotation.

## Security, data and operations

Operations rules F19–F24, F26, F29–F34, F36–F38 and F40–F42 cover vulnerability reporting, secrets, migrations, backups, releases and their provenance, observability, privacy, the EU regulations a product must meet, incident response and security verification. F25, F27, F28, F35 and F39 are in the conventions rules, F43–F46 in the repository rules.

- **F19 Security policy:** every repo has a `SECURITY.md` (supported versions, how to report, response time) and GitHub private vulnerability reporting switched on, because the policy sends reporters there.
- **F20 Secrets runbook:** every product has `docs/runbooks/secrets.md`: each secret of `.env.example` and each key file, where it lives, who rotates it, how, what the rotation breaks, and what to do after a leak.
- **F21 Expand / contract:** after the first stable release a schema change never breaks the code of the release before it. Add first (expand), move the data, switch the code, and drop or rename only in a later release (contract), with a `contract:` comment naming the release that stopped using the column.
- **F22 Backup and restore drill:** every product documents what is backed up and how to restore it in `docs/runbooks/backup.md`, and records a restore drill there before its first stable release and at least every quarter after it.
- **F23 Signed release tags:** the maintainer creates release tags locally with `git tag -s`; the release workflow runs `signed-tag / verified`, which fails unless GitHub shows the tag as Verified, and every publishing job needs it.
- **F24 Supply chain:** lock files committed in products; `composer audit` and `npm audit --omit=dev --audit-level=high` on every PR and every night; Dependabot for Composer, npm and GitHub Actions; every accepted advisory written down with a reason and a date; release artefacts (Docker images, archives) carry a build provenance attestation.
- **F26 Observability with Excubia:** every product requires `qiick/excubia-core` (not `--dev`), keeps an `excubia.json`, schedules `excubia:check` daily, and serves `/health/live` and `/health/ready`; pushing to an `excubia-app` is the operator's choice, configured only through `EXCUBIA_APP_URL` and `EXCUBIA_APP_TOKEN`.
- **F29 Privacy:** every product keeps `docs/privacy.md`: the personal data it stores (table and column), why, for how long, which processors and outbound destinations receive any of it, and how a person's data is exported and erased. No telemetry, ever, unless the operator turns it on.
- **F30 Runbooks:** every product keeps `docs/runbooks/deploy.md` (deploy, upgrade and rollback) and `docs/runbooks/incident.md` (first steps, who to tell, what to write down afterwards), next to the secrets and backup runbooks.
- **F31 Security discovery:** every deployed product and the three marketing sites serve an RFC 9116 `/.well-known/security.txt` with a private reporting contact, an expiry within a year, `Preferred-Languages: en, it`, and a policy link.
- **F32 Code scanning:** public `qiick-io` repositories run CodeQL and OpenSSF Scorecard weekly and on pushes to `develop`. They use standard hosted runners, display a Scorecard badge and report to GitHub code scanning. PHP uses PHPStan at max and the existing checks.
- **F33 Release inventory:** every GitHub release attaches a CycloneDX SBOM. Release artefacts that already carry build provenance also carry an SBOM attestation.
- **F34 ASVS 5.0 L2:** every product uses `docs/asvs.md` as its security checklist. Record a status and evidence for every OWASP ASVS 5.0.0 Level 1 and Level 2 requirement, including why an item does not apply and which qiick package owns any inherited control.
- **F36 Build provenance (SLSA):** every repo's GitHub release calls `release-sbom.yml` from a job on `release: published` that grants `contents`, `id-token` and `attestations: write`; the workflow builds the SBOMs and a source archive from the signed tag in a read-only job, attests them in a job that only signs, publishes them in a job that only writes assets, and verifies the published copies with `gh attestation verify`.
- **F37 GDPR records, privacy by default and export** (_required before the first stable release_): `docs/privacy.md` also holds the **Records of processing** (GDPR Art. 30) and **Privacy by default** (Art. 25) sections, and a person's data is exported by one `<Package>Exporter` per package that mirrors its eraser, run by the product's export orchestrator, which serves the access (Art. 15) and portability (Art. 20) answers from it.
- **F38 EU Cyber Resilience Act** (_required before the first stable release_): `SECURITY.md` declares the support period (an end date per supported line) and a **Security updates** section (free, separate security releases, how users are told); every repo attaches an SBOM to its releases (F33, F36) and handles vulnerabilities as F19 and F41 say.
- **F40 AI Act and accessibility statements** (_required before the first stable release_): every product publishes `docs/accessibility-statement.md` (EAA / EN 301 549, from the WCAG 2.2 AA checks of the UI rules); a product with AI features also publishes `docs/ai-transparency.md` (EU AI Act Art. 50: what is AI-generated, which provider, what the operator must tell users).
- **F41 CVE for every advisory:** a published security advisory carries a CVE ID, assigned under the CVE counting rules by GitHub (a CNA) or the relevant CNA before the advisory is published; `SECURITY.md` says so, and the security-release procedure below has the step.
- **F42 OWASP API Top 10 and CWE Top 25:** every product keeps `docs/security-traceability.md`, one row per OWASP API Security Top 10 2023 risk and per 2025 CWE Top 25 weakness, with a status and the test or control that covers it.

With a `conventions` object in `qiick-standards.json`, the standards drift check runs the static checks of F19, F20, F22–F24, F26, F29, F30, F34, F36–F38 and F40–F42; the checks of the rules marked _required before the first stable release_ fail once the CHANGELOG has one, and `--all` lists them before that. **F36–F45 are staged:** their findings are warnings until the repo lists the id in `conventions.adopted` (`"adopted": ["F36", "F41"]`), and errors for every repo from 2027-03-01, so a standards pin bump never fails on a convention it did not set out to adopt; `migrations-frozen / migrations-frozen` checks F21; `scripts/check-repo-settings.mjs` in app-ui checks that private vulnerability reporting is on and that every published advisory has a CVE ID (F41). An exception is a `conventions.divergences` entry like any other convention.

**Details:** `.qiick/standards/operations.md`. Read it before writing or changing SECURITY.md, an ASVS assessment, a security advisory or security release, the privacy page or a data export, an accessibility or AI transparency statement, the security traceability page, a secret, a runbook, a migration that drops, renames or changes a column or table, a backup, a release tag or release workflow, a dependency or an audit exception, monitoring or health endpoints, or anything that stores or sends personal data.

## Releases: never without the maintainer

`develop` is the integration branch. `main` holds releases only.

Agents may, when asked for a release:

- open a `develop` → `main` release pull request with a full body (changelog, included PRs), then **stop**.

Agents must not, unless the maintainer explicitly says so in this conversation:

- merge a release pull request or anything into `main` / `release/*`;
- bump versions, create tags (`vX.Y.Z` or any other), run `gh release create` or publish a GitHub Release;
- push to `main` / `master` / `release/*`;
- publish packages (Packagist, npm) or images (Docker Hub, GHCR);
- change repository visibility.

How a release goes, for reference: release PR → the maintainer merges it with a **merge commit** (never squash: `main` must stay an ancestor of `develop`) → the maintainer signs the tag `vX.Y.Z` on the merge commit on their own machine (`git tag -s`) and pushes it, and `signed-tag / verified` confirms GitHub shows it Verified (F23) → GitHub Release titled exactly with the tag, listing the included PRs → `main` is merged back into `develop` through a pull request, also with a merge commit.

**Details:** `.qiick/standards/release.md`. Read it before preparing a release PR or the CHANGELOG, bumping a version, or asking for required checks.

## Automated checks

Machines enforce these in CI; keep them green, and never silence one to get green. Fix the new finding; a baseline only shrinks.

- **PHP quality floor:** PHPStan (Larastan) at level **8** at least in apps and **`max`** in packages; the level never drops and `phpstan-baseline.neon` only shrinks. Apps run Pest with line coverage in CI and fail below the committed `coverage-floor.txt`, which only rises; packages keep a fixed minimum per path. Both run in the reusable `php-quality.yml`.
- **Fleet conformance:** every core-hardening decision ships with a check in `tests/Conformance` (synced from the pack). The suite runs on a freshly migrated database; engine-dependent checks need PostgreSQL and MySQL via the reusable `conformance.yml`. A product skips a check only with a `divergences` object (`reason`, `decision`, `review_by`). Catalogue: [`standards/CONFORMANCE.md`](../CONFORMANCE.md).
- **Package compatibility matrix:** every qiick Composer package shares one Laravel / PHP matrix (`standards/package-matrix.json`, reusable [`package-matrix.yml`](../../.github/workflows/package-matrix.yml)): PHP 8.4 / 8.5 × Laravel 12 / 13 × `lowest` / `stable`, plus the database targets (SQLite, MySQL 8.4, MariaDB 11.4 LTS, PostgreSQL 17, digest-pinned). A package with a higher minimum PHP version excludes unsupported versions through the workflow input. Adding a major is an app-ui release packages adopt on the next pin bump; dropping one is a **major** for each package. With `"package": true` in `qiick-standards.json`, the standards check fails when CI does not call the workflow and expand both outputs with `fromJSON`. Docs: [`docs/package-matrix.md`](../../docs/package-matrix.md).

**Details:** `.qiick/standards/checks.md`. Read it before fixing a failing check, adding or changing a GitHub Actions workflow, or touching a baseline, `knip.json`, a ratchet, the conformance suite or the strict-model setup.

## Self-hosted app distribution

For apps a customer installs (not for Composer packages, which ship with plain `composer require` / `update`). externa-core is the reference implementation. In short: install with `composer create-project qiick/<app>` and `php artisan <app>:install`, update with `php artisan <app>:upgrade` (never `create-project`).

**Details:** `.qiick/standards/distribution.md`. Read it before changing install, upgrade, the Docker image, the release workflow, the docs pages or Packagist metadata.

## UI (qiick app UI)

No agent invents a layout, a component, a colour or a component position in a qiick app. The only exceptions are explicit overrides (rule 2).

### Before any UI change

Patterns come in two tiers. **Core** patterns bind every qiick app. **Optional** patterns are accepted solutions that bind only the apps that adopt them, by listing them in `qiick-standards.json` `patterns`. Optional patterns adopted in this repo: none.

1. Find the pattern in the tables in the details and read its page: each one names the registry items, and the reference app files where they are not in the registry yet.
2. Install it from the `@qiick` registry with `npx shadcn add @qiick/<name>`; do not rewrite it. The registry list: https://github.com/qiick-io/app-ui/blob/develop/registry/README.md
3. If the registry does not have it yet, copy it from the reference app the page names, file by file.
4. When a screen needs what an optional pattern solves and this app has not adopted it, ask the maintainer to adopt it (add it to `patterns`). Do not build a variant of your own.
5. If no core or optional pattern fits, **stop and ask the maintainer**. A new solution is proposed in app-ui as an optional pattern, never designed inside one app.

### Hard rules

1. **Source of truth.** The `@qiick` registry; until an item ships there, the reference app its pattern page names. Copy, never redesign.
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

### Theme

Tokens come from the `@qiick/theme` registry item: one shared base (surfaces, the two-tone shell, text, borders) plus brand-only presets (Teal = Externa, Blue = Excubia). An app picks its preset and never edits surface tokens. This repo's preset: **Ottanio**.

**Details:** `.qiick/standards/ui.md`. Read it before making any UI change (it has the table of pattern pages).

<!-- qiick-standards:end -->

# Repository rules: Externa Core (`qiick-io/externa-core`)

Rules for this repo only, on top of the qiick standards above. Where they are more specific, they win.

## Quality gate

Run the narrowest tests while iterating; before each PR:

```bash
vendor/bin/pint --test
composer analyse
npm run lint:check && npm run format:check && npm run types:check   # Oxlint, Oxfmt (Vite+), tsc
npm run knip && npm run lint:i18n && npm run lint:standards && npm run lint:legacy && npm run lint:env   # dead code, hard-coded UI strings, qiick rules (ratchets), legacy web, .env.example keys
npm run test:unit
node scripts/qiick-ratchet.mjs phpstan   # Larastan baseline only shrinks
php artisan test
php artisan test --testsuite=Arch
```

## Externa rules

- This repo is the UI reference for every qiick app: a UI pattern lands here (or in the `@qiick` registry) first, and the other apps copy it.
- Self-hosted distribution: externa-core is the reference implementation (`externa:install`, `externa:upgrade`, Packagist, GHCR, docs.qiick.io/externa installation and upgrade pages).
- Architecture exemptions (strict types deferred, starter-kit files) are in `tests/Arch/naming-architecture.php`; the #366 boolean renames are pinned by `tests/Arch/BooleanRenameArchitectureTest.php`.
- **1.6.0 release PR:** set `EmitBigintUserIdDeprecationHeadersMiddleware::DEPRECATION_UNIX` to the actual 1.6.0 release unix instant (UTC). Sunset is Deprecation plus one calendar year (`sunsetHttpDate()`). The OpenAPI YAML Deprecation / Sunset examples are literals pinned by a test — edit them by hand to match (`OpenApiController` also overwrites the JSON examples at serve time).

<laravel-boost-guidelines>
=== foundation rules ===

# Laravel Boost Guidelines

## Foundational Context

This application is a Laravel application running on PHP 8.4. Always use the APIs that match the installed major version of each package — do not assume a version.

Before relying on a package's API, confirm its installed version:
- PHP packages: run `composer show --direct` to list direct dependencies with versions, or `composer show <vendor/package>` for a single package.
- JS packages: check `package.json` for the installed versions.

## Skills Activation

This project has domain-specific skills available in `**/skills/**`. You MUST activate the relevant skill whenever you work in that domain—don't wait until you're stuck.

## Conventions

- You must follow all existing code conventions used in this application. When creating or editing a file, check sibling files for the correct structure, approach, and naming.
- Use descriptive names for variables and methods. For example, `isRegisteredForDiscounts`, not `discount()`.
- Check for existing components to reuse before writing a new one.

## Verification Scripts

- Do not create verification scripts or tinker when tests cover that functionality and prove they work. Unit and feature tests are more important.

## Application Structure & Architecture

- Stick to existing directory structure; don't create new base folders without approval.
- Do not change the application's dependencies without approval.

## Frontend Bundling

- If a frontend change doesn't show in the UI or you get a "Unable to locate file in Vite manifest" error, run `npm run build` or ask the user to run `npm run dev` or `composer run dev`.

## Documentation Files

- You must only create documentation files if explicitly requested by the user.

=== boost rules ===

# Laravel Boost

## Tools

- Laravel Boost is an MCP server with tools designed specifically for this application. Prefer Boost tools over manual alternatives like shell commands or file reads.
- Use `database-query` to run read-only queries against the database instead of writing raw SQL in tinker.
- Use `database-schema` to inspect table structure before writing migrations or models.
- Use `get-absolute-url` to resolve the correct scheme, domain, and port for project URLs. Always use this before sharing a URL with the user.
- Use `browser-logs` to read browser logs, errors, and exceptions. Only recent logs are useful, ignore old entries.

## Searching Documentation (IMPORTANT)

- Use `search-docs` before changes that depend on Laravel ecosystem APIs, behavior, configuration, or version-specific syntax. Skip it for copy-only edits and other changes where package documentation is irrelevant. Reuse sufficient results already in context instead of searching again.
- Pass a `packages` array to scope results when you know which packages are relevant.
- Use multiple broad, topic-based queries: `['rate limiting', 'routing rate limiting', 'routing']`. Expect the most relevant results first.
- Do not add package names to queries because package info is already shared. Use `test resource table`, not `filament 4 test resource table`.

### Search Syntax

1. Use words for auto-stemmed AND logic: `rate limit` matches both "rate" AND "limit".
2. Use `"quoted phrases"` for exact position matching: `"infinite scroll"` requires adjacent words in order.
3. Combine words and phrases for mixed queries: `middleware "rate limit"`.
4. Use multiple queries for OR logic: `queries=["authentication", "middleware"]`.

## Project Rules

- This project contains committed, area-grouped rules in `.ai/rules` when that directory exists, including path-scoped framework guidelines under `.ai/rules/boost`. Before you enter plan mode or create/edit any file, you MUST first: open @.ai/rules/index.md (it maps file globs to rule files), read every rule file whose globs cover the path(s) in scope, and run `grep -rin 'keyword' .ai/rules` to catch what a path match alone misses. Do not write code until you have read and are following every matching rule. If `.ai/rules` does not exist, continue without it.

## Artisan

- Run Artisan commands directly via the command line (e.g., `php artisan route:list`). Use `php artisan list` to discover available commands and `php artisan [command] --help` to check parameters.
- Inspect routes with `php artisan route:list`. Filter with: `--method=GET`, `--name=users`, `--path=api`, `--except-vendor`, `--only-vendor`.
- Read configuration values using dot notation: `php artisan config:show app.name`, `php artisan config:show database.default`. Or read config files directly from the `config/` directory.

## Tinker

- Execute PHP in app context for debugging and testing code. Do not create models without user approval, prefer tests with factories instead. Prefer existing Artisan commands over custom tinker code.
- Always use single quotes to prevent shell expansion: `php artisan tinker --execute 'Your::code();'`
  - Double quotes for PHP strings inside: `php artisan tinker --execute 'User::where("active", true)->count();'`

=== php rules ===

# PHP

- Always use curly braces for control structures, even for single-line bodies.
- Use PHP 8 constructor property promotion: `public function __construct(public GitHub $github) { }`. Do not leave empty zero-parameter `__construct()` methods unless the constructor is private.
- Use explicit return type declarations and type hints for all method parameters: `function isAccessible(User $user, ?string $path = null): bool`
- Use TitleCase for Enum keys: `FavoritePerson`, `BestLake`, `Monthly`.
- Prefer PHPDoc blocks over inline comments. Only add inline comments for exceptionally complex logic.
- Use array shape type definitions in PHPDoc blocks.

=== deployments rules ===

# Deployment

- Laravel can be deployed using [Laravel Cloud](https://cloud.laravel.com/), which is the fastest way to deploy and scale production Laravel applications.

=== tests rules ===

# Test Enforcement

- Add or update tests for behavior and logic changes when a test provides meaningful regression coverage.
- Pure copy, styling, and layout-only changes do not require new or updated tests.
- When test coverage applies, run the affected tests and ensure they pass.
- Test the changed behavior and its important failure modes, but do not add tests beyond them.
- Read the `testing-best-practices` skill before writing tests.

=== inertia-laravel/core rules ===

# Inertia

- Inertia creates fully client-side rendered SPAs without modern SPA complexity, leveraging existing server-side patterns.
- Components live in `resources/js/pages` (unless specified in `vite.config.js`). Use `Inertia::render()` for server-side routing instead of Blade views.
- ALWAYS use `search-docs` tool for version-specific Inertia documentation and updated code examples.
- IMPORTANT: Activate `inertia-react-development` when working with Inertia client-side patterns.

# Inertia v3

- Use all Inertia features from v1, v2, and v3. Check the documentation before making changes to ensure the correct approach.
- New v3 features: standalone HTTP requests (`useHttp` hook), optimistic updates with automatic rollback, layout props (`useLayoutProps` hook), instant visits, simplified SSR via `@inertiajs/vite` plugin, custom exception handling for error pages.
- Carried over from v2: deferred props, infinite scroll, merging props, polling, prefetching, once props, flash data.
- When using deferred props, add an empty state with a pulsing or animated skeleton.
- Axios has been removed. Use the built-in XHR client with interceptors, or install Axios separately if needed.
- `Inertia::lazy()` / `LazyProp` has been removed. Use `Inertia::optional()` instead.
- Prop types (`Inertia::optional()`, `Inertia::defer()`, `Inertia::merge()`) work inside nested arrays with dot-notation paths.
- SSR works automatically in Vite dev mode with `@inertiajs/vite` - no separate Node.js server needed during development.
- Event renames: `invalid` is now `httpException`, `exception` is now `networkError`.
- `router.cancel()` replaced by `router.cancelAll()`.
- The `future` configuration namespace has been removed - all v2 future options are now always enabled.

=== laravel/core rules ===

# Do Things the Laravel Way

- Use `php artisan make:` commands to create new files (i.e. migrations, controllers, models, etc.). You can list available Artisan commands using `php artisan list` and check their parameters with `php artisan [command] --help`.
- If you're creating a generic PHP class, use `php artisan make:class`.
- Pass `--no-interaction` to all Artisan commands to ensure they work without user input. You should also pass the correct `--options` to ensure correct behavior.

### Model Creation

- When creating new models, create useful factories and seeders for them too. Ask the user if they need any other things, using `php artisan make:model --help` to check the available options.

## APIs & Eloquent Resources

- For APIs, default to using Eloquent API Resources and API versioning unless existing API routes do not, then you should follow existing application convention.

## URL Generation

- When generating links to other pages, prefer named routes and the `route()` function.

## Testing

- When creating models for tests, use the factories for the models. Check if the factory has custom states that can be used before manually setting up the model.
- Faker: Use methods such as `$this->faker->word()` or `fake()->randomDigit()`. Follow existing conventions whether to use `$this->faker` or `fake()`.
- When creating tests, make use of `php artisan make:test [options] {name}` to create a feature test, and pass `--unit` to create a unit test. Most tests should be feature tests.

=== wayfinder/core rules ===

# Laravel Wayfinder

Use Wayfinder to generate TypeScript functions for Laravel routes. Import from `@/actions/` (controllers) or `@/routes/` (named routes).

=== pint/core rules ===

# Laravel Pint Code Formatter

- If you have modified any PHP files, you must run `vendor/bin/pint --dirty --format agent` before finalizing changes to ensure your code matches the project's expected style.
- Do not run `vendor/bin/pint --test --format agent`, simply run `vendor/bin/pint --format agent` to fix any formatting issues.

=== pest/core rules ===

# Pest

- This project uses Pest. Create tests with `php artisan make:test --pest {name}`.
- Do not include the test suite directory in `{name}`. Use `SomeFeatureTest`, not `Feature/SomeFeatureTest`.
- Read the `testing-best-practices` skill for guidance on coverage, naming, structure, dependency isolation, and review.
- Do not delete tests or test files without approval. They are part of the application.

## Running Tests

- Run the narrowest set of tests that covers the change. Pass a file path or `--filter=testName` to `php artisan test --compact`.
- Rerun a test after each change to it.
- Run `vendor/bin/pest` to call the test runner directly. It accepts the same file path and `--filter=testName` arguments.

=== inertia-react/core rules ===

# Inertia + React

- IMPORTANT: Activate `inertia-react-development` when working with Inertia React client-side patterns.

</laravel-boost-guidelines>
