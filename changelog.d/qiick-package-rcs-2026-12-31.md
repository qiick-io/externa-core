### Security

- Updated `qiick/laravel-access` to 1.0.0-rc.15, `qiick/laravel-audit` to 1.0.0-rc.17, `qiick/laravel-oidc` to 1.0.0-rc.14, `qiick/laravel-outbound` to 1.0.0-rc.9 and `spomky-labs/cbor-php` to 3.5.2 (GHSA-g5f9-xc77-6mhq).

### Changed

- `externa:upgrade` accepts the exit code 2 of `audit:verify`, which means an activity chain initialisation awaits review, and prints the acknowledgement command for each one.

### Upgrade notes

- After the upgrade from 1.5.x, `audit:verify` exits 2 until each activity chain initialisation is reviewed and acknowledged with `Audit::acknowledgeChainInitialisation()`. The purge skips those chains until then. See [Upgrading Externa Core](UPGRADING.md).
