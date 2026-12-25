### Added

- **Keep the visitor details of old activity log entries.** Set `AUDIT_KEEP_VISITOR_DETAILS=true` in the environment and the daily purge no longer removes the IP address, user agent and sign-in identifier. This also works with the Docker images. The default stays `false`. See [Activity log](docs/activity-log.md#visitor-details-of-old-entries).
