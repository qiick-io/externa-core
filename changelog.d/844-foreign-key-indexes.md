### Fixed

- **Deleting users, files and roles.** On PostgreSQL and SQLite, deleting a record no longer scans whole tables that refer to it: 32 foreign keys now have an index (#844). MySQL and MariaDB already had these indexes.

### Upgrade notes

- One migration adds the indexes. On PostgreSQL, writes to a table wait while its index is built, so with large content or chat tables run the upgrade in a quiet period.
