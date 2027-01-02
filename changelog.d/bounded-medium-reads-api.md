### Changed

- **Relation includes.** `include=<relation>` expands at most 100 entries of each multi-relation value. Later entries keep the unexpanded link shape. See [Upgrading](UPGRADING.md).
- **Bulk item actions.** A bulk delete, restore or permanent delete accepts at most 100 selected items, one table page.
- **Browser sessions.** Settings → Sessions lists signed-in browsers in pages.

### Fixed

- **Large installations.** API key revocation and backfills, expiry notices, the legacy key review, the Assistant daily budget, held erasure cases, form layout migration, the access group upgrade and the API key upgrade report read rows in batches.
