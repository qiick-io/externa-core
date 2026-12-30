# Laravel Boost guidance

Read before working on Laravel PHP, Artisan, Inertia, or framework tests.

The qiick standards take precedence where they differ. Review this guidance when Boost or the locked frameworks change.

## Fleet config

Every product commits the same root `boost.json` (from app-ui `standards/templates/boost.json`):

- `"guidelines": false` — install and update must not rewrite `AGENTS.md` or `CLAUDE.md`
- `"mcp": true` — Boost MCP tools stay available for local agents
- `"sail": false` and `"nightwatch": false` — written explicitly so `boost:install --mcp` does not change the tracked file
- `"skills"` — exactly the nine names of the shared Copilot tree under `.github/skills`

The shared skill tree is the fleet contract. Package-specific skills (MCP, Passport, Pulse, Echo, and so on) belong in agent-local directories such as `.agents/skills` when a product wants them; they are not part of the identical fleet set.

Keep `boost.json` in Boost's writer format (pretty-printed, unescaped slashes, trailing newline, keys sorted, including multi-line short arrays). After `php artisan boost:install --mcp --no-interaction`, `git status` must show no change to `boost.json`. Ignore `boost.json` in Vite+ `fmt.ignorePatterns` (same reason as `composer.json`): Oxfmt collapses short arrays and would fight the Boost writer.

## Production installs

Boost is `require-dev` only. Operator installs and rollbacks must not pull it:

- `composer create-project --no-dev qiick/<product> …`
- deploy and code-only rollback: `composer install --no-dev …`

Contributor and CI checkouts may install dev dependencies. Docker images already use `composer install --no-dev`; that excludes the Composer package. Also dockerignore `boost.json`, `.github/skills`, and `docs/agents/laravel-boost.md` so those agent files stay out of the runtime image (a root-only `*.md` pattern does not cover nested paths).

## Refresh without rewriting the shared skills

Keep `"guidelines": false` in `boost.json`.

- MCP only (safe for day-to-day; leaves the committed `boost.json` and skill tree untouched when the fleet keys above are already set): `php artisan boost:install --mcp --no-interaction`
- Composer post-update hooks that call Boost must pass `--ignore-skills`, and must no-op when Boost is not installed (`composer update --no-dev`)
- Do **not** run `boost:install --skills` or an unscoped `boost:update` on a product checkout: the installer rediscovers skills from installed packages, rewrites agent skill directories, and can drop or add names outside the fleet subset

To refresh the shared `.github/skills` tree, copy the nine skill directories from another product at the same Boost minor (there is no ready-to-copy rendered tree in Boost release notes), then set `boost.json` `"skills"` to those nine names and commit both together.
