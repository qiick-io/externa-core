> **Managed file.** Generated from qiick-io/app-ui standards. Do not edit in product repos; change `standards/` in app-ui and run the sync from your pinned app-ui ref.

# Stack

Every qiick app runs the same stack, so code, rules and registry items move between apps unchanged. A new app starts here; an existing app that differs converges on it, one PR per change. Steps from an empty repo to a green CI: https://github.com/qiick-io/app-ui/blob/develop/docs/new-product.md

## Runtime defaults

- **Database:** SQLite by default (install, tests, CI); MySQL 8 and PostgreSQL 17 supported and tested in CI. No vendor-specific SQL outside a driver check.
- **Queue:** the `database` driver by default; **Horizon** (`laravel/horizon`) when Redis is configured. Slow work (mail, AI, imports, webhooks) is a queued `*Job`.
- **Realtime:** **Reverb** (`laravel/reverb`) with `laravel-echo` + `pusher-js`; broadcasting is optional and the UI works without it (realtime badge grey).
- **Cache / session:** `database` by default, Redis when configured.
- **Locales:** `en`, `it`, `de` from the first commit: every UI string through `t('…')`, every key in all three locale files.
- **Self-hosting:** an app is installed with `composer create-project` and `php artisan <app>:install`, updated with `<app>:upgrade` (see the distribution rules).

## Frontend toolchain

**Vite+** (`vite-plus`: `vp dev`, `vp build`, `vp check` with Oxlint and Oxfmt), as the Laravel React starter kit ships it. excubia-app is the reference for lint rules. Products stay on Vite+ once they adopt it. The coordinated Vite+ 1.8 toolchain uses the same Vite core alias in the direct dev requirement and the npm override. Build stages install dev dependencies.

## Local development

A local PHP environment (Flock, Laravel Herd or Valet) serves the app at `https://<app>.test` and runs its database and Redis; `composer run dev` starts Vite, the queue worker and Pail. Nothing in a repo depends on one tool: PHP comes from `PATH` (or `PHP_BINARY`), Vite HTTPS from `VITE_DEV_SERVER_KEY` / `VITE_DEV_SERVER_CERT`, Reverb from `php artisan reverb:start`. No Sail or Docker for day-to-day work: Docker is the distribution image, not the dev environment.

- **One database per app**, named after it (`externa_core`, `excubia_app`). Local data is disposable: for a clean state, empty and re-seed it (`php artisan migrate:fresh --seed`); never create per-version or per-branch copies. Before dropping a database, check which `.env` files use it. Production databases only when the maintainer says so.
- **Clean up after a task.** Worktrees, clones, local sites or workspaces and extra databases are fine while a task needs them; when its PR is merged or the work is dropped, remove them (`git worktree remove`, unlink the site, drop the database) after checking for unpushed work.

## Bootstrap

```bash
laravel new <app> --react --pest --npm --database=sqlite --git
```

The Laravel installer with the official **React starter kit** (Inertia, React, TypeScript, Tailwind, shadcn, Fortify, Wayfinder). Same result without the installer: `composer create-project laravel/react-starter-kit <app>`. Do not start from another kit, template or a copy of an existing app.

## Versions

| Layer       | Package                                                                      | Major      |
| ----------- | ---------------------------------------------------------------------------- | ---------- |
| Runtime     | PHP                                                                          | `^8.4`     |
| Framework   | `laravel/framework`                                                          | 13         |
| Auth        | `laravel/fortify` (+ passkeys, 2FA from the kit)                             | 1          |
| Routes      | `laravel/wayfinder` + `@laravel/vite-plugin-wayfinder`                       | 0.1        |
| Server ↔ UI | `inertiajs/inertia-laravel`, `@inertiajs/react`                              | 3          |
| UI          | `react` / `react-dom`, Tailwind CSS, TypeScript                              | 19 / 4 / 7 |
| Primitives  | shadcn (`radix-ui`), `lucide-react`, `sonner` through `@/lib/toast` only     | —          |
| i18n        | `i18next` + `react-i18next`                                                  | 27 / 18    |
| Tests       | `pestphp/pest`, `pestphp/pest-plugin-laravel`, `pestphp/pest-plugin-browser` | 5          |
| Static      | `larastan/larastan`, `laravel/pint`                                          | 3 / 1      |
| Node        | Node.js LTS (`.nvmrc` `26`, `"engines": { "node": "26.x" }`), npm            | 26         |
| Agents      | `laravel/boost` `^2.10` (dev only; all products)                             | 2          |

### Laravel Boost (fleet agent tooling)

Every product keeps `laravel/boost` in `require-dev` at `^2.10` (never in `require`). Commit the identical root config from [`standards/templates/boost.json`](../templates/boost.json) (`"guidelines": false`, `"mcp": true`, `"sail": false`, `"nightwatch": false`, and the nine shared skill names, in Boost writer format) plus the matching `.github/skills` tree. That keeps hand-curated `AGENTS.md` / `CLAUDE.md` slim: Boost must not rewrite them on install or update. Guidelines worth keeping live in `docs/agents/laravel-boost.md`, linked from the product section of `AGENTS.md` in one line.

Operator installs must not pull Boost: `composer create-project --no-dev …`, deploy and code-only rollback use `composer install --no-dev …`, and Docker builds keep `composer install --no-dev`. That excludes the Composer package; exclude `boost.json`, `.github/skills`, and explicitly `docs/agents/laravel-boost.md` from the image build context in `.dockerignore` (a root-only `*.md` pattern does not match nested paths).

Refresh MCP with `php artisan boost:install --mcp --no-interaction` after confirming the fleet keys above; that command must leave the committed `boost.json` unchanged. Do **not** run `boost:install --skills` or an unscoped `boost:update` on a product checkout: the installer rediscovers skills from installed packages and can rewrite the shared Copilot tree. Composer post-update hooks that call Boost must pass `--ignore-skills`. Package-specific skills belong in agent-local directories (for example `.agents/skills`), not in the fleet `.github/skills` set. Details: [standards README — Laravel Boost](../README.md#laravel-boost).

The [dependency baseline](https://github.com/qiick-io/app-ui/blob/develop/standards/dependency-baseline.json) records the manifest ranges, compatible lock floors, and first alignment targets. The product inventory (aligned ranges, capability packages, reviewed keeps and open alignments) is [`docs/fleet-dependencies.md`](../../docs/fleet-dependencies.md). Upgrade within the approved support line for security fixes. Coordinate major upgrades in their own PRs with the maintainer's approval. Externa's Node 24 / i18next 26 / Vite+ 1.5 lane remains a dated baseline exception until that release-lane migration finishes.

### Externa migration exception

- **Reason** — the application root ships on Node 24, i18next 26 / react-i18next 17, and Vite+ 1.5. The SDK has its own Node and TypeScript contract.
- **Decision** — align the root in the Externa release lane after Docker, CI, frontend and SSR builds, and translation checks pass. Preserve the SDK contract.
- **Review by** (`review_by`) — 2027-01-31.

## One lint and format toolchain

**Vite+** for TypeScript / React (`vp check`: Oxlint and Oxfmt), **Pint** (`laravel` preset) and **Larastan** for PHP. A new app keeps the starter kit's Vite+ setup as it is (decision of 2026-11-09: a standard that fights the official starter kit costs every new product); an existing app upgrades to it. excubia-app is the reference (`vite.config.ts`, `.oxlintrc.standards.json`, `.oxlintrc.i18n.json`).

- **The pack's ratcheted rules** run in Oxlint from the synced `.oxlintrc.standards.json` (`"oxlint": true` in `qiick-standards.json`): `no-restricted-imports`, `no-restricted-properties` (`navigator.clipboard`), `id-length`, `max-lines`, `max-lines-per-function`, ratcheted by `qiick-ratchet.mjs lint --rule eslint/<rule>`. The i18n ratchet runs Oxlint with `eslint-plugin-i18next` as a JS plugin (`.oxlintrc.i18n.json`).
- **Boolean prefixes** (type-aware `@typescript-eslint/naming-convention`) have no Oxlint equivalent and typescript-eslint does not support TypeScript 7 yet: the rule waits for typescript-eslint. Never downgrade TypeScript or the toolchain to run it.
- **Apps still on ESLint + Prettier** keep `qiick-standards.eslint.js` (`"eslint": true`) and `npm run lint:standards` with `QIICK_RATCHET=1` until they adopt Vite+.

The quality gate every app exposes as npm scripts: `lint` (`vp check` + `check-ui-tokens`), `types:check` (`tsc --noEmit`), `knip`, `lint:i18n`, `lint:standards`; and in PHP `vendor/bin/pint --test`, `vendor/bin/phpstan analyse`, `php artisan test`.
