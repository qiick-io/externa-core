### Security

- Updated `qiick/laravel-audit` to 1.0.0-rc.15 for GHSA-c6mc-4387-6jgj. Legal holds and retention dates are now signed in the audit chain.

### Upgrade notes

- `externa:upgrade` adds `audit_chain_evidence` and a `retention_digest` column to `activity_log`. Place legal holds with `Audit::placeLegalHold()` instead of SQL, and run `audit:verify --json` after the upgrade. See [Upgrading Externa Core](UPGRADING.md#audit-chain-evidence-ghsa-c6mc-4387-6jgj).
