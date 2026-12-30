### Fixed

- **Account erasure on MySQL.** Deleting an account no longer stops at the activity log with "Out of sort memory" when the log holds very large entries. Resume a stopped case with `php artisan externa:resume-erasure <case>`. A failed step now writes its name and database error code to the application log.
- **Size of AI tool entries.** The activity log keeps the first 4,000 characters of each text in an AI tool call and at most 64 KB per part. Before, an MCP call could write its whole input, megabytes at a time.
