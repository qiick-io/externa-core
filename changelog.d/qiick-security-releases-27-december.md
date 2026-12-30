### Security

- Updated `qiick/laravel-access` to 1.0.0-rc.10 for GHSA-7rvv-w5rp-w6m2 and `qiick/laravel-outbound` to 1.0.0-rc.7 for GHSA-m74w-v24f-9vjr. Externa does not use `qiick/laravel-mcp-oauth`, so GHSA-h4cv-jrq6-fh72 does not apply.

### Upgrade notes

- `externa:upgrade` adds the `webhook_encryption_conversions` table. Custom integrations that use the outbound package's delivery workers need `proc_open` and a PHP CLI on the `PATH`. See [Upgrading Externa Core](UPGRADING.md#outbound-and-access-security-releases-ghsa-m74w-v24f-9vjr-ghsa-7rvv-w5rp-w6m2).
