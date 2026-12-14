# 0007 Vite+ as the qiick Toolchain

## Status
Accepted

## Context
The Laravel React starter kit ships Vite+ (`vite-plus`: `vp dev`, `vp build`, `vp check` with Oxlint and Oxfmt). The standards pack still said ESLint and Prettier were the only toolchain, and told excubia-app to drop Oxlint.

## Decision
- Vite+ is the qiick frontend toolchain. New products keep the starter kit's Vite+ setup and are never downgraded to plain Vite, ESLint or Prettier. Older apps upgrade: externa-core does it in 1.5.0 (qiick-io/externa-core#609).
- excubia-app is ahead of externa-core on packages and **sets the lint rules**. Excubia's stack is never regressed to match Externa; Externa catches up (TypeScript 7 in its next version).
- The written standard is `qiick-io/app-ui` `standards/rules/stack.md` (updated in app-ui#78), and the pack ships the Oxlint configs.

## Alternatives Considered
- Downgrade to plain Vite/ESLint/Prettier: rejected as it fights the official starter kit and adds friction to every new product

## Consequences
- Consistent toolchain across all qiick products
- excubia-app leads on lint rules; Externa catches up
- Standard is maintained in app-ui standards pack

## Links
- Refines: 0006 qiick Standards Pack
- Related: Code Quality and Naming Conventions