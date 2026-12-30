### Security

- **Account recovery.** Recovery ends previous browser sessions, disconnects OAuth apps, and revokes personal `ext_` API keys. Until the operator completes `php artisan externa:review-legacy-api-keys`, human-owned `ek_` keys are kept and logged when skipped. After review, recovery revokes every remaining human-owned key. Ownerless keys and service-principal keys, including confirmed shared keys converted by the review, are outside the recovery sweep. See [the upgrade instructions](UPGRADING.md#api-keys-after-account-recovery).
