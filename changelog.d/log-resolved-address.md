### Changed

- **Log key of refused addresses.** When Externa refuses a URL because its host resolves to a blocked address, the log entry has that address under `resolved_address` instead of `ip`. Update log searches that use the old key.
