<!-- Generated from qiick-io/app-ui standards: do not edit, run the sync. The agent files hold the core of this page and point here. -->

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

Every date column is `dateTime`, never MySQL `TIMESTAMP`, and is written in UTC (F8). C79 checks it; only MySQL and MariaDB tell the two types apart, so it passes on PostgreSQL and SQLite.

## Email

Lower-case comparison is the fleet's identity rule: Fortify looks the account up by the lower-cased input, laravel-oidc links an SSO identity to the account with the lower-cased `email` claim, and an invitation or password reset is sent to the address the account holds. Two rows that differ only by case break all three: on PostgreSQL and SQLite a plain unique index accepts both, and the SSO link or the reset can land on the wrong account.

- **The model** uses `App\Traits\NormalisesUserEmailTrait`. Its mutator lower-cases and trims every value assigned to `email`, so the FormRequest `lowercase` rule is a second guard, not the only one.
- **The database** rejects a case variant even from a raw insert:
    - **PostgreSQL:** a unique index on `lower(email)` (`users_email_lower_unique`) next to the plain unique index, which serves `where email = ?`.
    - **SQLite:** the `NOCASE` column collation. An expression index would not survive the table rebuild of a later `->change()`; a column collation does, as long as the `->change()` repeats it.
    - **MySQL and MariaDB:** the connection's `utf8mb4_unicode_ci` collation already compares case-insensitively; never give `email` a `_bin` collation. The `_ci` collation also ignores accents, so `mário@x.it` and `mario@x.it` count as one address: stricter than needed, never a duplicate.
- **Limits:** SQLite's `NOCASE` and `lower()` fold ASCII only; the model's `mb_strtolower` covers the rest for every write that goes through it. Lookups compare against the stored canonical form, so code that searches by email lower-cases and trims the input first (Fortify does).

## Adopting it

- **Before the first stable release:** edit the product's `create_users_table` migration to the stub's shape and run `migrate:fresh --seed`.
- **After it (released products):** additive migrations only (F21). First a migration that finds every group of rows whose `lower(trim(email))` is equal; when it finds any, it stops with a report of the affected user ids and never merges or deletes an account (an operator decides which one keeps the address). Then it lower-cases and trims the stored values and adds the engine's constraint. On MySQL and MariaDB it also changes the `TIMESTAMP` date columns to `DATETIME` with `->change()` on the app's own connection: MySQL converts each value through the same session time zone the app reads it with, so every value the app reads stays the same (PostgreSQL and SQLite already store both types alike, so the step does nothing there). A C79 divergence cannot work around it: on PostgreSQL the check passes, and C37 then fails the divergence as stale.

## Checked by

- **C1:** the columns above exist; `public_id` and `email` are NOT NULL; `username` and `password` nullable; `timezone` defaults to UTC.
- **C78:** on every engine, a raw insert that differs from an existing email only by case fails; the user model stores `'  Mixed@Example.TEST '` as `mixed@example.test`; `fortify.lowercase_usernames` is on when Fortify is installed.
- **C79:** every date column of `users` is `DATETIME` on MySQL and MariaDB (on PostgreSQL and SQLite the check passes).
