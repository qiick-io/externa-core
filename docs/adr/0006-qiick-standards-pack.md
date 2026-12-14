# 0006 qiick Standards Pack

## Status
Accepted

## Context
Every qiick repo had its own hand-copied `CLAUDE.md`, `.cursor/rules/*.mdc` and Pest `NamingArchitectureTest`, and all copies had drifted. `AGENTS.md` existed only in externa-core and app-ui, there were no Copilot instructions, and outside externa the UI rules were only a link. The full standard lived only in the private knowledge repo, which agents in public repos cannot read and public CI cannot check against.

## Decision
- The single public source of the rules is `standards/` in `qiick-io/app-ui`
- `scripts/sync-standards.mjs` writes the pack into each repo: managed block in `AGENTS.md`, `CLAUDE.md` (`@AGENTS.md`), `.github/copilot-instructions.md`, `.cursor/rules` files, canonical `tests/Arch/NamingArchitectureTest.php` and shared ratchet script
- `drift-check.yml` with `standards: true` fails CI when a repo's copy differs
- CI also enforces knip, `noUnusedLocals`/`noUnusedParameters`, strict Eloquent models, Larastan baseline (may only shrink), ratchet on hard-coded JSX text (`i18next/no-literal-string`), and distribution smoke for self-hosted apps
- This private repo keeps only private reasoning; a rule change goes to app-ui `standards/` first

## Alternatives Considered
- Keep per-repo copies: rejected as they drift and cannot be enforced in public CI
- Central config repo: rejected as app-ui already had the drift-check mechanism

## Consequences
- All public repos share one enforceable standard
- Agents follow house rules from first task
- CI enforces what can be enforced
- Adoption PRs: app-ui#33, externa-core#588, excubia-app#187, excubia-core#223, signaculum-core#5, laravel-oidc#14

## Links
- Refines: Code Quality and Naming Conventions
- Related: App UI
- Related: Commits and Language
- Related: Release Process