> **Managed file.** Generated from qiick-io/app-ui standards. Do not edit in product repos; change `standards/` in app-ui and run the sync from your pinned app-ui ref.

# Personal data erasure

GDPR erasure across qiick packages and products: one eraser of the same shape in every package that holds personal data, and one resumable orchestrator in each product. There is no shared interface package. A formal interface may be added later, but only additively. Binding decisions: `knowledge/decisions/2026-11-24-fleet-erasure-and-cimd` (the maintainer, 2026-11-24), amended by the [fleet erasure contract](https://github.com/LucaGiardi20/knowledge/blob/main/decisions/2026-12-26-fleet-erasure-contract.md) (`knowledge/decisions/2026-12-26-fleet-erasure-contract`, the maintainer, 2026-12-26).

- **Packages:** `final class Qiick\<Package>\Erasure\<Package>Eraser` with `erase(string $userId, string $userPublicId, string $mode, array $publicIds = [], array $identifiers = [], ?string $organisationId = null, bool $dryRun = false): ErasureReport`. It must be idempotent, use one transaction per package (or resumable batches, under the conditions of rule 2), never delete the user row, and put no personal data in reports, events, logs or exception messages. The suite in `tests/Erasure/`, synced once the package sets `"erasure": true`, proves E1–E14.
- **Products:** user deletion goes only through the erasure orchestrator, which writes a resumable `erasure_requests` row first and runs the erasers in the standard order. The fleet conformance check C17 proves it. Nothing else calls an eraser or `PrincipalDirectory::eraseUser()`.

## The eraser

```php
namespace Qiick\<Package>\Erasure;

/** @api GDPR erasure of one person's data held by this package. */
final class <Package>Eraser
{
    public const string DELETE = 'delete';
    public const string ANONYMISE = 'anonymise';

    public function erase(
        string $userId,              // the user's key as a string ('42' or a UUID)
        string $userPublicId,
        string $mode,                // self::DELETE or self::ANONYMISE
        array $publicIds = [],       // list<string>: the person's principal ids and API key public ids
        array $identifiers = [],     // list<string>: verified email addresses and recorded IP addresses only; see "Selecting rows"
        ?string $organisationId = null,
        bool $dryRun = false,
    ): ErasureReport;
}
```

- The eraser resolves from the container without arguments. The signature uses only built-in types, so no shared type is needed. A new parameter may only be appended, with a default.
- **Invalid input** throws `InvalidArgumentException` whose message contains no argument value. These cases are invalid:
    - an unknown mode;
    - a `$userPublicId` or a `$publicIds` entry that is not a UUID;
    - an `$identifiers` entry that is not a non-empty string. What a package does with a non-empty entry that is not an email or an IP differs per package (see [Packages that implement it](#selecting-rows-and-search-keys)).
- `$publicIds` is a trust boundary of the product: the eraser matches its own columns against the whole list, because UUIDs do not collide.
- **`delete`** removes rows that exist only for the person. **`anonymise`** keeps the rows and scrubs or unlinks their personal columns. Rows the package must keep are anonymised in both modes and reported as `kept`.
- **`$organisationId`** removes the person from one organisation. Only stores the package declares organisation-scoped are touched. A store that cannot filter by organisation throws `Qiick\<Package>\Erasure\OrganisationScopeUnsupportedException` (a `LogicException`) before writing. It never falls back to the person's data in every organisation.

## Selecting rows and search keys

Binding since the [fleet erasure contract](https://github.com/LucaGiardi20/knowledge/blob/main/decisions/2026-12-26-fleet-erasure-contract.md) of 2026-12-26. Name-based matching erased other people's data, because names and words are shared, and still missed rows that were linked to the person but did not contain the searched text.

Three different things happen in an erasure, and only the first one selects rows:

1. **Selecting rows, by structure only.** A row belongs to the erasure only through a stored link to the person: causer, subject, owner, `created_by` or `revoked_by`, holding the user key or one of the person's trusted public UUIDs. Never by searching content. Every query applies the requested organisation scope; a null organisation covers the person's linked rows in every organisation.
2. **Structured scrubbing inside the selected rows.** Personal columns, and personal keys inside JSON (`email`, `username`, `name`, `ip_address`, … and the product's own keys in `audit.personal_keys`), are cleared whatever their value. This is where names and usernames go.
3. **Identifier matching inside the selected rows.** Free text is redacted only where it matches a search key as a whole token, case-insensitively. The audit package also applies its existing email- and phone-shaped patterns to descriptions and fields attributable to the person; that is pattern scrubbing of text already selected, never a way to select a row.

**Search keys.** Only three kinds of value:

- a verified email address of the account;
- an IP address the system recorded for the person, validated as one plain IPv4 or IPv6 address;
- the person's public UUIDs, passed as `$userPublicId` and `$publicIds`, never in `$identifiers`.

Names, usernames, unverified email addresses and other free text are never search keys. The orchestrator collects the verified emails and recorded IPs **before** it deletes the account data and passes only those in `$identifiers`. The product checks where they come from; no package can tell a verified address from an unverified one.

**Other people's evidence stays.** On a row shared with someone else (caused by a colleague about the person, or by the person about a colleague), the link to the person and the person's own values are scrubbed, and the other party's values stay: their IP, user agent, attributes and references. A link to the person on another owner's row, such as `created_by` or `revoked_by` on a colleague's API key, is cleared and the row stays; a revocation note goes with a matching `revoked_by`. An anonymous failed sign-in belongs to the person only when its recorded sign-in identifier equals a verified email; a content match alone never qualifies it.

A name written in free text outside a personal key can remain after an erasure. The product's privacy page says so.

**Packages that implement it.**

- `qiick/laravel-api-keys` [`v1.0.0-rc.10`](https://github.com/qiick-io/laravel-api-keys/releases/tag/v1.0.0-rc.10): `ApiKeysEraser` only checks that each `$identifiers` entry is a non-empty string; it does not check the email or IP format. It forwards the list unchanged to the product's adapter when the adapter implements `ApiKeyLinkedTextErasureRepositoryContract`, and an empty list otherwise, so it redacts no email or IP from text. The adapter applies these rules itself, so the orchestrator must pass only verified emails and recorded IPs.
- `qiick/laravel-audit` [`v1.0.0-rc.13`](https://github.com/qiick-io/laravel-audit/releases/tag/v1.0.0-rc.13): `AuditEraser` checks the format only and ignores, without an error, an `identifiers` entry that is not email- or IP-shaped (a UUID included); public UUIDs go through the public ID arguments (`publicIds` of `ErasureSubjectData`); names and usernames are erased under the built-in personal keys and `audit.personal_keys`.

Their `UPGRADING.md` lists what a product changes in its orchestrator and in an adapter copied from the earlier references.

**Product review checklist:**

- [ ] The orchestrator collects verified emails and recorded IPs before deleting the account data, and puts only those in `$identifiers`; UUIDs go in the public ID arguments.
- [ ] Every erasure query selects rows by a stored link or a trusted public UUID, inside the requested organisation scope, never by `LIKE` or a text search.
- [ ] **Never null or redact `email`, `username` or name properties in other people's activity rows by matching the erased person's values.** Those rows are the colleague's evidence, and a shared username or a reused address erases the wrong person's data.
- [ ] On shared rows, only the link to the person and the person's own values go; the other party's values stay.
- [ ] Anonymous failed sign-ins stay unless their recorded identifier equals a verified email.
- [ ] The product's own personal keys are in `audit.personal_keys`; the API-key adapter implements `ApiKeyLinkedTextErasureRepositoryContract` and clears a revocation note with its `revoked_by`.
- [ ] The privacy page says that a name written in free text can remain.
- [ ] The product requires at least the package versions named above.

## The report

```php
/** @api */
final readonly class ErasureReport
{
    /** @param array<string, array{deleted: int, anonymised: int, kept: int, reason: ?string}> $stores */
    public function __construct(public string $package, public string $mode, public bool $dryRun, public array $stores) {}

    public function changed(): int;   // deleted + anonymised over every store: 0 on a second run

    public function toArray(): array; // {package, mode, dry_run, stores}
}
```

- **Stores.** Every table with a personal or retained column is listed, with zero counts too. A cache the package writes with the person's data is listed as `cache:<name>`, a disk as `disk:<name>` and a further database connection as `connection:<name>`; a forgotten entry or deleted file counts as `deleted`. A retained column that keeps the person's value in cleartext by design is listed apart as `cleartext:<table>.<column>`, with its kept rows and reason.
- **Reasons.** A store with `kept > 0` names one of these reasons, and a store with `kept = 0` has `reason = null`:

| Reason                       | Meaning                                                         |
| ---------------------------- | --------------------------------------------------------------- |
| `legal_obligation`           | audit evidence                                                  |
| `security_log`               | the `auth` log, 730 days                                        |
| `consent_evidence`           | mcp-oauth consent records, until `retention_until`              |
| `encrypted_until_expiry`     | encrypted data that cannot be searched, purged by its retention |
| `cache_ttl`                  | a non-enumerable cache with a TTL of 24 hours at most           |
| `outside_organisation_scope` | a store out of scope for an organisation-scoped run             |

- **No personal data.** The report holds no ids, identifiers, tombstones or row content.

## Rules

Names and logs follow the [fleet conventions](conventions.md): the event ends with `Event` (F5), the exception for an unsupported scope with `Exception`, and log context never carries personal data (F10).

1. **Idempotent.** A person with no data is normal: zero counts, no exception.
2. **One transaction per package**, on the package's connection. An eraser joins a transaction that is already open as a savepoint. A failure rolls back the package's writes and is rethrown. Nothing is atomic across packages: the product's resumable request is what makes a partial run safe.

    **Exception: batches with resume.** An eraser may commit in batches when one transaction would be too large, for example because a person can have so many rows that the run holds its locks for long or passes the job timeout, rolls back and starts over on every retry. All of these conditions apply:
    - **Bounded batches.** Each batch has a fixed maximum size and its own transaction on the package's connection. When it commits, its rows are completely erased. A failure rolls back the current batch only and is rethrown.
    - **Resume without a cursor.** Erased rows no longer match the person, so calling `erase()` again continues with the rows that are left.
    - **Caches per batch.** The eraser forgets the cache entries of a batch right after its commit, because an erased row may no longer lead to them (rule 6).
    - **One event.** Only the run that finishes dispatches `SubjectErasedEvent`. Its report counts every batch of that run. After a failed run, the next report and event count only the rows that were left, and the package's documentation says so.
    - **Caller's transaction.** Inside a transaction that is already open, the batches are savepoints: a rollback by the caller undoes all of them, forgets no cache entry and dispatches no event. The documentation tells callers to erase a person with many rows outside a transaction, because the caller's transaction keeps every lock until it ends.
    - **Own tests and a decision record.** The suite below seeds fewer rows than one batch, so it does not see the batches. The package tests with more rows than one batch that a run resumes after a failure in a later batch, that the finishing run dispatches one event, and that a caller's rollback undoes every batch. A decision record in the package says why one transaction is too large.

3. **Dry run** writes nothing, forgets nothing, dispatches nothing, and returns the counts that a real run would return.
4. **Events.** After commit, a real run dispatches `Qiick\<Package>\Events\SubjectErasedEvent(ErasureReport $report)` and no other package event that carries an identifier. Listeners never write the person's data anywhere, the audit log included.
5. **Explicit, not cascade.** The eraser handles every personal column itself. Foreign-key cascades stay only as a safety net.
6. **Caches.** The eraser forgets after commit every cache entry it can key from the person's data. A cache it cannot enumerate needs a TTL of 24 hours at most and is reported as `cache_ttl`.
7. **No user row.** No eraser deletes the user row. Only the product's access step does.
8. **Only this person's rows.** Rows that belong to no one, such as tokens whose client is gone, are left to the scheduled prune (F9). An eraser neither deletes nor counts them, so the zero counts of rule 1 stay true.

## The package conformance suite (`tests/Erasure/`)

**When the sync adds it.** The suite is opt-in, so a re-sync never turns a package red before it has an eraser. A package sets `"erasure": true` in `qiick-standards.json` in the PR that adds its eraser, and from then on the sync writes:

- `ErasureConformanceTest.php`, `Support/` and `run.mjs`: managed, never edited in the package;
- `fixture.php`: written once and owned by the package.

`erasure` is a top-level flag like `package`, not a key of `conventions`: it turns on a synced test suite, as `php` turns on the architecture test, while `conventions` only scopes the static F-checks and their divergences. A package with no personal data sets `"erasure": false` with its reason written next to it, `"erasureExemptReason": "The package stores no personal data."`. While a package (`"package": true`) has set neither, or has set `false` without a reason, the standards check prints a warning; once `CHANGELOG.md` has a stable `## [1.x.y]` section (the 1.0 release PR adds it), it is an error, so no package reaches 1.0 undecided or exempt without a reason. Once it opts in, the suite has one red test until `fixture.php` returns a fixture. The opt-in needs `"php": true`, and the package's CI must run `node tests/Erasure/run.mjs` as a step of its own (`- run: node tests/Erasure/run.mjs`, nothing else on the line) in the job that runs Pest; the standards check fails otherwise, and also when the job could tolerate the step's failure (a `continue-on-error` that is not `false`, in any quoting or as an expression, a `set +e`, a custom `shell:`, an `if:` on the step), or when `qiick-standards.json` lists the repo's `requiredChecks` and none of them is exactly the job's name (a `${{ }}` in the name matches one matrix value). The check reads the workflow text, not the YAML: a job that never runs on pull requests, or a matrix leg that skips the step, is the review's to catch. The script runs `vendor/bin/pest tests/Erasure` by path, so no `phpunit.xml` exclusion, suite or group filter can leave the suite out, and fails unless the JUnit report shows every check of `ErasureConformanceRunner::CHECKS` passed. The test loads `Support/` from its own folder, never through Composer, so a package's autoload mapping of `Qiick\Standards\Erasure` cannot swap in another runner: the suite fails instead. A package that opts out again loses the managed suite on its next sync; its `fixture.php` stays. The package's `tests/Pest.php` extends its test case into `tests/Erasure` (for example `pest()->extend(PackageTestCase::class)->in('Feature', 'Unit', 'Erasure')`), and that test case gives every test a freshly migrated database.

**The fixture** implements `Qiick\Standards\Erasure\Support\ErasureFixture`:

| Method                                                         | What it gives the suite                                                                                                                                                                                                                                                                                                                                                |
| -------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `packageName()`                                                | the Composer name                                                                                                                                                                                                                                                                                                                                                      |
| `eraserClass()`                                                | the eraser class                                                                                                                                                                                                                                                                                                                                                       |
| `connectionName()`                                             | the connection of the package's stores                                                                                                                                                                                                                                                                                                                                 |
| `tables()`                                                     | every column of every table of the migrated schema (Laravel skeleton tables such as `users` and `migrations` may be left out), classified `personal`, `retained` (survives by design: a reference to a tombstone, an encrypted payload) or `other`                                                                                                                     |
| `makePerson()`                                                 | an `ErasurePerson::fresh($userId)` plus the user row when the package needs one; the user key has at least 6 characters (a UUID or a set six-digit id), so E7 can search for it. Its `identifiers` are the seeded verified email, username and display name; the suite passes the eraser only `searchKeys()` (the email and the recorded IP, `otherPersonalValues[0]`) |
| `seed()`                                                       | the person's data in every store, in an organisation when given                                                                                                                                                                                                                                                                                                        |
| `supportsOrganisationScope()` and `organisationScopedTables()` | how organisation-scoped runs behave; a table of `additionalConnections()` is named `connection:table`                                                                                                                                                                                                                                                                  |
| `cacheKeys()`                                                  | per cache store (the default one by its name too), every key `seed()` writes, all of which a real run must forget; the same key in two stores is two entries                                                                                                                                                                                                           |
| `call()`                                                       | `$erase()` for most packages; access wraps it in the transaction that also deletes the user                                                                                                                                                                                                                                                                            |
| `retainedCleartextColumns()`                                   | the `retained` columns that keep the person's value as seeded by design (cleartext, or a payload encrypted until expiry), `table.column` or `connection:table.column` => a standard kept reason; every other retained column must change: a tombstone written by the run                                                                                               |
| `diskPaths()`                                                  | per storage disk, the glob patterns of the person's files; `seed()` writes at least one on each                                                                                                                                                                                                                                                                        |
| `additionalConnections()`                                      | further database connections that hold the person's rows, every table and column classified as in `tables()`; `seed()` fills every personal column on them                                                                                                                                                                                                             |

**Caches are the fixture's responsibility.** E13 sees only the cache keys `seed()` writes; a key the package writes only at runtime (a logout revocation, a rate-limit counter) is invisible to it unless `seed()` runs the package code that writes it. So the fixture's class docblock lists every cache the package uses with the person's data, by store name and key pattern, and `seed()` writes one entry in each. A cache missing from that list is a fixture bug the review must catch; the suite cannot. The same holds for disks and connections: the suite scans only the ones `diskPaths()` and `additionalConnections()` declare. Raw Redis keys written outside Laravel's cache and payloads of queued jobs are not package stores the suite can scan: they stay product duties (below).

| Check | Fails when                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                   |
| ----- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| E1    | the eraser, `ErasureReport`, the constants or `Events\SubjectErasedEvent` differ from the pinned shape                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                       |
| E2    | a person with no data throws, writes, reports a non-zero count, lets a value of the person reach the report, a package event or a log record, or gets no single `SubjectErasedEvent`                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                         |
| E3    | `seed()` left a personal column (on any connection), a declared disk or a declared connection empty; after a `delete` or `anonymise` run a personal column on any connection still holds a value `seed()` wrote, a `retained` or `other` column still holds a search marker (a public UUID, the verified email or the recorded IP) as a whole token, ignoring case, with the mailbox and IP boundaries of laravel-audit `1.0.0-rc.13`, or another seeded personal value moved there whole (a name, or a longer mailbox such as `office.<email>`, in free text outside a personal column may stay), a `retained` column keeps a value as seeded without being declared and reported as `cleartext:<table>.<column>`, or a declared disk or connection still holds a file or row of the person |
| E3b   | two tables of one connection share a name in different schemas (PostgreSQL), a table of the migrated schema, or of a declared further connection, or one of its columns is unclassified, a classified column does not exist, a seeded value is the whole value of an `other` column (a username included), or a search marker sits in one as a whole token, a declared cleartext column is not `retained` or names no standard kept reason, or a table with personal or retained columns is system-versioned (MariaDB)                                                                                                                                                                                                                                                                       |
| E4    | a second run reports `changed() > 0`                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                         |
| E5    | a dry run, in `delete` or `anonymise` mode, changes a row on any declared connection, a declared file's content or a declared cache entry, dispatches a package event, writes any cache entry, lets the user key, a public id, a seeded identifier or a seeded personal value reach its report or a log record (as E7), or predicts other counts than the real run                                                                                                                                                                                                                                                                                                                                                                                                                           |
| E6    | in a `delete` or `anonymise` run, another person's rows, files or cache entries change, also those of a colleague whose rows hold the person's username, display name and an unverified address that the person's rows hold too                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                              |
| E7    | the user key is shorter than 6 characters, or, in a `delete` or `anonymise` run, global or organisation-scoped, the user key, a public id, a seeded identifier or a value `seed()` wrote into a personal column reaches the report, a package event or a log record                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                          |
| E8    | in a `delete` or `anonymise` run, global or organisation-scoped: inside a caller's transaction that rolls back, a run dispatches `SubjectErasedEvent`; or a real run does not dispatch exactly one, at the caller's transaction level                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                        |
| E9    | in a `delete` or `anonymise` run, a run on the seeded data writes nothing; or a failure injected at its last write leaves a change in any declared store (every connection, the declared files and cache entries), or is swallowed                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                           |
| E10   | the scoped tables do not resolve to classified tables, `seed()` left one empty, or an organisation-scoped `delete` or `anonymise` run changes another organisation's rows or an out-of-scope store                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                           |
| E11   | invalid input (an empty, whitespace-only or non-string identifier included) is accepted, throws another exception, or is echoed in the message (a non-string identifier too) or in a log record                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                              |
| E12   | the fixture supports an organisation scope with no scoped table or one that is not a classified table with a personal column, `seed()` left a scoped table or one of its personal columns empty, or an organisation-scoped `delete` or `anonymise` run leaves a value `seed()` wrote, or a seeded value, in a personal column of that organisation's scoped tables, or, in any column of a scoped table, a search marker as a whole token or another seeded personal value moved there whole (an earlier run's tombstone does not count)                                                                                                                                                                                                                                                     |
| E13   | in a `delete` or `anonymise` run, `seed()` writes an undeclared cache entry or misses a declared one, the report lists no `cache:<name>` store or counts nothing forgotten, a declared entry survives, or the run writes an entry that holds a value of the person and survives                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                              |
| E14   | without organisation support, a scoped run does not throw `OrganisationScopeUnsupportedException`, writes, or logs a value of the person                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                     |

**Engines.** The suite runs on the package's own test database, and the harness that proves it runs on the engines and versions of the package matrix (`standards/package-matrix.json`): SQLite, PostgreSQL 17, MySQL 8.4 and MariaDB 11.4. MariaDB's system-versioned tables keep every erased row in a history the suite's queries cannot see, so a table with personal or retained columns must not use system versioning (E3b). PostgreSQL 17, MySQL 8.4 and SQLite have no built-in system versioning; a package that adds history some other way (a trigger, an audit or temporal extension) declares that table in `tables()` and erases it like any other store.

Run `node tests/Erasure/run.mjs` on SQLite and in each server database job. Use the shared `run-databases` guard for the server database invocations, just as for the other steps in those jobs. The standards check still requires at least one unconditional invocation. When `requiredChecks` is configured, that invocation must be in a required job. The shared package matrix enables server database steps for changes to `src/Erasure/`, `tests/Erasure/`, the test bootstrap (`tests/Pest.php`, `*TestCase.php`, `phpunit.xml`), or workflow YAML files that could contain the erasure step. The docs-only rule still applies.

**Known limits, tracked.** E9 counts and injects writes on the package's connection only (#250); the leak scans skip seeded values shorter than 6 characters, `retained` values and non-marker values in files and new cache keys (#251); the report's counts are checked for shape, not against what changed (#252).

The suite proves one package's eraser. It is not an Art. 17 certificate: the product's C17 check proves the whole erasure.

## The product orchestrator

Each product owns an `erasure_requests` table:

| Column            | Meaning                                                                      |
| ----------------- | ---------------------------------------------------------------------------- |
| `id`              | uuid, the case id                                                            |
| `mode`            | `delete` or `anonymise`                                                      |
| `organisation_id` | null to erase the person, a UUID to remove them from that organisation       |
| `status`          | `pending`, `running`, `completed`, `failed`                                  |
| `steps`           | JSON per package: `pending` / `done` and the report counts                   |
| `subject`         | **encrypted** snapshot: `userId`, `userPublicId`, `publicIds`, `identifiers` |
| bookkeeping       | `requested_at`, `completed_at`, `attempts`, `last_error_code`                |

**Rules for both branches:**

- **One open request per person and organisation**, created under a lock on the user row. A full erasure supersedes an open organisation request.
- **Resume.**
    - Each step is marked `done` when its eraser returns.
    - A failure records `failed` and a code, with no message text.
    - A retry replays the steps that are not `done`, from the snapshot, never from the `User` model.
    - A snapshot that cannot be decrypted sets `snapshot_unreadable` and escalates to an admin, without retrying.
- **Close** in one transaction: `completed`, `completed_at`, `subject = null`. Just before it, the orchestrator writes one "erasure completed" audit entry with the case id and the counts.

**Erase the person** (`organisation_id` null):

| Step | What happens                                                                                                                                                                                                                                                                             |
| ---- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| 0    | Check Art. 17(3), and offer the export first if the person asked for one. Then, in one transaction: write the request and snapshot, set an unusable password, null `remember_token` and delete the user's sessions. From then on, the user provider refuses the user on every login path |
| 1    | mcp-oauth (`GrantStoreContract::eraseForUser()`), then api-keys: every credential, revoked by owner                                                                                                                                                                                      |
| 2    | oidc                                                                                                                                                                                                                                                                                     |
| 3    | outbound: pending deliveries with the person's `subject_public_id` become `Cancelled` with a null payload. Collect the Art. 19 recipients before this step                                                                                                                               |
| 4    | http-basics, settings, then the product's own tables                                                                                                                                                                                                                                     |
| 5    | In one transaction on the users connection: `AccessEraser`, then `forceDelete()` of the user                                                                                                                                                                                             |
| 6    | audit, last                                                                                                                                                                                                                                                                              |
| 7    | close                                                                                                                                                                                                                                                                                    |

**Remove the person from an organisation** (`organisation_id` set). There is no lock-out and no user delete. The snapshot holds only that organisation's principal and its keys.

| Step | What happens                                                          |
| ---- | --------------------------------------------------------------------- |
| 0    | Write the request and deactivate that principal                       |
| 1    | mcp-oauth (`GrantStoreContract::eraseForPrincipals()`), then api-keys |
| 2    | http-basics and the product's organisation tables                     |
| 3    | `AccessEraser`                                                        |
| 4    | audit                                                                 |
| 5    | close                                                                 |

oidc, settings and outbound are not called in this branch.

## Product duties no package can do

- the Art. 17(3) check;
- the export first, when asked for;
- answering within one month (Art. 12(3));
- telling recipients (Art. 19);
- legal hold;
- backup and log retention;
- queued jobs that carry personal data, and raw Redis keys written outside Laravel's cache;
- Art. 18 restriction.

Webhook payloads carry public ids, not personal data. An admin or export lookup by a user id with no user row returns 404.
