### Changed

- **Activity log on MySQL and MariaDB.** `activity_log.description` becomes `MEDIUMTEXT`, so a description longer than 65,535 bytes no longer fails. The upgrade copies the table for this. [UPGRADING](UPGRADING.md#activity-log-retention-and-audit-schema) says how long that takes.
