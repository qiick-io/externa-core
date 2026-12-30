# Architecture Decision Records

Product-specific decisions for Externa Core. Fleet-wide decisions (schema, packages, tooling, shared standards) live once in [`qiick-io/app-ui` `docs/adr/`](https://github.com/qiick-io/app-ui/tree/develop/docs/adr) and are linked from here when useful, not copied.

Format: [MADR-light](https://github.com/adr/madr/blob/main/docs/madr-light/template.md).

## Index

| # | Title | Date | Status |
|---|-------|------|--------|
| 0001 | MCP OAuth stays Laravel-native | 2026-11-20 | Accepted |
| 0002 | Public identifiers: dual in v1, UUID-only in v2 | 2026-11-20 | Accepted |
| 0003 | CMS query dialect `qiick-cms-query/1` | 2026-11-20 | Accepted |
| 0004 | Outbound webhooks use Standard Webhooks | 2026-11-20 | Accepted |
| 0005 | Irreversible `down()` for the API-key owner backfill | 2026-11-22 | Accepted |
| 0006 | API-key permission re-check from API v2 | 2026-11-22 | Accepted |
| 0007 | Releases ship only stable Composer packages | 2026-11-22 | Accepted |
| 0008 | Full upgrade gate on every release | 2026-12-08 | Accepted |
| 0009 | API and MCP write authorization by resource scope | 2026-12-05 | Accepted |
| 0010 | Starters maintenance autonomy | 2026-10-20 | Accepted |
| 0011 | Laravel Boost fleet agent tooling standard | 2026-12-16 | Accepted |
| 0012 | Collection row and revision navigation     | 2026-12-16 | Accepted |
| 0013 | Adopt admin UI interaction rules           | 2026-12-16 | Accepted |
| 0014 | Internally scrolling card tables sticky header | 2026-12-16 | Accepted |

## Fleet decisions implemented in Externa

- [F56: HSTS one year without preload](https://github.com/qiick-io/app-ui/blob/5f2322eac79ac0d16422f744b12c27ffc54fa5d1/docs/adr/0001-hsts-one-year-without-preload.md). Externa applies this through its web security headers middleware. Operators can delegate HSTS to their proxy with `SECURITY_HSTS_ENABLED=false`.

## How to add a new ADR

1. Add `NNNN-kebab-title.md` with the next number.
2. Use Status, Date, Context, Decision, Alternatives considered, Consequences, Links.
3. Keep the record to one screen; link fleet ADRs in app-ui instead of restating them.
4. Update this index.
