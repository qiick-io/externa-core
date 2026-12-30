### Fixed

- **Long-running workers.** Webhook and search suppression during imports now lives in request-scoped services, so a request or queued job that ends mid-import can no longer leave webhooks or search sync switched off for the next one under Octane or a queue worker (#853).
