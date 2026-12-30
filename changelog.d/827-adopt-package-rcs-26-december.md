### Security

- Updated `qiick/laravel-outbound` to 1.0.0-rc.6 for GHSA-rhg7-5ff2-679h and `qiick/laravel-audit` to 1.0.0-rc.12 for broader secret redaction in new audit entries.

### Upgrade notes

- Configure a database or Redis cache for the Outbound check that runs during `externa:upgrade`. Custom integrations with legacy rows in the outbound package's webhook tables use `externa:upgrade --force --reencrypt-legacy-outbound` once during maintenance, before restarting workers. If you ran account erasures on an earlier audit build, check for erased rows with unreadable JSON and repeat any affected audit erasures. See [Upgrading Externa Core](UPGRADING.md).
