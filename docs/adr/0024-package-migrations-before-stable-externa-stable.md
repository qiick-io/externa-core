# 0024 Package Migrations Before Stable, and Externa Ships Only Stable Packages

## Status
Accepted

## Context
0017 Migrations Freeze at First Stable Release lets unreleased products edit their `create_` migrations until 1.0. The qiick packages that ship migrations were following a stricter forward-only rule from their first beta. For example, `qiick/laravel-oidc` added `2026_11_18_000000_make_user_identity_keys_case_sensitive` instead of editing its create migration. Luca aligned the packages with the products and set a rule for externa-core.

## Decision
- **Packages with migrations follow the product rule**. Until a package's first stable release (`1.0.0`, without a pre-release suffix), a schema change edits its `create_` migrations; there are no forward migrations. Whoever has a database recreates it, so no data is lost. Applies to `qiick/laravel-oidc`, `qiick/laravel-api-keys`, `qiick/laravel-outbound`, `qiick/laravel-access`, `qiick/laravel-mcp-oauth` and `qiick/laravel-http-basics`.
- **Once a package ships in an `externa-core` release, its migrations are frozen**: from then on, only additive migrations, as for externa itself.
- **An `externa-core` release must not include a package that is still in beta**. A package must be stable (`1.0.0`) before an externa release requires it. Otherwise, ask Luca first.

## Alternatives Considered
- Keep packages on forward-only from first beta: rejected as it creates mismatch with product rule and forces unnecessary migrations
- Allow beta packages in externa releases: rejected as externa is stable and should not depend on unstable packages

## Consequences
- `qiick/laravel-oidc` folds `2026_11_18_000000_make_user_identity_keys_case_sensitive` into `2026_11_05_000000_create_user_identities_table`, keeping the explanation (qiick-io/laravel-oidc#52). A new beta follows, and excubia-app and externa-core `develop` update to it.
- Before the externa release that adopts any package, that package needs a stable `1.0.0`, or Luca's explicit ok.

## Links
- Refines: 0017 Migrations Freeze at First Stable Release
- Refines: 0013 Shared Packages for API Keys and Outbound HTTP
- Part of: Knowledge Base