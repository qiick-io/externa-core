### Changed

- Bumps `qiick/laravel-oidc` to 1.0.0-rc.13. No database migration.

### Upgrade notes

- Before deploying, flush caches and queues that may still hold a serialized `ProviderConfigurationData` from an earlier release, and drain workers so no job deserializes an old payload. See [UPGRADING.md](UPGRADING.md) and the [laravel-oidc rc.13 notes](https://github.com/qiick-io/laravel-oidc/blob/v1.0.0-rc.13/UPGRADING.md#100-rc13-from-100-rc12).