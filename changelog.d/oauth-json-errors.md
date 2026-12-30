### Fixed

- **Errors for MCP and OAuth clients.** `/mcp`, the client registration, the token endpoint and the OAuth discovery URLs answer errors in JSON, also when a client sends no `Accept` header. Without signing keys, their public message no longer names a server command; the settings page, the readiness check and `php artisan` checks still tell the operator.
