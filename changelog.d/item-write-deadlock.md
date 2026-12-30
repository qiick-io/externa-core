### Fixed

- **Parallel saves on MySQL.** Creating, updating, moving or publishing items at the same time no longer fails with a deadlock. Writers of one item wait for each other, and a write that MySQL still stops is tried again.
