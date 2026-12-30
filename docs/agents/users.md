> **Managed file.** Generated from qiick-io/app-ui standards. Do not edit in product repos; change `standards/` in app-ui and run the sync from your pinned app-ui ref.

# Users

Every qiick product keeps its own `users` table, but the columns that carry security stay the same shape in every product (the maintainer, 2026-12-01; baseline in `knowledge/decisions/2026-11-19-fleet-core-schema`). Groups, memberships and roles are not part of this page: they live in `qiick/laravel-access`.

- **Email:** stored lower-case and trimmed by `App\Traits\NormalisesUserEmailTrait` (synced, do not edit) on the user model, and unique case-insensitively in the database on every engine, so no write path (a FormRequest, an SSO or LDAP sync, a seeder) can create `Mario@x.it` next to `mario@x.it`. Fortify runs with `lowercase_usernames => true`.
- **Shape:** copy the columns from the migration stub `standards/php/users/0001_01_01_000000_create_users_table.php` in app-ui; product-only columns are free. Conformance C1, C78 and C79 prove the migrated table.

## Columns

| Column                                                          | Type                                      | Rule                                                                                  |
| --------------------------------------------------------------- | ----------------------------------------- | ------------------------------------------------------------------------------------- |
| `id`                                                            | bigint, primary key                       | internal only; Passport and laravel-access join on it                                 |
| `public_id`                                                     | UUID, NOT NULL, unique                    | the only id that leaves the database (F8); an IdP that names it `subject` declares C1 |
| `email`                                                         | string, NOT NULL, case-insensitive unique | lower-case and trimmed, see below                                                     |
| `username`                                                      | string, nullable, unique                  | stored lower-case                                                                     |
| `is_active`                                                     | boolean, default `true`                   | a deactivated account keeps its row and its history                                   |
| `first_name`, `last_name`                                       | string; `last_name` nullable              | the display name is derived, never a column                                           |
| `password`                                                      | string, nullable                          | null for accounts that only sign in through SSO or a directory bind                   |
| `two_factor_secret`, `two_factor_recovery_codes`                | text, nullable                            | Fortify; encrypted by Fortify, excluded from activity logs                            |
| `two_factor_confirmed_at`, `email_verified_at`, `last_login_at` | dateTime, nullable                        | UTC                                                                                   |
| `last_login_ip`                                                 | string(45), nullable                      | an IPv6 address fits in 45 characters                                                 |
| `locale`, `timezone`                                            | string, default `en` / `UTC`              | IANA time zone                                                                        |
| `remember_token`                                                | `rememberToken()`                         | Laravel                                                                               |
| `created_at`, `updated_at`                                      | dateTime, NOT NULL                        | `dateTime('created_at')`, not `timestamps()` (F8)                                     |
| `deleted_at`                                                    | dateTime, nullable                        | `softDeletesDatetime()`: every product soft-deletes users; erasure anonymises (C17)   |

Every date column is `dateTime`, never MySQL `TIMESTAMP`, and is written in UTC (F8). C79 checks it on MySQL and MariaDB, the only engines that tell the two types apart; elsewhere the suite skips it.

## Email

Lower-case comparison is the fleet's identity rule: Fortify looks the account up by the lower-cased input, laravel-oidc links an SSO identity to the account with the lower-cased `email` claim, and an invitation or password reset is sent to the address the account holds. Two rows that differ only by case break all three: on PostgreSQL and SQLite a plain unique index accepts both, and the SSO link or the reset can land on the wrong account.

- **The model** uses `App\Traits\NormalisesUserEmailTrait`. Its mutator lower-cases and trims every value assigned to `email`, so the FormRequest `lowercase` rule is a second guard, not the only one.
- **A changed address is unverified.** Every change of `email` clears `email_verified_at` and mails a verification link to the new address after the commit, whoever makes it: the person, an administrator, a command or the API. A mail failure does not undo the change. Do this in the model, so no path skips it. Erasure saves without model events and sends nothing. Otherwise SSO could link an account by an address that nobody proved.
- **The database** rejects a case variant even from a raw insert:
    - **PostgreSQL:** a unique index on `lower(email)` (`users_email_lower_unique`) next to the plain unique index, which serves `where email = ?`.
    - **SQLite:** the `NOCASE` column collation in a new `create_users_table`. An expression index would not survive the table rebuild of a later `->change()`; a column collation does, as long as the `->change()` repeats it. A released table gets the `lower(email)` unique index instead (below).
    - **MySQL and MariaDB:** the connection's `utf8mb4_unicode_ci` collation already compares case-insensitively; never give `email` a `_bin` collation. The `_ci` collation also ignores accents, so `mário@x.it` and `mario@x.it` count as one address: stricter than needed, never a duplicate.
- **Schema introspection:** Laravel's `Schema::getIndexes('users')` lists the PostgreSQL expression index with no columns; a test that reads `$index['columns'][0]` skips it.
- **Limits:** SQLite's `NOCASE` and `lower()` fold ASCII only; the model's `mb_strtolower` covers the rest for every write that goes through it. Lookups compare against the stored canonical form, so code that searches by email lower-cases and trims the input first (Fortify does).

## Adopting it

- **Before the first stable release:** edit the product's `create_users_table` migration to the stub's shape and run `migrate:fresh --seed`.
- **After it (released products):** additive migrations only (F21), and never a SQLite table rebuild (`->change()` on SQLite copies, drops and renames the table in separate statements: a write in between is lost, an interruption leaves no `users` table, and the rebuild lowers the AUTOINCREMENT high-water mark so a deleted user's id is reused). One migration; steps 2 to 4 run in one transaction, so a concurrent case variant cannot land before the index and a failure leaves nothing changed:
    1. Refuse a MySQL or MariaDB `users.email` with a case-sensitive (`_bin`, `_cs`) collation, before any write, naming the collation to change.
    2. Find every group of accounts, soft-deleted ones included, whose emails are equal in canonical form (PHP `mb_strtolower(trim())`) **or** under the database's own comparison of `LOWER(TRIM(email))` (on MySQL `_ci` also folds accents). When there is one, stop with a report of the account ids and public ids, never the addresses, and change nothing: which account keeps the address is the operator's decision.
    3. Rewrite the stored values to the canonical form, each update conditional on the value read, and drop the password reset tokens under the old **and** the new spelling of a rewritten address (one under the new spelling may belong to another, deleted account; the person requests a new link). A `_ci` collation can still fold a pair the preflight kept apart (PHP `trim()` removes a tab, SQL `TRIM` does not): the update then fails on the index, and the migration names both accounts and rolls back.
    4. Add a `lower(email)` unique index on PostgreSQL **and** SQLite (`CREATE INDEX` does not rebuild the table). Laravel cannot carry that index across a later SQLite rebuild of `users` (`dropColumn`, `->change()`), so such a migration or test drops it first and creates it again after.
- **Released date columns:** converting a MySQL `TIMESTAMP` to `DATETIME` in place reads every value through the session time zone, so in a non-UTC session two instants of a DST overlap become one. A released product keeps its `TIMESTAMP` columns and declares a C79 divergence with its plan (a UTC-pinned additive backfill in a later release); C79 is skipped on PostgreSQL and SQLite, so the divergence never looks stale there.

## Checked by

- **C1:** the columns above exist; `public_id` and `email` are NOT NULL; `username` and `password` nullable; `timezone` defaults to UTC.
- **C78:** on every engine, a raw insert that differs from an existing email only by case fails; the user model stores `'  Mixed@Example.TEST '` as `mixed@example.test`; `fortify.lowercase_usernames` is on when Fortify is installed.
- **C79:** every date column of `users` is `DATETIME` on MySQL and MariaDB; skipped on PostgreSQL and SQLite.
