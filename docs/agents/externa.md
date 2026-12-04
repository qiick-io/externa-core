# Externa Core rules

Read before changing UI patterns, install or upgrade, architecture checks, or preparing the 1.6.0 release.

- This repo is the UI reference for every qiick app: a UI pattern lands here (or in the `@qiick` registry) first, and the other apps copy it.
- Self-hosted distribution: externa-core is the reference implementation (`externa:install`, `externa:upgrade`, Packagist, GHCR, docs.qiick.io/externa installation and upgrade pages).
- Architecture exemptions (strict types deferred, starter-kit files) are in `tests/Arch/naming-architecture.php`; the #366 boolean renames are pinned by `tests/Arch/BooleanRenameArchitectureTest.php`.
- **1.6.0 release PR:** set `EmitBigintUserIdDeprecationHeadersMiddleware::DEPRECATION_UNIX` to the actual 1.6.0 release unix instant (UTC). Sunset is Deprecation plus one calendar year (`sunsetHttpDate()`). The OpenAPI YAML Deprecation / Sunset examples are literals pinned by a test — edit them by hand to match (`OpenApiController` also overwrites the JSON examples at serve time).
