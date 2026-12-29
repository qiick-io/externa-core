### Changed

- **Retention commands.** `ai:prune-tool-audit`, `collections:prune-revisions` and `mcp:prune-unused-oauth-clients` delete in batches of 1,000 rows, so a large backlog never locks its table. The scheduler runs each of them on one server only and never starts a run while the previous one is still going (#853).
