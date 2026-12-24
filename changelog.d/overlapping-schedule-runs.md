### Fixed

- **Scheduled publishing.** `collections:process-schedules` runs once at a time, also when started by hand. Parallel runs handled the same items twice and could report a published item as failed.
