<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The data a populated install of the last release holds, and what an upgrade must keep of it
 * (#792, #794). Two rehearsals share it, so there is one definition of "the data survived":
 *
 * - `tests/Upgrade/ReleaseUpgradeRehearsalTest.php` migrates a database to the release tag's
 *   migrations, seeds it, runs this branch's migrations and checks;
 * - `scripts/e2e/install-upgrade.sh` seeds a real `composer create-project` install of the
 *   previous release and checks it after `externa:upgrade` (through `upgrade-fixtures.php`).
 *
 * It uses the query builder only, never models: it also runs inside the previous release,
 * where this branch's models describe columns that do not exist yet.
 *
 * Fixtures are grouped by the migration that reads them, and a group is seeded only while that
 * migration is pending. Once a release ships its groups seed nothing and can be deleted; a new
 * data migration adds a group here. Every expectation is re-expressed from the migration's
 * docblock, never copied from its code, so a wrong translation fails instead of confirming itself.
 *
 * The invariants checked for every table, fixture or not:
 * - no row is lost (a row is found again by `id`, or by its whole content when there is none);
 * - no column a row keeps is rewritten, identity columns (`key_hash`, `key_prefix`) and
 *   `updated_at` included, except where a migration's docblock says it rewrites that value.
 */
final class ReleaseUpgradeFixtures
{
    public const API_KEY_SCOPES_MIGRATION = '2026_11_17_170100_translate_api_key_permissions_to_scopes';

    public const THEME_PRESETS_MIGRATION = '2026_11_17_152952_rename_theme_presets_to_italian_names';

    public const PENDING_TOOL_CALL_API_KEY_MIGRATION = '2026_11_11_115827_add_api_key_id_to_pending_tool_calls_table';

    public const API_KEY_OAUTH_CLIENT_MIGRATION = '2026_11_19_100004_add_oauth_client_id_to_api_keys_table';

    /**
     * Copies `users.oidc_sub` into `user_identities` for the saved issuer (#827).
     */
    public const LEGACY_OIDC_SUBJECTS_MIGRATION = '2026_11_20_000000_import_legacy_oidc_subjects';

    /**
     * Adds and backfills `users.public_id` UUID v7 (#827 step 2).
     */
    public const USERS_PUBLIC_ID_MIGRATION = '2026_11_20_120000_add_public_id_to_users_table';

    /**
     * Adds `settings.scope_ref`, backfills from `scope_id`, and drops duplicate instance rows (#827 step 4).
     */
    public const SETTINGS_SCOPE_REF_MIGRATION = '2026_11_20_140000_add_scope_ref_to_settings_table';

    /**
     * Lower-cases and trims stored `users.email`, then makes it unique case-insensitively (users standard).
     */
    public const USERS_EMAIL_CASE_MIGRATION = '2026_12_01_100000_make_users_email_case_insensitive';

    /**
     * Emails a 1.5.x install could hold (no FormRequest lower-cased them), and the stored form
     * the docblock promises: lower-case, no surrounding spaces.
     *
     * @var array<string, string>
     */
    private const CANONICAL_EMAIL_BY_LEGACY_EMAIL = [
        'Mixed.Case@Example.COM' => 'mixed.case@example.com',
        '  padded-upgrade@example.com ' => 'padded-upgrade@example.com',
        'already-lower@example.com' => 'already-lower@example.com',
    ];

    /**
     * Issuer a 1.5.x install would have saved under Settings → Authentication & Security.
     */
    public const LEGACY_OIDC_ISSUER = 'https://idp.example.com/realms/externa';

    public const API_KEYS_ROLE_RESTRICT_MIGRATION = '2026_11_22_094151_change_api_keys_role_id_to_restrict_on_delete';

    /**
     * Cache tables: the upgrade clears them on purpose (`optimize:clear`).
     */
    /**
     * Turns the unique index of user_group_user, user_group_role and taggables into their primary key.
     */
    public const PIVOT_PRIMARY_KEYS_MIGRATION = '2026_12_03_113723_key_group_pivots_and_taggables_with_primary_keys';

    private const DISPOSABLE_TABLES = ['cache', 'cache_locks'];

    /**
     * Tables the upgrade itself writes to (`migrate` and `externa:sync-permissions`): rows may be added
     * or touched, never lost. `user_identities` is created and filled by the OIDC package + import.
     */
    private const TABLES_WRITTEN_BY_THE_UPGRADE = ['migrations', 'permissions', 'roles', 'role_has_permissions', 'user_identities'];

    /**
     * The `files_scope` values 1.4.0 could hold, and the files scope the docblock promises:
     * `read` → read, `all` → write, `none` or anything else → none.
     *
     * @var array<string, string|null>
     */
    private const FILES_ACCESS_BY_LEGACY_FILES_SCOPE = [
        'all' => 'write',
        'read' => 'read',
        'none' => null,
        'everything' => null,
    ];

    /**
     * Stored MCP `scopes` (SQL NULL as the empty key), and the MCP scope the docblock promises:
     * `mcp:read` → read, `mcp:read` + `mcp:write` → write, `mcp:write` alone, other entries and
     * anything that is not a JSON list → none. Every value is valid JSON: PostgreSQL, MySQL and
     * MariaDB refuse anything else in a json column, so no install outside SQLite can hold it.
     *
     * @var array<string, string|null>
     */
    private const MCP_ACCESS_BY_LEGACY_SCOPES = [
        '' => null,
        '[]' => null,
        '["mcp:read"]' => 'read',
        '["mcp:write"]' => null,
        '["mcp:read","mcp:write"]' => 'write',
        '["mcp:write","mcp:read"]' => 'write',
        '["mcp:read","admin:all","MCP:WRITE"]' => 'read',
        '{"mcp:read":true}' => null,
        '"mcp:read"' => null,
    ];

    /**
     * One project per row: the stored preset, its brand hexes, and the preset the docblock
     * promises (null = the row is left alone: a custom hex wins over the preset). An empty hex
     * is no custom colour.
     *
     * @var list<array{preset: string, projectColor: string|null, projectColorDark: string|null, expectedPreset: string|null}>
     */
    private const THEME_PRESET_PROJECTS = [
        ['preset' => 'teal', 'projectColor' => null, 'projectColorDark' => null, 'expectedPreset' => 'ottanio'],
        ['preset' => 'indigo', 'projectColor' => null, 'projectColorDark' => null, 'expectedPreset' => 'indaco'],
        ['preset' => 'violet', 'projectColor' => null, 'projectColorDark' => null, 'expectedPreset' => 'ametista'],
        ['preset' => 'rose', 'projectColor' => null, 'projectColorDark' => null, 'expectedPreset' => 'robbia'],
        ['preset' => 'slate', 'projectColor' => null, 'projectColorDark' => null, 'expectedPreset' => 'ardesia'],
        ['preset' => 'blue', 'projectColor' => null, 'projectColorDark' => null, 'expectedPreset' => 'ottanio'],
        ['preset' => 'neon', 'projectColor' => null, 'projectColorDark' => null, 'expectedPreset' => 'ottanio'],
        ['preset' => 'ardesia', 'projectColor' => null, 'projectColorDark' => null, 'expectedPreset' => 'ardesia'],
        ['preset' => 'blue', 'projectColor' => '#112233', 'projectColorDark' => null, 'expectedPreset' => null],
        ['preset' => 'rose', 'projectColor' => null, 'projectColorDark' => '#38bdf8', 'expectedPreset' => null],
        ['preset' => 'rose', 'projectColor' => '', 'projectColorDark' => null, 'expectedPreset' => 'robbia'],
    ];

    /**
     * Project ids of the theme fixtures start here, clear of any project an install has.
     */
    private const FIRST_FIXTURE_PROJECT_ID = 9001;

    private const FIXTURE_CREATED_AT = '2026-03-04 05:06:07';

    private const FIXTURE_UPDATED_AT = '2026-04-05 06:07:08';

    /**
     * Seed the fixtures of every pending data migration, then snapshot the whole database.
     *
     * @param  list<string>  $pendingMigrations  migration names (no `.php`) the upgrade will run
     * @return array<string, mixed> JSON-serialisable snapshot for {@see violations()}
     *
     * @throws RuntimeException when a migration said to be pending already ran on this database
     */
    public static function seed(array $pendingMigrations): array
    {
        $ranMigrations = DB::table(self::migrationsTable())->pluck('migration')->all();
        $seededGroups = [];
        $expectations = [];

        foreach (self::fixtureGroups() as $migration => $seedGroup) {
            if (! in_array($migration, $pendingMigrations, true)) {
                continue;
            }

            if (in_array($migration, $ranMigrations, true)) {
                throw new RuntimeException("{$migration} is said to be pending but already ran on this database.");
            }

            $expectations[$migration] = $seedGroup();
            $seededGroups[] = $migration;
        }

        if (in_array(self::USERS_PUBLIC_ID_MIGRATION, $seededGroups, true)) {
            $expectations[self::USERS_PUBLIC_ID_MIGRATION] = [
                'userIds' => $expectations[self::USERS_PUBLIC_ID_MIGRATION],
                'deletedUserId' => self::seedDeletedNewestUser(),
            ];
        }

        if (in_array('2026_12_03_114009_import_ownerless_api_key_grants', $pendingMigrations, true)) {
            self::seedActiveImportAdministrator();
        }

        return self::roundTripped([
            'seededGroups' => $seededGroups,
            'expectations' => $expectations,
            'tables' => self::snapshotTables(),
        ]);
    }

    /** A populated upgrade has a responsible human. The no-administrator refusal has its own fixture. */
    private static function seedActiveImportAdministrator(): void
    {
        $role = DB::table('roles')->where('name', 'super-admin')->where('guard_name', 'web');
        $roleId = $role->value('id') ?? DB::table('roles')->insertGetId(['name' => 'super-admin', 'guard_name' => 'web']);
        $user = [
            'first_name' => 'Installation',
            'last_name' => 'Administrator',
            'email' => 'legacy-api-import-admin@example.test',
            'password' => 'fixture-only',
            'is_active' => true,
            'email_verified_at' => self::FIXTURE_CREATED_AT,
            'created_at' => self::FIXTURE_CREATED_AT,
        ];

        if (Schema::hasColumn('users', 'public_id')) {
            $user['public_id'] = (string) Str::uuid7();
        }

        $userId = DB::table('users')->insertGetId($user);
        DB::table('model_has_roles')->insert(['model_id' => $userId, 'model_type' => 'App\Models\User', 'role_id' => $roleId]);
    }

    /**
     * Everything the upgrade broke, as readable sentences; an empty list is a passed upgrade.
     *
     * @param  array<string, mixed>  $snapshot  what {@see seed()} returned before the upgrade
     * @return list<string>
     */
    public static function violations(array $snapshot, bool $shouldCheckUpgradeWrittenColumns = false): array
    {
        /** @var list<string> $seededGroups */
        $seededGroups = $snapshot['seededGroups'];
        /** @var array<string, array<string, mixed>> $expectations */
        $expectations = $snapshot['expectations'];
        /** @var array<string, array{keyColumn: string|null, rows: array<string, array<string, string|null>>}> $tablesBefore */
        $tablesBefore = $snapshot['tables'];

        $tablesAfter = self::snapshotTables();
        $ranMigrations = DB::table(self::migrationsTable())->pluck('migration')->all();
        $violations = [];

        foreach ($seededGroups as $migration) {
            if (! in_array($migration, $ranMigrations, true)) {
                $violations[] = "{$migration} did not run.";
            }
        }

        foreach ($tablesBefore as $table => $tableBefore) {
            if (in_array($table, self::DISPOSABLE_TABLES, true)) {
                continue;
            }

            if (! isset($tablesAfter[$table])) {
                $violations[] = "Table {$table} is gone.";

                continue;
            }

            foreach ($tableBefore['rows'] as $rowKey => $rowBefore) {
                $rowAfter = $tablesAfter[$table]['rows'][$rowKey] ?? null;

                if ($rowAfter === null && $tableBefore['keyColumn'] === null) {
                    // A composite pivot can gain new columns during an additive upgrade.
                    $rowAfter = self::findProjection($rowBefore, $tablesAfter[$table]['rows']);
                }

                if ($rowAfter === null) {
                    // JSON round-trip may cast numeric id keys to int; droppedIds stay strings.
                    $droppedSettingIds = array_map(
                        strval(...),
                        $expectations[self::SETTINGS_SCOPE_REF_MIGRATION]['droppedIds'] ?? [],
                    );

                    if (
                        $table === 'settings'
                        && in_array(self::SETTINGS_SCOPE_REF_MIGRATION, $seededGroups, true)
                        && in_array((string) $rowKey, $droppedSettingIds, true)
                    ) {
                        continue;
                    }

                    if (in_array('2026_12_03_113725_backfill_access_role_groups', $ranMigrations, true)
                        && self::hasPreservedAccessAssignment($table, $rowBefore, $tablesAfter[$table]['rows'])) {
                        continue;
                    }

                    $violations[] = "{$table} row {$rowKey} is lost.";

                    continue;
                }

                if (! $shouldCheckUpgradeWrittenColumns && in_array($table, self::TABLES_WRITTEN_BY_THE_UPGRADE, true)) {
                    continue;
                }

                foreach (array_intersect_key($rowBefore, $rowAfter) as $column => $valueBefore) {
                    if ($rowAfter[$column] !== $valueBefore && ! self::isRewrittenByAMigration($seededGroups, $table, $rowBefore, $column)) {
                        $violations[] = "{$table} row {$rowKey}: {$column} was rewritten from ".var_export($valueBefore, true).' to '.var_export($rowAfter[$column], true).'.';
                    }
                }
            }
        }

        if (in_array(self::API_KEY_SCOPES_MIGRATION, $seededGroups, true)) {
            /** @var array<string, list<string>> $scopesByApiKeyId */
            $scopesByApiKeyId = $expectations[self::API_KEY_SCOPES_MIGRATION];
            array_push($violations, ...self::apiKeyScopeViolations($scopesByApiKeyId, $tablesAfter['api_keys']['rows'] ?? []));
        }

        if (in_array(self::THEME_PRESETS_MIGRATION, $seededGroups, true)) {
            /** @var array<string, string|null> $presetsBySettingId */
            $presetsBySettingId = $expectations[self::THEME_PRESETS_MIGRATION];
            array_push($violations, ...self::themePresetViolations($presetsBySettingId, $tablesBefore['settings']['rows'], $tablesAfter['settings']['rows'] ?? []));
        }

        if (in_array(self::API_KEY_OAUTH_CLIENT_MIGRATION, $seededGroups, true)) {
            /** @var list<string> $apiKeyIds */
            $apiKeyIds = $expectations[self::API_KEY_OAUTH_CLIENT_MIGRATION];

            foreach ($apiKeyIds as $apiKeyId) {
                $apiKeyRowAfter = $tablesAfter['api_keys']['rows'][$apiKeyId] ?? [];

                if (! array_key_exists('oauth_client_id', $apiKeyRowAfter) || $apiKeyRowAfter['oauth_client_id'] !== null) {
                    $violations[] = "api_keys row {$apiKeyId}: an API key from before OAuth must stay an API key (oauth_client_id null), got ".var_export($apiKeyRowAfter['oauth_client_id'] ?? 'no column', true).'.';
                }
            }
        }

        if (in_array(self::PENDING_TOOL_CALL_API_KEY_MIGRATION, $seededGroups, true)) {
            /** @var list<string> $pendingToolCallIds */
            $pendingToolCallIds = $expectations[self::PENDING_TOOL_CALL_API_KEY_MIGRATION];

            foreach ($pendingToolCallIds as $pendingToolCallId) {
                $apiKeyId = $tablesAfter['pending_tool_calls']['rows'][$pendingToolCallId]['api_key_id'] ?? null;

                if ($apiKeyId !== null) {
                    $violations[] = "pending_tool_calls row {$pendingToolCallId}: api_key_id should stay null, got {$apiKeyId}.";
                }
            }
        }

        if (in_array(self::LEGACY_OIDC_SUBJECTS_MIGRATION, $seededGroups, true)) {
            /** @var array{issuer: string, subjectsByUserId: array<string, string>} $oidcExpectations */
            $oidcExpectations = $expectations[self::LEGACY_OIDC_SUBJECTS_MIGRATION];
            array_push($violations, ...self::legacyOidcSubjectViolations($oidcExpectations));
        }

        if (in_array(self::API_KEYS_ROLE_RESTRICT_MIGRATION, $seededGroups, true)) {
            /** @var array{roleIds: list<string>, apiKeyIds: list<string>} $roleRestrictExpectations */
            $roleRestrictExpectations = $expectations[self::API_KEYS_ROLE_RESTRICT_MIGRATION];
            array_push($violations, ...self::apiKeysRoleRestrictViolations($roleRestrictExpectations));
        }

        if (in_array(self::USERS_PUBLIC_ID_MIGRATION, $seededGroups, true)) {
            /** @var array{userIds: list<string>, deletedUserId: int} $publicIdExpectations */
            $publicIdExpectations = $expectations[self::USERS_PUBLIC_ID_MIGRATION];
            array_push($violations, ...self::usersPublicIdViolations($publicIdExpectations['userIds']));

            $sequenceHighWaterMark = DB::getDriverName() === 'sqlite'
                ? (int) DB::table('sqlite_sequence')->where('name', 'users')->value('seq')
                : null;

            if ($sequenceHighWaterMark !== null && $sequenceHighWaterMark < $publicIdExpectations['deletedUserId']) {
                $violations[] = "users AUTOINCREMENT fell back to {$sequenceHighWaterMark}: the deleted user id {$publicIdExpectations['deletedUserId']} would be reused.";
            }
        }

        if (in_array(self::USERS_EMAIL_CASE_MIGRATION, $seededGroups, true)) {
            /** @var array<string, string> $canonicalEmailByUserId */
            $canonicalEmailByUserId = $expectations[self::USERS_EMAIL_CASE_MIGRATION];

            foreach ($canonicalEmailByUserId as $userId => $canonicalEmail) {
                $emailAfter = $tablesAfter['users']['rows'][(string) $userId]['email'] ?? null;

                if ($emailAfter !== $canonicalEmail) {
                    $violations[] = "users row {$userId}: email should be stored as {$canonicalEmail}, got ".var_export($emailAfter, true).'.';
                }
            }
        }

        if (in_array(self::SETTINGS_SCOPE_REF_MIGRATION, $seededGroups, true)) {
            /** @var array{keeperId: string, droppedIds: list<string>, expectedValue: string, userSettingId: string, userScopeId: string} $scopeRefExpectations */
            $scopeRefExpectations = $expectations[self::SETTINGS_SCOPE_REF_MIGRATION];
            array_push($violations, ...self::settingsScopeRefViolations($scopeRefExpectations, $tablesBefore['settings']['rows']));
        }

        return $violations;
    }

    /**
     * @param  array<string, string|null>  $projection
     * @param  array<string, array<string, string|null>>  $candidates
     * @return array<string, string|null>|null
     */
    private static function findProjection(array $projection, array $candidates): ?array
    {
        ksort($projection);

        foreach ($candidates as $candidate) {
            $projected = array_intersect_key($candidate, $projection);
            ksort($projected);

            if ($projected === $projection) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Recognize the two documented movements by validating the original tuple against its provenance.
     *
     * @param  array<string, string|null>  $original
     * @param  array<string, array<string, string|null>>  $liveRows
     */
    private static function hasPreservedAccessAssignment(string $table, array $original, array $liveRows): bool
    {
        if ($table === 'model_has_roles') {
            $archivedAssignments = DB::table('archived_access_assignments')
                ->where('user_id', $original['model_id'])->where('source_key', 'like', 'role:'.$original['role_id'].':%')
                ->whereNull('restored_at')->pluck('original_assignment');

            foreach ($archivedAssignments as $assignment) {
                $archivedRow = json_decode((string) $assignment, true, flags: JSON_THROW_ON_ERROR);

                if (is_array($archivedRow) && self::findProjection($original, [array_map(self::normalizedValue(...), $archivedRow)]) !== null) {
                    return true;
                }
            }
        }

        if ($table === 'user_group_role' && DB::table('roles')->where('id', $original['role_id'])->value('name') === 'super-admin') {
            $protectedId = DB::table('user_groups')->where('split_from_group_id', $original['user_group_id'])
                ->where('is_instance', true)->value('id');

            return $protectedId !== null
                && self::findProjection([...$original, 'user_group_id' => (string) $protectedId], $liveRows) !== null;
        }

        return false;
    }

    /**
     * Seeders by the migration whose input they are; each returns its expectations.
     *
     * @return array<string, callable(): array<array-key, mixed>>
     */
    private static function fixtureGroups(): array
    {
        return [
            self::API_KEY_OAUTH_CLIENT_MIGRATION => self::seedReleasedApiKeys(...),
            self::PENDING_TOOL_CALL_API_KEY_MIGRATION => self::seedPendingToolCalls(...),
            self::THEME_PRESETS_MIGRATION => self::seedThemePresets(...),
            self::API_KEY_SCOPES_MIGRATION => self::seedApiKeys(...),
            self::LEGACY_OIDC_SUBJECTS_MIGRATION => self::seedLegacyOidcSubjects(...),
            self::API_KEYS_ROLE_RESTRICT_MIGRATION => self::seedApiKeysBoundToCustomRoles(...),
            self::USERS_PUBLIC_ID_MIGRATION => self::seedUsersWithoutPublicId(...),
            self::SETTINGS_SCOPE_REF_MIGRATION => self::seedDuplicateInstanceSettings(...),
            self::USERS_EMAIL_CASE_MIGRATION => self::seedUsersWithLegacyEmails(...),
            self::PIVOT_PRIMARY_KEYS_MIGRATION => self::seedKeylessPivots(...),
        ];
    }

    /**
     * Rows in the three 1.5.x tables that had a unique index and no primary key. The table-wide
     * invariant finds each again by content: keying the tables must keep every row unchanged.
     *
     * @return array<never, never>
     */
    public static function seedKeylessPivots(): array
    {
        foreach (['user_group_user', 'user_group_role', 'taggables'] as $table) {
            // MySQL's generated invisible primary key (my_row_id) is the release schema on such servers.
            if (collect(Schema::getIndexes($table))->contains(fn (array $index): bool => $index['primary'] && $index['columns'] !== ['my_row_id'])) {
                throw new RuntimeException("{$table} already has a primary key: seed against the release schema, not this branch.");
            }
        }

        $userId = DB::table('users')->insertGetId([
            'is_active' => true,
            'first_name' => 'Keyless',
            'last_name' => 'Pivot',
            'email' => 'keyless-pivot-upgrade@example.com',
            'password' => '$2y$12$AG/kAh9FGl311e5Mzv2qluJgB7Un2wIlKvvmXT4U6HVsGIymh2gnS',
            'locale' => 'en',
            'timezone' => 'UTC',
            'created_at' => self::FIXTURE_CREATED_AT,
            'updated_at' => self::FIXTURE_UPDATED_AT,
        ]);
        $roleId = DB::table('roles')->insertGetId(['name' => 'keyless-pivot-editor', 'guard_name' => 'web', 'created_at' => self::FIXTURE_CREATED_AT, 'updated_at' => self::FIXTURE_UPDATED_AT]);
        $groupIds = [];

        foreach (['Keyless pivot A', 'Keyless pivot B'] as $name) {
            $groupIds[] = DB::table('user_groups')->insertGetId(['name' => $name, 'created_at' => self::FIXTURE_CREATED_AT, 'updated_at' => self::FIXTURE_UPDATED_AT]);
        }

        foreach ($groupIds as $groupId) {
            DB::table('user_group_user')->insert(['user_group_id' => $groupId, 'user_id' => $userId, 'created_at' => self::FIXTURE_CREATED_AT, 'updated_at' => self::FIXTURE_UPDATED_AT]);
        }

        DB::table('user_group_role')->insert(['user_group_id' => $groupIds[0], 'role_id' => $roleId, 'created_at' => self::FIXTURE_CREATED_AT, 'updated_at' => self::FIXTURE_UPDATED_AT]);
        $tagId = DB::table('tags')->insertGetId(['name' => '{"en":"Keyless"}', 'slug' => '{"en":"keyless"}', 'created_at' => self::FIXTURE_CREATED_AT, 'updated_at' => self::FIXTURE_UPDATED_AT]);

        // The same morph id under two types: the key must include taggable_type.
        foreach (['App\\Models\\File', 'App\\Models\\CollectionItem'] as $taggableType) {
            DB::table('taggables')->insert(['tag_id' => $tagId, 'taggable_id' => 7, 'taggable_type' => $taggableType]);
        }

        return [];
    }

    /**
     * A 1.5.x-shaped users table: rows with no `public_id` column yet. After migrate every seeded
     * user (and every other user) must have a non-null UUID `public_id`.
     *
     * @return list<string> user ids that must receive a public_id
     */
    private static function seedUsersWithoutPublicId(): array
    {
        if (Schema::hasColumn('users', 'public_id')) {
            throw new RuntimeException('users.public_id already exists: seed against the release schema, not this branch.');
        }

        $userIds = [];

        foreach (['alice', 'bob', 'cara'] as $slug) {
            $userIds[] = (string) DB::table('users')->insertGetId([
                'is_active' => true,
                'first_name' => ucfirst($slug),
                'last_name' => 'PublicId',
                'email' => "public-id-upgrade-{$slug}@example.com",
                'email_verified_at' => self::FIXTURE_CREATED_AT,
                'password' => '$2y$12$AG/kAh9FGl311e5Mzv2qluJgB7Un2wIlKvvmXT4U6HVsGIymh2gnS',
                'locale' => 'en',
                'timezone' => 'UTC',
                'created_at' => self::FIXTURE_CREATED_AT,
                'updated_at' => self::FIXTURE_UPDATED_AT,
            ]);
        }

        return $userIds;
    }

    /**
     * Inserts the newest user of the database, after every other fixture, and deletes it for
     * good: on SQLite the public_id NOT NULL rebuild must not hand its id to the next user (#876).
     */
    private static function seedDeletedNewestUser(): int
    {
        $deletedUserId = (int) DB::table('users')->insertGetId([
            'is_active' => true,
            'first_name' => 'Deleted',
            'last_name' => 'Newest',
            'email' => 'public-id-upgrade-deleted-newest@example.com',
            'password' => '$2y$12$AG/kAh9FGl311e5Mzv2qluJgB7Un2wIlKvvmXT4U6HVsGIymh2gnS',
            'locale' => 'en',
            'timezone' => 'UTC',
            'created_at' => self::FIXTURE_CREATED_AT,
            'updated_at' => self::FIXTURE_UPDATED_AT,
        ]);
        DB::table('users')->where('id', $deletedUserId)->delete();

        return $deletedUserId;
    }

    /**
     * Users whose emails differ from the stored form only by case or surrounding spaces, none
     * sharing an address with another account (that case stops the migration, tested apart).
     *
     * @return array<string, string> canonical email by user id
     */
    private static function seedUsersWithLegacyEmails(): array
    {
        $canonicalEmailByUserId = [];

        foreach (self::CANONICAL_EMAIL_BY_LEGACY_EMAIL as $legacyEmail => $canonicalEmail) {
            $userRow = [
                'is_active' => true,
                'first_name' => 'Legacy',
                'last_name' => 'Email',
                'email' => $legacyEmail,
                'email_verified_at' => self::FIXTURE_CREATED_AT,
                'password' => '$2y$12$AG/kAh9FGl311e5Mzv2qluJgB7Un2wIlKvvmXT4U6HVsGIymh2gnS',
                'locale' => 'en',
                'timezone' => 'UTC',
                'created_at' => self::FIXTURE_CREATED_AT,
                'updated_at' => self::FIXTURE_UPDATED_AT,
            ];

            if (Schema::hasColumn('users', 'public_id')) {
                $userRow['public_id'] = (string) Str::uuid7();
            }

            $canonicalEmailByUserId[(string) DB::table('users')->insertGetId($userRow)] = $canonicalEmail;
        }

        return $canonicalEmailByUserId;
    }

    /**
     * @param  list<string>  $userIds
     * @return list<string>
     */
    private static function usersPublicIdViolations(array $userIds): array
    {
        $violations = [];

        if (! Schema::hasColumn('users', 'public_id')) {
            return ['users.public_id column is missing after the upgrade.'];
        }

        foreach ($userIds as $userId) {
            $publicId = DB::table('users')->where('id', $userId)->value('public_id');

            if (! is_string($publicId) || $publicId === '') {
                $violations[] = "users row {$userId}: public_id is missing after the upgrade.";

                continue;
            }

            if (! preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $publicId)) {
                $violations[] = "users row {$userId}: public_id {$publicId} is not a UUID.";
            }
        }

        $stillNull = (int) DB::table('users')->whereNull('public_id')->count();

        if ($stillNull > 0) {
            $violations[] = "users.public_id still null on {$stillNull} row(s) after the upgrade.";
        }

        if (! Schema::hasIndex('users', 'users_public_id_unique')) {
            $violations[] = 'users.public_id unique index is missing after the upgrade.';
        }

        $publicIdColumn = collect(Schema::getColumns('users'))
            ->first(fn (array $column): bool => $column['name'] === 'public_id');

        if ($publicIdColumn === null || ($publicIdColumn['nullable'] ?? true) === true) {
            $violations[] = 'users.public_id must be NOT NULL after the upgrade.';
        }

        return $violations;
    }

    /**
     * Duplicate instance rows (NULL scope_id unique hole on 1.5.x). Keeper rule: latest non-null
     * `updated_at` wins (NULL loses); then highest `id`. Includes a newer row with a *lower* id
     * and a NULL `updated_at` loser so every engine agrees.
     *
     * @return array{keeperId: string, droppedIds: list<string>, expectedValue: string}
     */
    private static function seedDuplicateInstanceSettings(): array
    {
        if (Schema::hasColumn('settings', 'scope_ref')) {
            throw new RuntimeException('settings.scope_ref already exists: seed against the release schema, not this branch.');
        }

        // Keeper first → lower id + newest updated_at; then older higher id; then NULL updated_at.
        $keeperId = (string) DB::table('settings')->insertGetId([
            'scope' => 'project',
            'scope_id' => null,
            'group' => 'project',
            'key' => 'scope_ref_upgrade_probe',
            'value' => json_encode('newer-duplicate'),
            'created_at' => '2026-02-01 00:00:00',
            'updated_at' => '2026-03-01 00:00:00',
        ]);
        $olderHigherId = (string) DB::table('settings')->insertGetId([
            'scope' => 'project',
            'scope_id' => null,
            'group' => 'project',
            'key' => 'scope_ref_upgrade_probe',
            'value' => json_encode('older-duplicate'),
            'created_at' => '2026-01-01 00:00:00',
            'updated_at' => '2026-01-01 00:00:00',
        ]);
        $nullUpdatedId = (string) DB::table('settings')->insertGetId([
            'scope' => 'project',
            'scope_id' => null,
            'group' => 'project',
            'key' => 'scope_ref_upgrade_probe',
            'value' => json_encode('null-updated-duplicate'),
            'created_at' => '2026-04-01 00:00:00',
            'updated_at' => null,
        ]);

        // A scoped row must keep its scope_id as the scope_ref string.
        $userId = (string) DB::table('users')->insertGetId([
            'is_active' => true,
            'first_name' => 'Scope',
            'last_name' => 'Ref',
            'email' => 'scope-ref-upgrade@example.com',
            'email_verified_at' => self::FIXTURE_CREATED_AT,
            'password' => '$2y$12$AG/kAh9FGl311e5Mzv2qluJgB7Un2wIlKvvmXT4U6HVsGIymh2gnS',
            'locale' => 'en',
            'timezone' => 'UTC',
            'created_at' => self::FIXTURE_CREATED_AT,
            'updated_at' => self::FIXTURE_UPDATED_AT,
        ]);
        $userSettingId = (string) DB::table('settings')->insertGetId([
            'scope' => 'user',
            'scope_id' => (int) $userId,
            'group' => 'notifications',
            'key' => 'scope_ref_user_probe',
            'value' => json_encode(true),
            'created_at' => self::FIXTURE_CREATED_AT,
            'updated_at' => self::FIXTURE_UPDATED_AT,
        ]);

        return [
            'keeperId' => $keeperId,
            'droppedIds' => [$olderHigherId, $nullUpdatedId],
            'expectedValue' => json_encode('newer-duplicate'),
            'userSettingId' => $userSettingId,
            'userScopeId' => $userId,
        ];
    }

    /**
     * @param  array{keeperId: string, droppedIds: list<string>, expectedValue: string, userSettingId: string, userScopeId: string}  $expectations
     * @param  array<string, array<string, string|null>>  $originalSettings
     * @return list<string>
     */
    private static function settingsScopeRefViolations(array $expectations, array $originalSettings): array
    {
        $violations = [];

        if (! Schema::hasColumn('settings', 'scope_ref')) {
            return ['settings.scope_ref column is missing after the upgrade.'];
        }

        if (! Schema::hasTable('settings_dedupe_archive')) {
            $violations[] = 'settings_dedupe_archive table is missing after the upgrade.';
        }

        foreach ($expectations['droppedIds'] as $droppedId) {
            if (DB::table('settings')->where('id', $droppedId)->exists()) {
                $violations[] = "settings row {$droppedId}: duplicate instance row should have been dropped.";
            }

            if (Schema::hasTable('settings_dedupe_archive')) {
                $archive = DB::table('settings_dedupe_archive')->where('id', $droppedId)->first();

                if ($archive === null || self::findProjection($originalSettings[$droppedId], [array_map(self::normalizedValue(...), (array) $archive)]) === null) {
                    $violations[] = "settings_dedupe_archive did not retain the contents of dropped settings id {$droppedId}.";
                }
            }
        }

        $keeper = DB::table('settings')->where('id', $expectations['keeperId'])->first();

        if ($keeper === null) {
            $violations[] = "settings row {$expectations['keeperId']}: keeper instance row is missing.";
        } else {
            if ((string) $keeper->scope_ref !== '') {
                $violations[] = "settings row {$expectations['keeperId']}: scope_ref is ".var_export($keeper->scope_ref, true).", expected ''.";
            }

            if ((string) $keeper->value !== $expectations['expectedValue']) {
                $violations[] = "settings row {$expectations['keeperId']}: value is ".var_export($keeper->value, true).", expected {$expectations['expectedValue']}.";
            }
        }

        $userSetting = DB::table('settings')->where('id', $expectations['userSettingId'])->first();

        if ($userSetting === null) {
            $violations[] = "settings row {$expectations['userSettingId']}: user-scoped row is missing.";
        } elseif ((string) $userSetting->scope_ref !== $expectations['userScopeId']) {
            $violations[] = "settings row {$expectations['userSettingId']}: scope_ref is ".var_export($userSetting->scope_ref, true).", expected {$expectations['userScopeId']}.";
        }

        return $violations;
    }

    /**
     * A 1.5.x-shaped SSO install: the saved issuer in project settings and users that only have
     * `users.oidc_sub`. After migrate, each subject must appear in `user_identities` for that issuer.
     *
     * @return array{issuer: string, subjectsByUserId: array<string, string>}
     */
    private static function seedLegacyOidcSubjects(): array
    {
        if (! Schema::hasColumn('users', 'oidc_sub')) {
            throw new RuntimeException('users.oidc_sub is missing: the release under test is older than OIDC.');
        }

        foreach ([
            'oidc_enabled' => true,
            'oidc_issuer' => self::LEGACY_OIDC_ISSUER,
            'oidc_client_id' => 'externa-app',
        ] as $key => $value) {
            DB::table('settings')->insert([
                'scope' => 'project',
                'scope_id' => null,
                'group' => 'project',
                'key' => $key,
                'value' => json_encode($value),
                'created_at' => self::FIXTURE_CREATED_AT,
                'updated_at' => self::FIXTURE_UPDATED_AT,
            ]);
        }

        $subjectsByUserId = [];

        foreach (['sub-upgrade-alice', 'sub-upgrade-bob', 'Sub-Case-Upgrade'] as $offset => $subject) {
            $userId = (string) DB::table('users')->insertGetId([
                'is_active' => true,
                'first_name' => 'Oidc',
                'last_name' => 'Upgrade'.$offset,
                'email' => "oidc-upgrade-{$offset}@example.com",
                'email_verified_at' => self::FIXTURE_CREATED_AT,
                'password' => '$2y$12$AG/kAh9FGl311e5Mzv2qluJgB7Un2wIlKvvmXT4U6HVsGIymh2gnS',
                'oidc_sub' => $subject,
                'locale' => 'en',
                'timezone' => 'UTC',
                'created_at' => self::FIXTURE_CREATED_AT,
                'updated_at' => self::FIXTURE_UPDATED_AT,
            ]);
            $subjectsByUserId[$userId] = $subject;
        }

        // A local-only user must not get an identity.
        DB::table('users')->insert([
            'is_active' => true,
            'first_name' => 'Local',
            'last_name' => 'Only',
            'email' => 'local-only-upgrade@example.com',
            'email_verified_at' => self::FIXTURE_CREATED_AT,
            'password' => '$2y$12$AG/kAh9FGl311e5Mzv2qluJgB7Un2wIlKvvmXT4U6HVsGIymh2gnS',
            'oidc_sub' => null,
            'locale' => 'en',
            'timezone' => 'UTC',
            'created_at' => self::FIXTURE_CREATED_AT,
            'updated_at' => self::FIXTURE_UPDATED_AT,
        ]);

        return [
            'issuer' => self::LEGACY_OIDC_ISSUER,
            'subjectsByUserId' => $subjectsByUserId,
        ];
    }

    /**
     * @param  array{issuer: string, subjectsByUserId: array<string, string>}  $oidcExpectations
     * @return list<string>
     */
    private static function legacyOidcSubjectViolations(array $oidcExpectations): array
    {
        $violations = [];

        if (! Schema::hasTable('user_identities')) {
            return ['user_identities table is missing after the upgrade.'];
        }

        $identityRows = DB::table('user_identities')->get();
        $subjectsByUserId = [];

        foreach ($identityRows as $identityRow) {
            $subjectsByUserId[(string) $identityRow->user_id] = (string) $identityRow->subject;

            if ((string) $identityRow->issuer !== $oidcExpectations['issuer']) {
                $violations[] = "user_identities for user {$identityRow->user_id}: issuer is {$identityRow->issuer}, expected {$oidcExpectations['issuer']}.";
            }
        }

        foreach ($oidcExpectations['subjectsByUserId'] as $userId => $expectedSubject) {
            $storedSubject = $subjectsByUserId[$userId] ?? null;

            if ($storedSubject !== $expectedSubject) {
                $violations[] = "user_identities for user {$userId}: subject is ".var_export($storedSubject, true).", expected {$expectedSubject}.";
            }
        }

        $localOnlyUserId = DB::table('users')->where('email', 'local-only-upgrade@example.com')->value('id');

        if ($localOnlyUserId !== null && isset($subjectsByUserId[(string) $localOnlyUserId])) {
            $violations[] = "user_identities must not include the local-only user {$localOnlyUserId}.";
        }

        return $violations;
    }

    /**
     * Every `read_only` × `files_scope` × stored `scopes` combination 1.4.0 could hold (72 keys),
     * with legacy 12-character and full 16-character prefixes for the `key_prefix` widening,
     * and some revoked, expired or used keys, which must stay so.
     *
     * @return array<string, list<string>> expected scopes by api key id
     */
    private static function seedApiKeys(): array
    {
        $roleId = DB::table('roles')->insertGetId([
            'name' => 'upgrade-rehearsal',
            'guard_name' => 'web',
            'created_at' => self::FIXTURE_CREATED_AT,
            'updated_at' => self::FIXTURE_UPDATED_AT,
        ]);
        $scopesByApiKeyId = [];
        $sequence = 0;

        foreach ([false, true] as $isReadOnly) {
            foreach (self::FILES_ACCESS_BY_LEGACY_FILES_SCOPE as $legacyFilesScope => $filesAccess) {
                foreach (self::MCP_ACCESS_BY_LEGACY_SCOPES as $legacyScopes => $mcpAccess) {
                    $sequence++;
                    $keyPrefix = $sequence % 2 === 0
                        ? 'ek_'.str_pad((string) $sequence, 9, '0', STR_PAD_LEFT)
                        : 'ek_'.str_pad((string) $sequence, 13, 'x', STR_PAD_LEFT);

                    $apiKeyId = DB::table('api_keys')->insertGetId([
                        'uuid' => sprintf('00000000-0000-4000-8000-%012d', $sequence),
                        'name' => 'Upgrade rehearsal key '.$sequence,
                        'key_prefix' => $keyPrefix,
                        'key_hash' => hash('sha256', 'upgrade-rehearsal-secret-'.$sequence),
                        'role_id' => $roleId,
                        'collection_slugs' => $sequence % 4 === 0 ? '["posts","pages"]' : null,
                        'read_only' => $isReadOnly,
                        'files_scope' => $legacyFilesScope,
                        'scopes' => $legacyScopes === '' ? null : $legacyScopes,
                        'ip_allowlist' => $sequence % 6 === 0 ? '["10.0.0.0/8"]' : null,
                        'rate_limit_per_minute' => $sequence % 5 === 0 ? 120 : null,
                        'expires_at' => $sequence % 7 === 0 ? '2026-05-06 07:08:09' : null,
                        'last_used_at' => $sequence % 3 === 0 ? '2026-06-07 08:09:10' : null,
                        'revoked_at' => $sequence % 5 === 1 ? '2026-07-08 09:10:11' : null,
                        'created_at' => self::FIXTURE_CREATED_AT,
                        'updated_at' => self::FIXTURE_UPDATED_AT,
                    ]);

                    $scopesByApiKeyId[(string) $apiKeyId] = self::expectedApiKeyScopes($isReadOnly, $filesAccess, $mcpAccess);
                }
            }
        }

        return $scopesByApiKeyId;
    }

    /**
     * The docblock's translation: collections are always granted, write unless read-only;
     * `read_only` turns every granted scope into its `:read` form; the list is sorted.
     *
     * @return list<string>
     */
    private static function expectedApiKeyScopes(bool $isReadOnly, ?string $filesAccess, ?string $mcpAccess): array
    {
        $accessByResource = array_filter(
            ['collections' => 'write', 'files' => $filesAccess, 'mcp' => $mcpAccess],
            fn (?string $access): bool => $access !== null,
        );
        $expectedScopes = [];

        foreach ($accessByResource as $resource => $access) {
            $expectedScopes[] = $resource.':'.($isReadOnly ? 'read' : $access);
        }

        sort($expectedScopes);

        return $expectedScopes;
    }

    /**
     * Eleven projects' `appearance.theme_preset` rows (with their brand hexes) covering every
     * branch of the rename: the five renames, the removed `blue`, an unknown slug, a current
     * slug, a light and a dark custom hex, and an empty hex.
     *
     * @return array<string, string|null> expected preset (null = left alone) by settings id
     */
    private static function seedThemePresets(): array
    {
        $presetsBySettingId = [];

        foreach (self::THEME_PRESET_PROJECTS as $offset => $themePresetProject) {
            $projectId = self::FIRST_FIXTURE_PROJECT_ID + $offset;
            $appearanceValues = array_filter([
                'theme_preset' => $themePresetProject['preset'],
                'project_color' => $themePresetProject['projectColor'],
                'project_color_dark' => $themePresetProject['projectColorDark'],
            ], fn (?string $value): bool => $value !== null);

            foreach ($appearanceValues as $key => $value) {
                $settingId = DB::table('settings')->insertGetId([
                    'scope' => 'project',
                    'scope_id' => $projectId,
                    'group' => 'appearance',
                    'key' => $key,
                    'value' => json_encode($value),
                    'created_at' => self::FIXTURE_CREATED_AT,
                    'updated_at' => self::FIXTURE_UPDATED_AT,
                ]);

                if ($key === 'theme_preset') {
                    $presetsBySettingId[(string) $settingId] = $themePresetProject['expectedPreset'];
                }
            }
        }

        return $presetsBySettingId;
    }

    /**
     * API keys as 1.5.0 stores them, for the column OAuth adds to `api_keys` (#802): owned and
     * ownerless, current `ext_` and legacy `ek_` tokens, a rotation grace window, IP allowlists,
     * collection narrowing, every scope, revoked, expired and used keys, and an MCP call parked
     * under one of them (the foreign key the new `oauth_access_tokens.api_key_id` sits beside).
     * Every one must come out an API key, unchanged.
     *
     * @return list<string> api key ids
     */
    private static function seedReleasedApiKeys(): array
    {
        $roleId = DB::table('roles')->insertGetId([
            'name' => 'upgrade-rehearsal-oauth',
            'guard_name' => 'web',
            'created_at' => self::FIXTURE_CREATED_AT,
            'updated_at' => self::FIXTURE_UPDATED_AT,
        ]);
        $ownerId = DB::table('users')->insertGetId([
            'first_name' => 'Upgrade',
            'last_name' => 'Rehearsal',
            'email' => 'upgrade-rehearsal-oauth@example.test',
            'password' => hash('sha256', 'not a password'),
            'is_active' => true,
            'created_at' => self::FIXTURE_CREATED_AT,
            'updated_at' => self::FIXTURE_UPDATED_AT,
        ]);
        $scopeSets = [
            '["mcp:read"]',
            '["collections:write","files:read","mcp:write"]',
            '["collections:read"]',
            '["collections:write","files:write"]',
        ];
        $apiKeyIds = [];

        foreach ($scopeSets as $offset => $scopes) {
            foreach (['ext_live_', 'ek_'] as $tokenShape) {
                $sequence = count($apiKeyIds) + 1;
                $keyPrefix = $tokenShape === 'ext_live_'
                    ? 'ext_live_'.str_pad((string) $sequence, 8, 'Q', STR_PAD_LEFT)
                    : 'ek_'.str_pad((string) $sequence, 9, 'Q', STR_PAD_LEFT);

                $apiKeyIds[] = (string) DB::table('api_keys')->insertGetId([
                    'uuid' => sprintf('00000000-0000-4000-a000-%012d', $sequence),
                    'name' => 'Released key '.$sequence,
                    'key_prefix' => $keyPrefix,
                    'key_hash' => hash('sha256', 'released-key-secret-'.$sequence),
                    'previous_key_hash' => $sequence === 2 ? hash('sha256', 'released-key-previous-secret') : null,
                    'previous_key_valid_until' => $sequence === 2 ? '2026-12-01 00:00:00' : null,
                    'role_id' => $roleId,
                    'owner_id' => $sequence % 3 === 0 ? null : $ownerId,
                    'created_by' => $ownerId,
                    'collection_slugs' => $offset === 2 ? '["posts"]' : null,
                    'scopes' => $scopes,
                    'ip_allowlist' => $sequence === 4 ? '["10.0.0.0/8","192.0.2.7"]' : null,
                    'rate_limit_per_minute' => $sequence === 5 ? 30 : null,
                    'expires_at' => $sequence === 6 ? '2026-05-06 07:08:09' : null,
                    'last_used_at' => $sequence % 2 === 0 ? '2026-06-07 08:09:10' : null,
                    'last_used_ip' => $sequence % 2 === 0 ? '203.0.113.9' : null,
                    'revoked_at' => $sequence === 7 ? '2026-07-08 09:10:11' : null,
                    'created_at' => self::FIXTURE_CREATED_AT,
                    'updated_at' => self::FIXTURE_UPDATED_AT,
                ]);
            }
        }

        DB::table('pending_tool_calls')->insert([
            'uuid' => '00000000-0000-4000-a100-000000000001',
            'tool' => 'ManageCollectionItems',
            'surface' => 'mcp',
            'arguments' => '{"action":"publish","item_id":1}',
            'status' => 'pending',
            'requested_by' => $ownerId,
            'api_key_id' => (int) $apiKeyIds[1],
            'expires_at' => '2026-08-09 10:11:12',
            'created_at' => self::FIXTURE_CREATED_AT,
            'updated_at' => self::FIXTURE_UPDATED_AT,
        ]);

        return $apiKeyIds;
    }

    /**
     * Custom roles with an active and a revoked API key each, so the restrict-on-delete
     * migration is rehearsed against real `api_keys.role_id` rows (docblock: no row changes;
     * a raw DELETE of a referenced role must fail afterwards).
     *
     * @return array{roleIds: list<string>, apiKeyIds: list<string>}
     */
    private static function seedApiKeysBoundToCustomRoles(): array
    {
        $roleIds = [];
        $apiKeyIds = [];

        foreach (['active', 'revoked'] as $offset => $state) {
            $roleId = DB::table('roles')->insertGetId([
                'name' => 'upgrade-role-restrict-'.$state,
                'guard_name' => 'web',
                'created_at' => self::FIXTURE_CREATED_AT,
                'updated_at' => self::FIXTURE_UPDATED_AT,
            ]);
            $roleIds[] = (string) $roleId;

            $row = [
                'uuid' => sprintf('00000000-0000-4000-b000-%012d', $offset + 1),
                'name' => 'Upgrade role-restrict '.$state,
                'key_prefix' => 'ek_restr'.str_pad((string) ($offset + 1), 4, '0', STR_PAD_LEFT),
                'key_hash' => hash('sha256', 'upgrade-role-restrict-'.$state),
                'role_id' => $roleId,
                'scopes' => '["collections:read"]',
                'revoked_at' => $state === 'revoked' ? '2026-07-08 09:10:11' : null,
                'created_at' => self::FIXTURE_CREATED_AT,
                'updated_at' => self::FIXTURE_UPDATED_AT,
            ];

            if (Schema::hasColumn('api_keys', 'owner_id')) {
                $row['owner_id'] = null;
            }

            $apiKeyIds[] = (string) DB::table('api_keys')->insertGetId($row);
        }

        return ['roleIds' => $roleIds, 'apiKeyIds' => $apiKeyIds];
    }

    /**
     * Tool calls from before the column existed: their `api_key_id` must stay null.
     *
     * @return list<string> pending tool call ids
     */
    private static function seedPendingToolCalls(): array
    {
        $pendingToolCallIds = [];

        foreach (['pending', 'approved'] as $sequence => $status) {
            $pendingToolCallIds[] = (string) DB::table('pending_tool_calls')->insertGetId([
                'uuid' => sprintf('00000000-0000-4000-9000-%012d', $sequence + 1),
                'tool' => 'create-collection-item',
                'surface' => 'mcp',
                'arguments' => '{"collection":"posts"}',
                'status' => $status,
                'expires_at' => '2026-08-09 10:11:12',
                'resolved_at' => $status === 'approved' ? '2026-08-09 09:10:11' : null,
                'created_at' => self::FIXTURE_CREATED_AT,
                'updated_at' => self::FIXTURE_UPDATED_AT,
            ]);
        }

        return $pendingToolCallIds;
    }

    /**
     * Whether a seeded migration's docblock says it rewrites this value: an api key's `scopes`,
     * or a theme preset row's value and `updated_at` (checked by {@see themePresetViolations()}).
     *
     * @param  list<string>  $seededGroups
     * @param  array<string, string|null>  $rowBefore
     */
    private static function isRewrittenByAMigration(array $seededGroups, string $table, array $rowBefore, string $column): bool
    {
        if ($table === 'api_keys' && $column === 'scopes') {
            return in_array(self::API_KEY_SCOPES_MIGRATION, $seededGroups, true);
        }

        // The scrub migration keeps only declared tool arguments; the fixture's tool is not registered, so it keeps none.
        if ($table === 'pending_tool_calls' && $column === 'arguments') {
            return in_array(self::PENDING_TOOL_CALL_API_KEY_MIGRATION, $seededGroups, true);
        }

        // The exact stored form is checked against CANONICAL_EMAIL_BY_LEGACY_EMAIL.
        if ($table === 'users' && $column === 'email') {
            return in_array(self::USERS_EMAIL_CASE_MIGRATION, $seededGroups, true);
        }

        return $table === 'settings'
            && in_array($column, ['value', 'updated_at'], true)
            && $rowBefore['scope'] === 'project'
            && $rowBefore['group'] === 'appearance'
            && $rowBefore['key'] === 'theme_preset'
            && in_array(self::THEME_PRESETS_MIGRATION, $seededGroups, true);
    }

    /**
     * After the restrict migration, `api_keys.role_id` must be restrict/no action, and every
     * seeded key/role row must still exist (docblock: no row changes).
     *
     * @param  array{roleIds: list<string>, apiKeyIds: list<string>}  $expectations
     * @return list<string>
     */
    private static function apiKeysRoleRestrictViolations(array $expectations): array
    {
        $violations = [];

        foreach ($expectations['apiKeyIds'] as $apiKeyId) {
            if (! DB::table('api_keys')->where('id', $apiKeyId)->exists()) {
                $violations[] = "api_keys row {$apiKeyId} is lost after the role-restrict migration.";
            }
        }

        foreach ($expectations['roleIds'] as $roleId) {
            if (! DB::table('roles')->where('id', $roleId)->exists()) {
                $violations[] = "roles row {$roleId} is lost after the role-restrict migration.";
            }
        }

        $roleForeignKey = null;

        foreach (Schema::getForeignKeys('api_keys') as $foreignKey) {
            if ($foreignKey['columns'] === ['role_id']) {
                $roleForeignKey = $foreignKey;

                break;
            }
        }

        $onDelete = strtolower((string) ($roleForeignKey['on_delete'] ?? ''));

        if ($roleForeignKey === null || ! in_array($onDelete, ['restrict', 'no action'], true)) {
            $violations[] = 'api_keys.role_id foreign key must use restrictOnDelete after the migration, got '
                .($roleForeignKey === null ? 'none' : var_export($roleForeignKey['on_delete'], true)).'.';
        }

        return $violations;
    }

    /**
     * @param  array<string, list<string>>  $scopesByApiKeyId
     * @param  array<string, array<string, string|null>>  $apiKeyRowsAfter
     * @return list<string>
     */
    private static function apiKeyScopeViolations(array $scopesByApiKeyId, array $apiKeyRowsAfter): array
    {
        $violations = [];

        foreach (['read_only', 'files_scope'] as $legacyColumn) {
            if (Schema::hasColumn('api_keys', $legacyColumn)) {
                $violations[] = "api_keys.{$legacyColumn} should be dropped.";
            }
        }

        foreach ($scopesByApiKeyId as $apiKeyId => $expectedScopes) {
            $storedScopes = $apiKeyRowsAfter[$apiKeyId]['scopes'] ?? null;
            $translatedScopes = $storedScopes === null ? null : json_decode($storedScopes, true);

            if ($translatedScopes !== $expectedScopes) {
                $violations[] = "api_keys row {$apiKeyId}: scopes are ".var_export($storedScopes, true).', expected '.json_encode($expectedScopes).'.';
            }
        }

        return $violations;
    }

    /**
     * @param  array<string, string|null>  $presetsBySettingId
     * @param  array<string, array<string, string|null>>  $settingRowsBefore
     * @param  array<string, array<string, string|null>>  $settingRowsAfter
     * @return list<string>
     */
    private static function themePresetViolations(array $presetsBySettingId, array $settingRowsBefore, array $settingRowsAfter): array
    {
        $violations = [];

        foreach ($presetsBySettingId as $settingId => $expectedPreset) {
            $rowBefore = $settingRowsBefore[$settingId];
            $rowAfter = $settingRowsAfter[$settingId] ?? null;

            if ($rowAfter === null) {
                continue;
            }

            if ($expectedPreset === null) {
                if (array_intersect_key($rowAfter, $rowBefore) !== $rowBefore) {
                    $violations[] = "settings row {$settingId}: a project with a custom brand hex must be left alone, got value {$rowAfter['value']} updated at {$rowAfter['updated_at']}.";
                }

                continue;
            }

            $storedPreset = $rowAfter['value'] === null ? null : json_decode($rowAfter['value'], true);

            if ($storedPreset !== $expectedPreset) {
                $violations[] = "settings row {$settingId}: theme preset is ".var_export($storedPreset, true).", expected {$expectedPreset}.";
            }
        }

        return $violations;
    }

    /**
     * Every row of every table, keyed by `id` (or by the row's content when there is none),
     * with values as strings so a snapshot compares equal across processes and JSON.
     *
     * @return array<string, array{keyColumn: string|null, rows: array<string, array<string, string|null>>}>
     */
    private static function snapshotTables(): array
    {
        $tables = [];

        // The connection's own schema only: MySQL and MariaDB list every database otherwise.
        foreach (Schema::getTableListing(Schema::getCurrentSchemaListing(), schemaQualified: false) as $table) {
            $hasIdColumn = Schema::hasColumn($table, 'id');
            $query = DB::table($table);
            $rows = [];

            foreach (($hasIdColumn ? $query->orderBy('id') : $query)->get() as $row) {
                $normalizedRow = array_map(self::normalizedValue(...), (array) $row);
                $rowKey = $hasIdColumn ? (string) $normalizedRow['id'] : (string) json_encode($normalizedRow, JSON_INVALID_UTF8_SUBSTITUTE);
                $rows[$rowKey] = $normalizedRow;
            }

            $tables[$table] = ['keyColumn' => $hasIdColumn ? 'id' : null, 'rows' => $rows];
        }

        return self::roundTripped($tables);
    }

    private static function normalizedValue(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        return is_scalar($value) ? (string) $value : (string) json_encode($value);
    }

    /**
     * The value as it comes back from a JSON file, so an in-process snapshot and one read back
     * by the e2e script compare the same way.
     *
     * @template TValue of array
     *
     * @param  TValue  $value
     * @return TValue
     */
    private static function roundTripped(array $value): array
    {
        return json_decode((string) json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE), true);
    }

    private static function migrationsTable(): string
    {
        $migrationsTable = config('database.migrations.table', 'migrations');

        return is_array($migrationsTable) ? (string) ($migrationsTable['table'] ?? 'migrations') : (string) $migrationsTable;
    }
}
