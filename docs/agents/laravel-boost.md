# Laravel Boost guidance

Read before working on Laravel PHP, Artisan, Inertia, or framework tests.

The qiick standards take precedence where they differ. Review this guidance when Boost or the locked frameworks change.

## Fleet config

Every product commits the same root `boost.json` (from app-ui `standards/templates/boost.json`):

- `"guidelines": false` — install and update must not rewrite `AGENTS.md` or `CLAUDE.md`
- `"mcp": true` — Boost MCP tools stay available for local agents
- `"skills"` — exactly the nine names of the shared Copilot tree under `.github/skills`

The shared skill tree is the fleet contract. Package-specific skills (MCP, Passport, Pulse, Echo, and so on) belong in agent-local directories such as `.agents/skills` when a product wants them; they are not part of the identical fleet set.

## Production installs

Boost is `require-dev` only. Operator installs and rollbacks must not pull it:

- `composer create-project --no-dev qiick/<product> …`
- deploy and code-only rollback: `composer install --no-dev …`

Contributor and CI checkouts may install dev dependencies. Docker images already use `composer install --no-dev`; that excludes the Composer package, not necessarily every tracked agent file in the build context.

## Refresh without rewriting the shared skills

Keep `"guidelines": false` in `boost.json`.

- MCP only (safe for day-to-day): `php artisan boost:install --mcp --no-interaction`
- Composer post-update hooks that call Boost must pass `--ignore-skills` (for example `php artisan boost:update --ignore-skills`)
- Do **not** run `boost:install --skills` or an unscoped `boost:update` on a product checkout: the installer rediscovers skills from installed packages, rewrites agent skill directories, and can drop or add names outside the fleet subset

To refresh the shared `.github/skills` tree, copy the nine skill directories from another product at the same Boost minor, or from the Boost package release notes, then set `boost.json` `"skills"` to those nine names and commit both together.
