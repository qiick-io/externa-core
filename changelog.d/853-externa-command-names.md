### Added

- **Dry runs.** `externa:prune-ai-tool-audit`, `externa:cleanup-ai-chat-attachments`, `externa:cleanup-chat-attachments`, `externa:cleanup-expired-file-zips`, `externa:cleanup-stale-file-uploads`, `externa:prune-collection-item-revisions`, `externa:process-collection-item-schedules` and `externa:sync-permissions` accept `--dry-run`, which counts what a run would remove and changes nothing (#853).

### Deprecated

- **Command names.** 25 Artisan commands get an `externa:<verb>` name, for example `files:cleanup-zips` becomes `externa:cleanup-expired-file-zips`. The released names keep working as aliases until 2.0. See [UPGRADING.md](UPGRADING.md) for the full list (#853).
