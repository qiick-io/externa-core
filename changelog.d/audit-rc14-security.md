### Security

- Updated `qiick/laravel-audit` to 1.0.0-rc.16 for GHSA-c6mc-4387-6jgj. Legal holds and retention dates are now signed in the audit chain.

### Upgrade notes

- `externa:upgrade` adds `audit_chain_evidence` and a `retention_digest` column to `activity_log`. Place legal holds with `Audit::placeLegalHold()` instead of SQL, and run `audit:verify --json` after the upgrade. See [Upgrading Externa Core](UPGRADING.md#audit-chain-evidence-ghsa-c6mc-4387-6jgj).
- If the activity log was purged before 1.6.0, `externa:upgrade` finishes with a review step for the gaps those purges left. `audit:verify` fails and the purge skips those chains until each gap is acknowledged with a reason and a reviewer. A changed or missing entry stops the upgrade. See [Upgrading Externa Core](UPGRADING.md#audit-chain-evidence-ghsa-c6mc-4387-6jgj).
