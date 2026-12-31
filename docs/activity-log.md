# Activity log

Externa records sign-ins, content and account changes, settings changes and AI tool calls in the activity log. `qiick/laravel-audit` writes the entries, purges them and links them in a hash chain that shows later changes.

## Retention

**Settings → General → Activity log retention** (`can-manage-project-settings`) sets what the daily purge keeps. Each change is recorded in the activity log with its old and new value.

| Setting | Default | Accepted | Effect |
| --- | --- | --- | --- |
| Latest entries kept per log | 10,000 | 0 or more | The newest entries of each log stay even past the maximum age. 0 applies the maximum age to every entry |
| Maximum age (days) | 365 | 365 to 365,000 | Older entries are deleted |
| Maximum entries | none | empty, or 1 or more | Above this total, the purge deletes the oldest entries that no other rule protects |

The defaults suit most installs. Set a maximum number of entries only when the database has little space, and raise the maximum age when a policy requires a longer audit trail.

No setting shortens these limits:

- every entry is kept for 365 days;
- entries in the `auth`, `security`, `access` and `api-keys` logs are kept for 730 days;
- entries under a legal hold are kept until the hold ends;
- records of account erasures are never deleted.

The log can therefore stay above the maximum number of entries. The section says so after such a purge.

## Visitor details of old entries

**Latest entries kept per log** can keep an entry for years. Once such an entry is older than the maximum age and 730 days, the purge permanently removes its IP address, user agent and sign-in identifier. The entry stays, with its date, event and account. Entries under a legal hold are not changed until the hold ends. The hash chain records each change, so `audit:verify` still passes.

**This cannot be undone.** To keep these details, set `AUDIT_KEEP_VISITOR_DETAILS=true` in the environment before the first purge that reaches such entries. With Docker Compose, add it to `.env` and run `docker compose up -d` with your Compose file: a plain `restart` does not read `.env` again. Elsewhere, run `php artisan config:cache` again if you cache the configuration. You then store personal data for longer: check that your privacy notice allows it.

## The daily purge

The scheduler runs the purge at 03:00 UTC on one server and records its result, which the section shows. One run deletes at most 20,000 entries and starts no new statement after 30 seconds. A statement that waits for a database lock stops after 5 seconds, and so does the entry that records the result. If that entry cannot be written, the application log has the result. The next daily run continues, and the section says so. To delete a large backlog sooner, run `php artisan audit:prune` again. `php artisan audit:prune --dry-run` prints what the saved policy would delete. Both use the settings above.

The purge requires a cache store with shared locks: `CACHE_STORE=redis` or `database`, with the same backend and `CACHE_PREFIX` on every server. With `array` or `null` the purge does not run, the section shows **Not ready**, and `php artisan externa:upgrade` stops.

`php artisan audit:check` verifies the configuration, the cache lock and the activity log table. `externa:upgrade` runs it. The section shows the result of its quick form.

### SQLite

SQLite is for small installs on a single server, and there the time limits are best effort. It has one writer at a time and no time limit for a running statement, so a purge can hold up other writes for as long as one of its deletes, of at most 1,000 entries, runs.

Another process that keeps the database busy can make the scheduled purge exceed its 30 seconds:

- **Before the purge**, the scheduler takes its own lock. With `CACHE_STORE=database` in the same file it waits up to about 130 seconds: two attempts with the default busy timeout of 60 seconds each. If both fail, that day's purge does not run and the section shows no new result.
- **After the 30 seconds**, releasing the purge lock and recording the result can wait up to 5 seconds each.

Every other wait of the purge ends within the 30 seconds. `CACHE_STORE=redis` avoids the wait before the purge.

## Legal holds

Externa has no screen for legal holds. Place one with the signed API of `qiick/laravel-audit`, which records the date and its signature in one transaction. Pass the `public_id` of sealed entries and a future UTC date:

```bash
php artisan tinker --execute "Qiick\Audit\Audit::placeLegalHold(['…'], new DateTimeImmutable('2028-01-01 00:00:00', new DateTimeZone('UTC')));"
```

The call changes all entries or none. It refuses entries that `audit:seal` has not linked yet: retry an hour after they were logged. A hold can only be extended. Never write `retain_until` with SQL: `audit:verify` reports such an entry as changed.

The purge and account erasure leave these entries unchanged until that time. If a deleted account has entries under a hold, its erasure case stays `held` with an encrypted snapshot, and the scheduler tries it again every day, also after a failed attempt, until the holds have ended.

## Hash chain

`audit:seal` runs hourly and links the new entries. `php artisan audit:verify` checks the chain and exits with an error when an entry was changed or removed outside a purge or an erasure. The chain is signed with a key derived from `APP_KEY`. After an `APP_KEY` rotation keep the old key in `APP_PREVIOUS_KEYS` for as long as entries signed with it exist. To use a separate key, set `AUDIT_CHAIN_KEY` before the first run of `audit:seal`.

Do not change rows of `activity_log` or `audit_chain_evidence` by hand, and include `audit_chain_evidence` in backups and restores.

`audit:verify --json` lists each first signature of a chain that predates its evidence under `initialisations`. One with `is_acknowledged: false` awaits review: while nothing else fails, `audit:verify` exits 2 and the purge skips that chain. Compare the chain with a backup or an export, then record the review with `Audit::acknowledgeChainInitialisation($organisationId, $sequence, $reason, $reviewer)`. Acknowledge only initialisations dated at the upgrade to 1.6.0; any other means the chain was signed again and is an incident. `audit:verify --json` lists the gaps that purges before 1.6.0 left under `reviews`, and changed or missing entries under `breaks`. A gap under `reviews` needs a person: compare its range with a backup, an export or the purge records from before the gap. Once the range is confirmed, record the review with `Audit::acknowledgeHistoricalGaps($organisationId, $firstPositions, $reason, $reviewer)`. Pass the organisation UUID of the chain, the first positions from the report you checked, a reason, and your `User` as the reviewer. The acknowledgement is itself written to the activity log. Externa keeps one chain per organisation: `audit:verify --json` names it, and `null` applies only to the instance chain of entries without an organisation. Until the review, `audit:verify` exits 1 and the purge skips that chain. A break recorded during the upgrade stops the purge for its chain until the damaged entry is preserved and acknowledged with `Audit::acknowledgeHistoricalBreak($organisationId, $position, $reason, $reviewer)`. Run both through `php artisan tinker --execute` as above. The scheduled purge then records a failed run and names the skipped chains, after deleting from the healthy ones.
