# Laravel Boost is the fleet agent tooling standard

Status Accepted

Date 2026-12-16

[Implementation pull request](https://github.com/qiick-io/externa-core/pull/981)

## Context

Agents need Laravel-aware MCP tools and skills. Hand-curated `AGENTS.md` and `CLAUDE.md` must stay slim: the qiick standards sync owns those files, and Boost must not rewrite them on install or update.

## Decision

Every qiick product keeps `laravel/boost` `^2.10` in `require-dev` only, with a committed `boost.json` that sets `"guidelines": false` and `"mcp": true`, plus the shared skills list. Boost guidelines worth keeping live in `docs/agents/laravel-boost.md`, linked from `AGENTS.md` in one line. Production Composer installs and Docker image builds keep `--no-dev`, so the Boost Composer package never ships to production. Operator create-project, deploy and rollback commands use `--no-dev`.

## Alternatives considered

Enabling Boost guidelines inline would append or replace blocks in `AGENTS.md` / `CLAUDE.md` and fight the standards sync. Skipping Boost entirely leaves agents without the MCP tools. Putting Boost in `require` would bloat production installs and images.

## Consequences

Developers and agents get identical Boost config across products. Refresh MCP with `php artisan boost:install --mcp --no-interaction`. Do not run an unscoped skills refresh; keep the committed `.github/skills` fleet subset and matching `boost.json` names. The fleet write-up lives in app-ui `standards/rules/stack.md`.

## Codex skill override

Externa also keeps package and agent-local skills under `.agents/skills`. Seven overlapping entry points match `.github/skills`. `testing-best-practices` deliberately diverges for Codex: it requires `tests/Browser` and `assertNoJavaScriptErrors()` for JavaScript-only behaviour. The shared Copilot skill under `.github/skills` remains the fleet source of truth and does not assume a browser plugin.
