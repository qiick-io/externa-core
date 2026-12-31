<?php

declare(strict_types=1);

use App\Actions\ApiKeys\ImportSpatieFallbackGrantsAction;
use App\Actions\Roles\BackfillAccessPrincipalsAction;
use App\Data\Api\ApiAccessData;
use App\Enums\ApiKeyScopeEnum;
use App\Enums\FieldTypeEnum;
use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Models\ApiKey;
use App\Models\Collection;
use App\Models\Organisation;
use App\Models\User;
use App\Services\Api\ApiKeyAuthenticatorService;
use App\Services\Api\CollectionPermissionEnforcerService;
use App\Services\Authorization\EffectivePermissionResolverService;
use App\Services\Authorization\ExternaResourceRegistryService;
use App\Services\Collections\CollectionItemQueryService;
use App\Services\Settings\ProjectSettingsService;
use App\Services\Settings\SettingsRepositoryService;
use App\Services\Users\UserIdentifierDatesService;
use Illuminate\Database\Events\MigrationEnded;
use Illuminate\Database\Events\MigrationStarted;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Qiick\Access\Data\PerimeterRequestData;
use Qiick\Access\Data\ResourceScopeData;
use Qiick\Access\EffectivePermissionResolver as AccessPermissionResolver;
use Qiick\Access\Principals\Principal;
use Qiick\Access\Resources\PerimeterEvaluatorService;
use Qiick\Access\Testing\AssertsGroupTablesSchema;
use Qiick\Access\Testing\AssertsPrincipalsSchema;
use Qiick\Access\Testing\AssertsRolesSchema;
use Qiick\Access\Testing\AssertsSpatieTeamSchema;
use Qiick\Access\Testing\PerimeterConformanceService;
use Qiick\Oidc\Testing\FakeIdentityProvider;
use Tests\Support\AuditHistoryFixtures;
use Tests\Support\ReleaseSchema;
use Tests\Support\ReleaseUpgradeFixtures;

/**
 * Rehearses the upgrade from the last release tag on the configured database (#792).
 *
 * The schema is built from the tag's own `database/migrations/` (taken with `git archive`, the
 * working tree is not touched), populated with {@see ReleaseUpgradeFixtures}, then this branch's
 * migrations run on it. The checks are the invariants the fixtures define: no row lost, nothing
 * rewritten that a migration does not promise to rewrite, translations as documented.
 *
 * Not part of the default suites: it rebuilds the database with `migrate:fresh` and runs git,
 * so CI calls it on each engine in full mode only (`upgrade-rehearsal` in tests.yml). Locally:
 * `DB_CONNECTION=pgsql DB_DATABASE=externa_core … vendor/bin/pest tests/Upgrade`.
 */
/**
 * @return list<string> migration names (no `.php`) in the directory
 */
function migrationNames(string $migrationsDirectory): array
{
    return collect(File::files($migrationsDirectory))
        ->map(fn (SplFileInfo $migrationFile): string => $migrationFile->getBasename('.php'))
        ->sort()
        ->values()
        ->all();
}

test('a populated install of the last release upgrades without losing or rewriting data', function () {
    $releaseTag = ReleaseSchema::lastTag();
    $releaseTree = sys_get_temp_dir().'/externa-release-'.bin2hex(random_bytes(4));
    File::ensureDirectoryExists($releaseTree);

    try {
        Process::path(base_path())
            ->run('git archive '.escapeshellarg($releaseTag).' database/migrations | tar -x -C '.escapeshellarg($releaseTree))
            ->throw();

        $releaseMigrationsDirectory = $releaseTree.'/database/migrations';
        $pendingMigrations = array_values(array_diff(
            migrationNames(database_path('migrations')),
            migrationNames($releaseMigrationsDirectory),
        ));

        Artisan::call('migrate:fresh', ['--path' => $releaseMigrationsDirectory, '--realpath' => true, '--force' => true]);

        useUtcSession();
        $snapshot = ReleaseUpgradeFixtures::seed($pendingMigrations);

        migrateRequiringPrimaryKeys('migrate', []);
        // The connection was rebuilt for the migrate: back to UTC before the snapshot is compared.
        useUtcSession();
    } finally {
        File::deleteDirectory($releaseTree);
    }

    fwrite(STDERR, sprintf(
        "\n  Upgrade from %s on %s: %d pending migration(s), fixtures for %s.\n",
        $releaseTag,
        DB::getDriverName(),
        count($pendingMigrations),
        $snapshot['seededGroups'] === [] ? 'none' : implode(', ', $snapshot['seededGroups']),
    ));

    expect(ReleaseUpgradeFixtures::violations($snapshot))->toBe([]);

    if (! in_array(ReleaseUpgradeFixtures::LEGACY_OIDC_SUBJECTS_MIGRATION, $snapshot['seededGroups'], true)) {
        return;
    }

    // A real migrate left identities; finish configuring SSO and prove a legacy subject still signs in.
    app(SettingsRepositoryService::class)->setMany(SettingsRepositoryService::SCOPE_PROJECT, 'project', [
        'oidc_enabled' => true,
        'oidc_issuer' => ReleaseUpgradeFixtures::LEGACY_OIDC_ISSUER,
        'oidc_client_id' => 'externa-app',
        'oidc_client_secret' => Crypt::encryptString('fake-client-secret'),
        'oidc_auto_link' => false,
        'oidc_only' => false,
    ]);
    app(ProjectSettingsService::class)->forgetRawCache();

    $legacyUser = User::query()->where('email', 'oidc-upgrade-0@example.com')->firstOrFail();
    $identityProvider = FakeIdentityProvider::fake(
        issuer: ReleaseUpgradeFixtures::LEGACY_OIDC_ISSUER,
        clientId: 'externa-app',
    );

    $authorizationUrl = (string) $this->get(route('oidc.redirect'))->assertRedirect()->headers->get('Location');
    $this->get($identityProvider->authorize($authorizationUrl, [
        'sub' => 'sub-upgrade-alice',
        'email' => $legacyUser->email,
        'email_verified' => true,
    ]))->assertRedirect();

    $this->assertAuthenticatedAs($legacyUser);
});

test('upgrading v1.5.9 preserves the MCP boundary for issued keys', function (): void {
    $releaseTree = sys_get_temp_dir().'/externa-release-'.bin2hex(random_bytes(4));
    File::ensureDirectoryExists($releaseTree);

    try {
        Process::path(base_path())
            ->run('git archive v1.5.9 database/migrations | tar -x -C '.escapeshellarg($releaseTree))
            ->throw();
        expect(Artisan::call('migrate:fresh', [
            '--path' => $releaseTree.'/database/migrations', '--realpath' => true, '--force' => true,
        ]))->toBe(0, Artisan::output());
        expect(Schema::hasColumn('api_keys', 'has_resource_mcp_access'))->toBeFalse();

        $roleId = DB::table('roles')->insertGetId(['name' => 'Build automation', 'guard_name' => 'web']);
        $ownerId = DB::table('users')->insertGetId([
            'first_name' => 'Build operator', 'email' => 'build-operator@example.test',
            'password' => 'unused', 'email_verified_at' => now(),
        ]);
        $permissionId = DB::table('permissions')->insertGetId([
            'name' => PermissionEnum::CanUseAi->value, 'guard_name' => 'web',
        ]);
        DB::table('model_has_permissions')->insert([
            'permission_id' => $permissionId, 'model_id' => $ownerId, 'model_type' => (new User)->getMorphClass(),
        ]);

        $secrets = [];
        $keyIdentifiers = [];

        foreach ([
            'public-api' => ['collections:write'],
            'mcp-read' => ['collections:write', 'mcp:read'],
            'mcp-write' => ['collections:write', 'mcp:write'],
        ] as $name => $scopes) {
            $secret = ApiKey::generateSecret();
            $secrets[$name] = $secret['plain'];
            $keyIdentifiers[$name] = DB::table('api_keys')->insertGetId([
                'uuid' => (string) Str::uuid(), 'name' => $name, 'key_prefix' => $secret['prefix'],
                'key_hash' => $secret['hash'], 'role_id' => $roleId, 'owner_id' => $ownerId,
                'scopes' => json_encode($scopes, JSON_THROW_ON_ERROR),
            ]);
        }

        expect(Artisan::call('migrate', ['--force' => true]))->toBe(0, Artisan::output());
    } finally {
        File::deleteDirectory($releaseTree);
    }

    config(['ai.mcp.enabled' => true]);
    $authenticator = app(ApiKeyAuthenticatorService::class);
    $requirement = ApiKeyScopeEnum::CollectionsWrite;

    foreach ($secrets as $name => $plain) {
        $key = $authenticator->authenticate(Request::create('/api/v1'), $plain, requiredScope: $requirement);

        expect($key->id)->toBe($keyIdentifiers[$name])
            ->and($key->has_resource_mcp_access)->toBeFalse()
            ->and($key->allowsMcpScope(ApiKeyScopeEnum::CollectionsRead))->toBe($name !== 'public-api')
            ->and($key->allowsMcpScope($requirement))->toBe($name === 'mcp-write');

        $response = $this->postJson('/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list',
            'params' => ['_meta' => [
                'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
                'io.modelcontextprotocol/clientCapabilities' => new stdClass,
                'io.modelcontextprotocol/clientInfo' => ['name' => 'Upgrade rehearsal', 'version' => '1.0.0'],
            ]],
        ], [
            'Authorization' => 'Bearer '.$plain,
            'Accept' => 'application/json, text/event-stream',
            'MCP-Protocol-Version' => '2026-07-28',
            'Mcp-Method' => 'tools/list',
        ]);

        if ($name === 'public-api') {
            $response->assertForbidden()->assertJsonPath('error', 'insufficient_scope');
        } else {
            $response->assertOk();
        }
    }
});

test('upgrading v1.5.12 keeps every activity log entry and adopts the audit schema', function (): void {
    $releaseTree = sys_get_temp_dir().'/externa-release-'.bin2hex(random_bytes(4));
    File::ensureDirectoryExists($releaseTree);

    try {
        Process::path(base_path())
            ->run('git archive v1.5.12 database/migrations | tar -x -C '.escapeshellarg($releaseTree))
            ->throw();
        expect(Artisan::call('migrate:fresh', [
            '--path' => $releaseTree.'/database/migrations', '--realpath' => true, '--force' => true,
        ]))->toBe(0, Artisan::output());
    } finally {
        File::deleteDirectory($releaseTree);
    }

    useUtcSession();
    $userId = DB::table('users')->insertGetId(['first_name' => 'Editor', 'email' => 'editor@example.test', 'password' => 'unused']);
    $releasedEntry = fn (string $description, ?int $causerId, ?int $subjectId): array => [
        'log_name' => $description === 'unnamed' ? null : 'default', 'description' => $description, 'event' => 'updated',
        'causer_type' => $causerId === null ? null : (new User)->getMorphClass(), 'causer_id' => $causerId,
        'subject_type' => $subjectId === null ? null : (new User)->getMorphClass(), 'subject_id' => $subjectId,
        'attribute_changes' => json_encode(['old' => ['first_name' => 'Ada'], 'attributes' => ['first_name' => 'Editor']], JSON_THROW_ON_ERROR),
        'properties' => json_encode(['ip' => '192.0.2.1'], JSON_THROW_ON_ERROR),
        'created_at' => '2025-08-03 15:00:00', 'updated_at' => '2025-08-03 15:00:00',
    ];
    DB::table('activity_log')->insert([$releasedEntry('named', $userId, $userId), $releasedEntry('unnamed', null, null)]);
    // A gap in the ids larger than one backfill range.
    DB::table('activity_log')->insert(['id' => 12000, ...$releasedEntry('after a gap', $userId, null)]);
    $columns = Schema::getColumnListing('activity_log');
    $before = DB::table('activity_log')->orderBy('id')->get($columns)->toArray();

    $migratedAfter = now('UTC')->startOfSecond();
    expect(Artisan::call('migrate', ['--force' => true]))->toBe(0, Artisan::output());
    useUtcSession();
    // Nothing proves since when an existing account has its email, so it counts from the upgrade.
    $emailSetAt = DB::table('users')->where('id', $userId)->value('email_set_at');
    expect($emailSetAt)->toBeGreaterThanOrEqual($migratedAfter->toDateTimeString())
        ->and(DB::table('users')->where('id', $userId)->value('username_set_at'))->toBeNull()
        ->and(app(UserIdentifierDatesService::class)->isKept())->toBeTrue();
    $adoption = require database_path('migrations/2026_12_23_100000_adopt_audit_activity_log_schema.php');
    $adoption->up();

    expect(DB::table('activity_log')->whereIn('description', ['named', 'unnamed', 'after a gap'])->orderBy('id')->get($columns)->toArray())->toEqual($before);

    // The previous release still writes while the workers restart and after a rollback.
    DB::table('activity_log')->insert($releasedEntry('previous release', $userId, null));
    activity()->causedBy(User::query()->findOrFail($userId))->performedOn(Organisation::query()->firstOrFail())->log('this release');

    useSharedLockStore();
    expect(Artisan::call('audit:check'))->toBe(0, Artisan::output());
    $this->travel(10)->minutes();
    // The first seal signs entries older than 65 minutes, so its start record awaits a review.
    expect(Artisan::call('audit:seal'))->toBe(0, Artisan::output())
        ->and(Artisan::call('audit:verify'))->toBe(2, Artisan::output());

    $entries = DB::table('activity_log')->get();
    expect($entries->whereNull('content_hash'))->toBeEmpty()
        ->and($entries->pluck('public_id')->unique())->toHaveCount($entries->count())
        ->and($entries->pluck('chain_key')->unique()->all())->toBe([Organisation::DEFAULT_ID])
        ->and($entries->whereNotNull('causer_id')->every(fn (stdClass $entry): bool => $entry->causer_ref === (string) $entry->causer_id))->toBeTrue()
        ->and($entries->firstWhere('description', 'previous release')->schema_version)->toEqual(0)
        ->and($entries->firstWhere('description', 'this release')->subject_ref)->toBe(Organisation::DEFAULT_ID)
        ->and(AuditHistoryFixtures::acknowledgeInitialisations())->toBe(1)
        ->and(Artisan::call('audit:verify'))->toBe(0, Artisan::output());
});

test('upgrading v1.5.14 ends the remember-me cookies of SSO users and changes nothing else about them', function (): void {
    ReleaseSchema::migrateFresh('v1.5.14');
    useUtcSession();

    DB::table('settings')->insert([
        'scope' => 'project', 'group' => 'project', 'key' => 'oidc_issuer', 'value' => json_encode('https://idp.example.test'),
    ]);
    $columns = ['first_name', 'email', 'password', 'remember_token', 'oidc_sub', 'updated_at'];
    $releasedUser = fn (string $name, ?string $subject): array => [
        'first_name' => $name, 'email' => "{$name}@example.test", 'password' => "hash-{$name}",
        'remember_token' => "token-{$name}", 'oidc_sub' => $subject, 'updated_at' => '2025-08-03 15:00:00',
    ];
    // The import skips a subject with surrounding whitespace, but its user signed in through SSO too.
    DB::table('users')->insert([$releasedUser('sso', 'sub-1'), $releasedUser('skipped', ' sub-2'), $releasedUser('password', null), $releasedUser('blank', '')]);
    $before = DB::table('users')->orderBy('id')->get($columns);

    expect(Artisan::call('migrate', ['--force' => true]))->toBe(0, Artisan::output());
    useUtcSession();

    $expected = $before->map(function (stdClass $user): stdClass {
        $user->remember_token = in_array($user->first_name, ['sso', 'skipped'], true) ? null : $user->remember_token;

        return $user;
    });
    expect(DB::table('users')->orderBy('id')->get($columns)->toArray())->toEqual($expected->toArray())
        ->and(DB::table('user_identities')->pluck('subject')->all())->toBe(['sub-1']);
});

test('the audit and account date migrations let others read and write between their steps', function (): void {
    $databasePath = null;

    if (DB::getDriverName() === 'sqlite') {
        // Two connections need a file.
        $databasePath = tempnam(sys_get_temp_dir(), 'externa-upgrade-');
        config(['database.connections.'.DB::getDefaultConnection().'.database' => $databasePath]);
        DB::purge();
    }

    config(['database.connections.traffic' => config('database.connections.'.DB::getDefaultConnection())]);
    $isRunning = false;

    try {
        ReleaseSchema::migrateFresh('v1.5.12');
        $steps = ['2026_12_23_100000_adopt_audit_activity_log_schema', '2026_12_23_110000_add_identifier_dates_to_users'];
        $userId = DB::table('users')->insertGetId(['first_name' => 'Editor', 'email' => 'editor@example.test', 'password' => 'unused']);
        $entry = ['log_name' => 'default', 'description' => 'before', 'causer_type' => User::class, 'causer_id' => $userId, 'created_at' => '2025-08-03 15:00:00', 'updated_at' => '2025-08-03 15:00:00'];
        DB::table('activity_log')->insert(array_fill(0, 20, $entry));

        $traffic = DB::connection('traffic');
        match (DB::getDriverName()) {
            'pgsql' => $traffic->statement("set lock_timeout = '250ms'"),
            'sqlite' => $traffic->statement('pragma busy_timeout = 250'),
            default => $traffic->unprepared('set session lock_wait_timeout = 1; set session innodb_lock_wait_timeout = 1'),
        };
        $visits = 0;
        $apiKeyId = (string) Str::uuid7();
        $foundColumns = Schema::getColumnListing('activity_log');
        // What a 1.5 process does meanwhile. A lock held past its statement makes this throw.
        DB::listen(function (QueryExecuted $query) use ($traffic, $entry, $userId, $apiKeyId, &$foundColumns, &$visits, &$isRunning): void {
            // The triggers of the accounts are replaced in one short transaction. A whole migration in one leaves too few visits.
            if (! $isRunning || $query->connectionName === 'traffic' || $query->connection->transactionLevel() > 0) {
                return;
            }

            $traffic->table('activity_log')->max('id');
            $traffic->table('activity_log')->insert([...$entry, 'description' => 'traffic']);
            // A 1.6 process writes the columns it finds. This one looked before the last step, the next one now.
            $currentEntry = [
                ...$entry, 'description' => 'current traffic', 'public_id' => (string) Str::uuid7(), 'organisation_id' => Organisation::DEFAULT_ID,
                'chain_key' => Organisation::DEFAULT_ID, 'causer_ref' => (string) $userId, 'schema_version' => 2, 'api_key_id' => $apiKeyId,
            ];
            $traffic->table('activity_log')->insert(array_intersect_key($currentEntry, array_flip($foundColumns)));
            $foundColumns = $traffic->getSchemaBuilder()->getColumnListing('activity_log');
            $traffic->table('activity_log')->insert(array_intersect_key([...$currentEntry, 'public_id' => (string) Str::uuid7()], array_flip($foundColumns)));
            $traffic->table('users')->where('id', $userId)->update(['last_login_ip' => '192.0.2.'.(++$visits % 250)]);
        });
        Event::listen(MigrationStarted::class, function (MigrationStarted $event) use ($steps, &$isRunning): void {
            $isRunning = in_array($event->name, $steps, true);
        });
        Event::listen(MigrationEnded::class, function () use (&$isRunning): void {
            $isRunning = false;
        });
        expect(Artisan::call('migrate', ['--force' => true]))->toBe(0, Artisan::output());

        useSharedLockStore();
        expect(Artisan::call('audit:check'))->toBe(0, Artisan::output())
            ->and($visits)->toBeGreaterThan(50)
            ->and(DB::table('activity_log')->where('description', 'traffic')->count())->toBe($visits)
            ->and(DB::table('activity_log')->where('description', 'current traffic')->count())->toBe(2 * $visits)
            ->and(DB::table('activity_log')->whereNull('public_id')->orWhereNull('chain_key')->count())->toBe(0)
            ->and(DB::table('activity_log')->distinct()->pluck('chain_key')->all())->toBe([Organisation::DEFAULT_ID])
            // An erasure looks these entries up by the columns of their owners.
            ->and(DB::table('activity_log')->where('description', 'current traffic')->where('schema_version', 2)->whereNull('api_key_id')->count())->toBe(0)
            ->and(DB::table('activity_log')->where('description', 'current traffic')->where('schema_version', 2)->count())->toBeGreaterThan(50)
            ->and(DB::table('activity_log')->whereNotNull('causer_id')->whereNull('causer_ref')->count())->toBe(0)
            ->and(DB::table('users')->where('id', $userId)->value('email_set_at'))->not->toBeNull();
    } finally {
        $isRunning = false;
        DB::purge('traffic');

        if ($databasePath !== null) {
            unlink($databasePath);
        }
    }
});

test('super-admin group upgrades preserve released permissions and archive competing assignments', function () {
    $releaseTree = sys_get_temp_dir().'/externa-release-'.bin2hex(random_bytes(4));
    File::ensureDirectoryExists($releaseTree);

    try {
        Process::path(base_path())
            ->run('git archive v1.5.5 database/migrations | tar -x -C '.escapeshellarg($releaseTree))
            ->throw();

        expect(Artisan::call('migrate:fresh', [
            '--path' => $releaseTree.'/database/migrations',
            '--realpath' => true,
            '--force' => true,
        ]))->toBe(0, Artisan::output());
    } finally {
        File::deleteDirectory($releaseTree);
    }

    $groupSuperAdmin = DB::table('users')->insertGetId([
        'first_name' => 'Incident lead', 'email' => 'lead@example.test', 'password' => 'unused', 'email_verified_at' => '2025-08-03 15:00:00',
    ]);
    $directSuperAdmin = DB::table('users')->insertGetId(['first_name' => 'Operator', 'email' => 'operator@example.test', 'password' => 'unused']);
    $ordinaryUser = DB::table('users')->insertGetId([
        'first_name' => 'Editor', 'email' => 'editor@example.test', 'password' => 'unused', 'email_verified_at' => '2025-08-03 15:00:00',
    ]);
    $unverifiedWithoutKey = DB::table('users')->insertGetId([
        'first_name' => 'Pending', 'email' => 'pending@example.test', 'password' => 'unused',
    ]);
    $superAdminRole = DB::table('roles')->insertGetId(['name' => RoleEnum::SuperAdmin->value, 'guard_name' => 'web']);
    $editorRole = DB::table('roles')->insertGetId(['name' => 'editor', 'guard_name' => 'web']);
    $editorPermission = DB::table('permissions')->insertGetId(['name' => PermissionEnum::CanShowUsers->value, 'guard_name' => 'web']);
    DB::table('role_has_permissions')->insert(['role_id' => $editorRole, 'permission_id' => $editorPermission]);

    $mixedGroup = DB::table('user_groups')->insertGetId(['name' => 'Incident responders']);
    $superAdminGroup = DB::table('user_groups')->insertGetId(['name' => 'Instance operators']);
    $ordinaryGroup = DB::table('user_groups')->insertGetId(['name' => 'Editors']);
    DB::table('user_group_role')->insert([
        ['user_group_id' => $mixedGroup, 'role_id' => $superAdminRole],
        ['user_group_id' => $mixedGroup, 'role_id' => $editorRole],
        ['user_group_id' => $superAdminGroup, 'role_id' => $superAdminRole],
        ['user_group_id' => $ordinaryGroup, 'role_id' => $editorRole],
    ]);
    $joinedAt = '2025-08-02 18:25:00';
    DB::table('user_group_user')->insert([
        ['user_group_id' => $mixedGroup, 'user_id' => $groupSuperAdmin, 'created_at' => $joinedAt],
        ['user_group_id' => $superAdminGroup, 'user_id' => $directSuperAdmin, 'created_at' => $joinedAt],
        ['user_group_id' => $ordinaryGroup, 'user_id' => $groupSuperAdmin, 'created_at' => $joinedAt],
        ['user_group_id' => $ordinaryGroup, 'user_id' => $ordinaryUser, 'created_at' => $joinedAt],
    ]);
    DB::table('model_has_roles')->insert([
        ['model_id' => $directSuperAdmin, 'model_type' => (new User)->getMorphClass(), 'role_id' => $superAdminRole],
        ['model_id' => $directSuperAdmin, 'model_type' => (new User)->getMorphClass(), 'role_id' => $editorRole],
    ]);
    DB::table('model_has_permissions')->insert([
        'model_id' => $ordinaryUser,
        'model_type' => (new User)->getMorphClass(),
        'permission_id' => $editorPermission,
    ]);

    $collectionId = DB::table('collections')->insertGetId(['name' => 'Incident files', 'slug' => 'incident-files']);
    $status = DB::table('collections_fields')->insertGetId(['collection_id' => $collectionId, 'name' => 'status', 'type' => FieldTypeEnum::String->value]);
    $title = DB::table('collections_fields')->insertGetId(['collection_id' => $collectionId, 'name' => 'title', 'type' => FieldTypeEnum::String->value]);
    $approvedItem = DB::table('collections_items')->insertGetId(['collection_id' => $collectionId]);
    $pendingItem = DB::table('collections_items')->insertGetId(['collection_id' => $collectionId]);
    DB::table('collections_items_values')->insert([
        ['item_id' => $approvedItem, 'field_id' => $status, 'value' => json_encode('approved', JSON_THROW_ON_ERROR)],
        ['item_id' => $approvedItem, 'field_id' => $title, 'value' => json_encode('Incident record', JSON_THROW_ON_ERROR)],
        ['item_id' => $pendingItem, 'field_id' => $status, 'value' => json_encode('pending', JSON_THROW_ON_ERROR)],
        ['item_id' => $pendingItem, 'field_id' => $title, 'value' => json_encode('Draft record', JSON_THROW_ON_ERROR)],
    ]);
    $itemFilter = ['logic' => 'and', 'rules' => [['field' => 'status', 'operator' => 'equals', 'value' => 'approved']]];
    $legacyCollectionGrantId = DB::table('collection_permissions')->insertGetId([
        'role_id' => $editorRole, 'collection_id' => $collectionId, 'action' => 'read', 'allowed' => true,
        'rules' => json_encode(['item_filter' => $itemFilter, 'fields' => ['title' => ['read' => true]]], JSON_THROW_ON_ERROR),
    ]);
    $originalValues = DB::table('collections_items_values')->orderBy('id')->get()->all();
    $legacyCollection = Collection::query()->findOrFail($collectionId);
    $legacyVisibleItems = app(CollectionItemQueryService::class)
        ->applyLegacyPermissionItemFilter($legacyCollection->items()->getQuery(), $legacyCollection, $itemFilter, 'en')
        ->orderBy('id')->pluck('id')->all();
    expect($legacyVisibleItems)->toBe([$approvedItem]);
    $secret = ApiKey::generateSecret();
    $releasedKey = [
        'uuid' => (string) Str::uuid(),
        'name' => 'Legacy deployment key',
        'key_prefix' => $secret['prefix'],
        'key_hash' => $secret['hash'],
        'role_id' => $editorRole,
        'collection_slugs' => json_encode(['incident-files'], JSON_THROW_ON_ERROR),
        'scopes' => json_encode([ApiKeyScopeEnum::CollectionsRead->value, ApiKeyScopeEnum::FilesRead->value, ApiKeyScopeEnum::LEGACY_MCP_READ], JSON_THROW_ON_ERROR),
    ];
    $legacyKeyId = DB::table('api_keys')->insertGetId($releasedKey);
    $unverifiedSecret = ApiKey::generateSecret();
    $unverifiedKeyId = DB::table('api_keys')->insertGetId([
        ...$releasedKey,
        'uuid' => (string) Str::uuid(),
        'name' => 'Legacy operator key',
        'key_prefix' => $unverifiedSecret['prefix'],
        'key_hash' => $unverifiedSecret['hash'],
        'owner_id' => $directSuperAdmin,
    ]);

    $fallbackOwner = DB::table('users')->insertGetId([
        'first_name' => 'Release observer', 'email' => 'observer@example.test', 'password' => 'unused',
        'email_verified_at' => '2025-08-03 15:00:00',
    ]);
    $canShowCollections = DB::table('permissions')->insertGetId([
        'name' => PermissionEnum::CanShowCollections->value, 'guard_name' => 'web',
    ]);
    DB::table('model_has_permissions')->insert([
        'permission_id' => $canShowCollections, 'model_id' => $fallbackOwner, 'model_type' => (new User)->getMorphClass(),
    ]);
    $archiveCollectionId = DB::table('collections')->insertGetId(['name' => 'Release archive', 'slug' => 'release-archive']);
    $archiveItem = DB::table('collections_items')->insertGetId(['collection_id' => $archiveCollectionId]);
    DB::table('collection_permissions')->insert([
        'role_id' => $editorRole, 'collection_id' => $archiveCollectionId, 'action' => 'read', 'allowed' => true,
    ]);
    $legacyArchive = Collection::query()->findOrFail($archiveCollectionId);
    $fallbackSecrets = [];
    $fallbackKeyRows = [];
    $fallbackArchiveRows = [];

    foreach (['Reporting', 'Release evidence'] as $name) {
        $fallbackSecret = ApiKey::generateSecret();
        $fallbackKeyId = DB::table('api_keys')->insertGetId([
            ...$releasedKey,
            'uuid' => (string) Str::uuid(),
            'name' => $name,
            'key_prefix' => $fallbackSecret['prefix'],
            'key_hash' => $fallbackSecret['hash'],
            'owner_id' => $fallbackOwner,
            'collection_slugs' => $name === 'Reporting' ? $releasedKey['collection_slugs'] : null,
        ]);
        $fallbackSecrets[$fallbackKeyId] = $fallbackSecret['plain'];
        $fallbackKey = ApiKey::query()->with(['role', 'owner'])->findOrFail($fallbackKeyId);
        $legacyRequest = new Request;
        $legacyRequest->attributes->set('apiAccess', new ApiAccessData('api_key', $fallbackKey->role, $fallbackKey));
        $legacyEnforcer = app(CollectionPermissionEnforcerService::class);
        expect($legacyEnforcer->isCollectionReadable($legacyRequest, $legacyCollection))->toBeTrue();
        $fallbackKeyRows[$fallbackKeyId] = $legacyVisibleItems;
        $canReadArchive = $legacyEnforcer->isCollectionReadable($legacyRequest, $legacyArchive);
        expect($canReadArchive)->toBe($name === 'Release evidence');
        $fallbackArchiveRows[$fallbackKeyId] = $canReadArchive ? [$archiveItem] : [];
    }

    $resolver = app(EffectivePermissionResolverService::class);
    $userIds = [$groupSuperAdmin, $directSuperAdmin, $ordinaryUser];
    $effectivePermissions = static fn (): array => array_map(
        static fn (int $id): array => $resolver->permissionsFor(User::query()->findOrFail($id)),
        $userIds,
    );
    $before = $effectivePermissions();
    expect($before)->toBe([PermissionEnum::values(), PermissionEnum::values(), [PermissionEnum::CanShowUsers->value]]);

    expect(Artisan::call('externa:report-api-key-upgrade'))->toBe(0);
    expect(Artisan::output())->toContain(
        'Incident responders (super-admin)',
        json_encode(['operation' => 'archiveAssignment', 'userId' => $groupSuperAdmin, 'groupId' => $mixedGroup, 'roleId' => null], JSON_THROW_ON_ERROR),
        json_encode(['operation' => 'archiveAssignment', 'userId' => $directSuperAdmin, 'groupId' => null, 'roleId' => $editorRole], JSON_THROW_ON_ERROR),
        '"operation":"bindUnverifiedOwner"',
        '"operation":"preserveSpatieCollectionAccess"',
        '"source":"externa-1.6-spatie-fallback"',
    );
    expect(DB::table('user_groups')->count())->toBe(3);

    $rebuildMigration = '2026_12_03_114002_rebuild_spatie_team_keys';
    $expansionMigrations = array_filter(migrationNames(database_path('migrations')), fn (string $name): bool => $name < $rebuildMigration);
    expect(Artisan::call('migrate', [
        '--path' => array_map(fn (string $name): string => database_path("migrations/{$name}.php"), $expansionMigrations),
        '--realpath' => true,
        '--force' => true,
    ]))->toBe(0, Artisan::output());
    expect($effectivePermissions())->toBe($before);

    foreach ([$groupSuperAdmin, $directSuperAdmin] as $userId) {
        expect($resolver->roleNamesFor(User::query()->findOrFail($userId)))->toBe([RoleEnum::SuperAdmin->value]);
    }

    $protectedGroup = DB::table('user_groups')->where('split_from_group_id', $mixedGroup)->firstOrFail();
    expect($protectedGroup->name)->toBe('Incident responders (super-admin)');
    expect((bool) $protectedGroup->is_instance)->toBeTrue();
    expect((bool) DB::table('user_groups')->where('id', $superAdminGroup)->value('is_instance'))->toBeTrue();
    expect(DB::table('user_groups')->where('id', $mixedGroup)->value('name'))->toBe('Incident responders');
    expect(DB::table('user_group_role')->where('user_group_id', $mixedGroup)->pluck('role_id')->map(intval(...))->all())->toBe([$editorRole]);
    expect(DB::table('user_group_role')->where('user_group_id', $protectedGroup->id)->pluck('role_id')->map(intval(...))->all())->toBe([$superAdminRole]);
    expect(DB::table('user_group_user')->where('user_group_id', $protectedGroup->id)->value('created_at'))->toBe($joinedAt);
    expect(DB::table('user_group_user')->where('user_group_id', $mixedGroup)->value('created_at'))->toBe($joinedAt);
    expect(DB::table('archived_access_assignments')->count())->toBe(3);
    expect(DB::table('activity_log')->where('event', 'access_group_split')->count())->toBe(1);
    expect(DB::table('activity_log')->where('event', 'access_assignment_archived')->count())->toBe(3);

    $archivedMembership = DB::table('archived_access_assignments')->where('user_id', $groupSuperAdmin)
        ->where('source_key', 'group:'.$mixedGroup)->value('original_assignment');
    expect(json_decode((string) $archivedMembership, true, flags: JSON_THROW_ON_ERROR))->toMatchArray([
        'user_group_id' => $mixedGroup,
        'user_id' => $groupSuperAdmin,
        'created_at' => $joinedAt,
        'expires_at' => null,
    ]);

    expect(Artisan::call('externa:backfill-access-groups'))->toBe(0);
    expect(DB::table('user_groups')->count())->toBe(4);
    expect(DB::table('archived_access_assignments')->count())->toBe(3);

    $snapshot = static fn (): array => [
        'roles' => DB::table('roles')->orderBy('id')->get()->toArray(),
        'permissions' => DB::table('permissions')->orderBy('id')->get()->toArray(),
        'role_has_permissions' => DB::table('role_has_permissions')->orderBy('role_id', 'asc')->get()->toArray(),
        'model_has_roles' => DB::table('model_has_roles')->orderBy('model_id')->get()->toArray(),
        'model_has_permissions' => DB::table('model_has_permissions')->orderBy('model_id')->get()->toArray(),
    ];
    $beforeRebuild = $snapshot();
    expect(Artisan::call('migrate', ['--force' => true]))->toBe(0, Artisan::output());
    $rebuild = require database_path("migrations/{$rebuildMigration}.php");
    $rebuild->up();

    foreach ($beforeRebuild as $tableName => $rows) {
        $columns = array_keys((array) $rows[0]);
        expect(DB::table($tableName)->select($columns)->orderBy($columns[0])->get()->toArray())->toEqual($rows);
    }

    expect(DB::table('roles')->where('id', $superAdminRole)->value('organisation_id'))->toBeNull();
    expect(DB::table('roles')->where('id', $editorRole)->value('organisation_id'))->toBe(Organisation::DEFAULT_ID);
    expect(DB::table('model_has_roles')->where('role_id', $superAdminRole)->value('organisation_id'))->toBe(Organisation::DEFAULT_ID);
    expect(DB::table('model_has_permissions')->where('permission_id', $editorPermission)->value('organisation_id'))->toBe(Organisation::DEFAULT_ID);
    expect(Schema::hasIndex('model_has_roles', ['organisation_id', 'role_id', 'model_id', 'model_type'], 'primary'))->toBeTrue();
    expect(Schema::hasIndex('model_has_permissions', ['organisation_id', 'permission_id', 'model_id', 'model_type'], 'primary'))->toBeTrue();
    expect(Schema::hasIndex('roles', 'roles_organisation_name_guard_unique', 'unique'))->toBeTrue();
    expect(Schema::hasIndex('roles', 'roles_name_guard_name_unique'))->toBeFalse();

    if (DB::getDriverName() === 'sqlite') {
        expect(DB::select('PRAGMA foreign_key_check'))->toBe([]);
    }

    expect(config('permission.teams'))->toBeTrue();
    $resolver->forget();
    expect($effectivePermissions())->toBe($before);

    $accessPermissions = app(AccessPermissionResolver::class);

    foreach ($userIds as $index => $userId) {
        $actual = $accessPermissions->permissionsFor(User::query()->findOrFail($userId));
        expect($actual)->toEqualCanonicalizing($before[$index]);
    }

    (new AssertsSpatieTeamSchema(app('config'), DB::connection()))->assertWhenTeamsEnabled();
    (new PerimeterConformanceService)->assertGuardedUserGroupRelation((new User)->groups());
    (new AssertsRolesSchema(DB::connection()))->assertShape();
    $principalsSchema = new AssertsPrincipalsSchema(
        DB::connection(),
        fn (): int => User::factory()->create()->id,
        fn (): string => (string) Organisation::query()->forceCreate(['name' => 'Rehearsal sibling'])->getKey(),
        fn (string $organisationId): int => Organisation::query()->whereKey($organisationId)->delete(),
    );
    $principalsSchema->assertShape();
    $principalsSchema->assertConstraints();
    expect(Artisan::call('access:check'))->toBe(0, Artisan::output());

    $importedKey = app(ApiKeyAuthenticatorService::class)->findByToken($secret['plain'], '127.0.0.1');
    expect($importedKey->id)->toBe($legacyKeyId)
        ->and($importedKey->key_hash)->toBe($releasedKey['key_hash'])
        ->and($importedKey->key_prefix)->toBe($releasedKey['key_prefix'])
        ->and($importedKey->collection_slugs)->toBe(['incident-files'])
        ->and($importedKey->grantedScopes())->toBe([ApiKeyScopeEnum::CollectionsRead, ApiKeyScopeEnum::FilesRead]);
    $service = $importedKey->ownerPrincipal()->firstOrFail();
    $ceiling = $importedKey->ceilingPrincipal()->firstOrFail();
    expect($service->owner()->firstOrFail()->user_id)->toBe($groupSuperAdmin)
        ->and($service->owner_principal_id)->toBe($ceiling->owner_principal_id)
        ->and($service->user_id)->toBeNull();
    expect(DB::table('resource_grants')->where('principal_id', $ceiling->id)->orderBy('action_key')->pluck('action_key')->unique()->values()->all())
        ->toBe(['content', 'read', 'transform']);
    expect(DB::table('collections_items_values')->orderBy('id')->get()->all())->toEqual($originalValues)
        ->and(DB::table('collection_permissions')->where('id', $legacyCollectionGrantId)->exists())->toBeTrue();

    if (DB::getDriverName() === 'mysql') {
        // Refresh statistics after importing the fixture's grants. Stale estimates can
        // lead MySQL to expand the nested field-permission queries into large semijoins.
        DB::selectFromWriteConnection('ANALYZE TABLE resource_grants');
    }

    $collection = Collection::query()->findOrFail($collectionId);
    $scope = new ResourceScopeData('collection', $collection->public_id);
    $perimeter = app(PerimeterEvaluatorService::class);
    request()->attributes->set('apiAccess', new ApiAccessData('api_key', $importedKey->role, $importedKey));

    try {
        expect($perimeter->allowsMany(new PerimeterRequestData(ExternaResourceRegistryService::ITEMS, 'read', Organisation::DEFAULT_ID, $scope),
            [$approvedItem, $pendingItem]))->toBe($legacyVisibleItems);
        $fields = new PerimeterRequestData(ExternaResourceRegistryService::FIELDS, 'read', Organisation::DEFAULT_ID, $scope);
        expect($perimeter->fieldsFor($fields, $approvedItem))->toBe(['title'])
            ->and($perimeter->fieldsFor($fields, $pendingItem))->toBe([]);
    } finally {
        request()->attributes->remove('apiAccess');
    }

    $itemRead = new PerimeterRequestData(ExternaResourceRegistryService::ITEMS, 'read', Organisation::DEFAULT_ID, $scope);
    $fieldRead = new PerimeterRequestData(ExternaResourceRegistryService::FIELDS, 'read', Organisation::DEFAULT_ID, $scope);
    $itemUpdate = new PerimeterRequestData(ExternaResourceRegistryService::ITEMS, 'update', Organisation::DEFAULT_ID, $scope);
    $archive = Collection::query()->findOrFail($archiveCollectionId);
    $archiveRead = new PerimeterRequestData(
        ExternaResourceRegistryService::ITEMS, 'read', Organisation::DEFAULT_ID, new ResourceScopeData('collection', $archive->public_id),
    );

    foreach ($fallbackSecrets as $keyId => $fallbackSecret) {
        $key = app(ApiKeyAuthenticatorService::class)->authenticate(new Request, $fallbackSecret);
        expect($key->id)->toBe($keyId);
        request()->attributes->set('apiAccess', new ApiAccessData('api_key', $key->role, $key));

        try {
            expect($perimeter->allowsMany($itemRead, [$approvedItem, $pendingItem]))->toBe($fallbackKeyRows[$keyId])
                ->and($perimeter->allowsMany($archiveRead, [$archiveItem]))->toBe($fallbackArchiveRows[$keyId])
                ->and($perimeter->fieldsFor($fieldRead, $approvedItem))->toBe(['title'])
                ->and($perimeter->allows($itemUpdate, $approvedItem))->toBeFalse();
        } finally {
            request()->attributes->remove('apiAccess');
        }
    }

    expect(DB::table('access_rollout_state')->value('cutover_epoch'))->toEqual(0);

    foreach ($fallbackSecrets as $keyId => $fallbackSecret) {
        $response = $this->withToken($fallbackSecret)->getJson('/api/v1/collections/incident-files/items?locale=en')->assertOk();
        expect(array_column($response->json('data'), 'id'))->toBe($fallbackKeyRows[$keyId]);
        $response->assertJsonPath('data.0.data', ['title' => 'Incident record'])
            ->assertJsonPath('meta.total', count($fallbackKeyRows[$keyId]));

        $graphQl = $this->withToken($fallbackSecret)->postJson('/api/graphql', [
            'query' => 'query { items(collection: "incident-files") { data { id data } meta { total } } }',
        ])->assertOk()->assertJsonMissingPath('errors');
        expect(array_map(intval(...), array_column($graphQl->json('data.items.data'), 'id')))->toBe($fallbackKeyRows[$keyId]);
        $graphQl->assertJsonPath('data.items.data.0.data', ['title' => 'Incident record'])
            ->assertJsonPath('data.items.meta.total', count($fallbackKeyRows[$keyId]));
    }

    expect(DB::table('activity_log')->where('event', 'api_key_spatie_fallback_imported')->count())->toBe(2);
    expect(app(ImportSpatieFallbackGrantsAction::class)->execute())->toBe(0);
    request()->attributes->remove('apiAccess');
    $this->actingAs(User::query()->findOrFail($fallbackOwner));
    expect($perimeter->allows($itemRead, $approvedItem))->toBeFalse();
    auth()->forgetGuards();

    $revokedKey = ApiKey::query()->findOrFail(array_key_first($fallbackSecrets));
    expect(Artisan::call('externa:revoke-api-key-compatibility', ['key' => $revokedKey->uuid, '--dry-run' => true]))->toBe(0);
    expect(Artisan::output())->toContain('Found 3 compatibility grant(s).');
    expect(DB::table('activity_log')->where('event', 'api_key_spatie_fallback_revoked')->count())->toBe(0);
    expect(Artisan::call('externa:revoke-api-key-compatibility', ['key' => $revokedKey->uuid]))->toBe(0);
    expect(Artisan::output())->toContain('Revoked 3 compatibility grant(s).');
    expect(DB::table('activity_log')->where('event', 'api_key_spatie_fallback_revoked')->count())->toBe(3)
        ->and(app(ImportSpatieFallbackGrantsAction::class)->execute())->toBe(0);

    foreach ($fallbackSecrets as $keyId => $fallbackSecret) {
        $key = app(ApiKeyAuthenticatorService::class)->authenticate(new Request, $fallbackSecret);
        request()->attributes->set('apiAccess', new ApiAccessData('api_key', $key->role, $key));

        try {
            expect($perimeter->allowsMany($itemRead, [$approvedItem, $pendingItem]))
                ->toBe($keyId === $revokedKey->id ? [] : $fallbackKeyRows[$keyId]);
        } finally {
            request()->attributes->remove('apiAccess');
        }
    }

    expect(DB::table('access_rollback_denials')->where('source_public_id', $revokedKey->uuid)->count())->toBe(3);
    $this->withToken($fallbackSecrets[$revokedKey->id])->getJson('/api/v1/collections/incident-files/items')->assertForbidden();

    $principal = Principal::query()->where('user_id', $ordinaryUser)->sole();
    expect($principal->organisation_id)->toBe(Organisation::DEFAULT_ID);
    expect(Principal::query()->where('user_id', $unverifiedWithoutKey)->doesntExist())->toBeTrue();
    $unverifiedKey = app(ApiKeyAuthenticatorService::class)->authenticate(new Request, $unverifiedSecret['plain']);
    expect($unverifiedKey->id)->toBe($unverifiedKeyId)
        ->and($unverifiedKey->has_legacy_unverified_owner)->toBeTrue()
        ->and($unverifiedKey->ownerPrincipal()->firstOrFail()->user_id)->toBe($directSuperAdmin)
        ->and($unverifiedKey->key_hash)->toBe($unverifiedSecret['hash'])
        ->and($unverifiedKey->collection_slugs)->toBe($importedKey->collection_slugs)
        ->and($unverifiedKey->grantedScopes())->toBe($importedKey->grantedScopes());
    app(BackfillAccessPrincipalsAction::class)->execute();
    expect(Principal::query()->where('user_id', $ordinaryUser)->sole()->id)->toBe($principal->id);

    expect(Artisan::call('externa:restore-access-assignments', ['userId' => $groupSuperAdmin]))->toBe(1);

    DB::table('user_group_user')->where('user_group_id', $protectedGroup->id)->where('user_id', $groupSuperAdmin)->delete();
    $resolver->forget();
    expect($resolver->permissionsFor(User::query()->findOrFail($groupSuperAdmin)))->toBe([]);
    DB::table('users')->where('id', $groupSuperAdmin)->update(['is_active' => false]);
    expect(Artisan::call('externa:restore-access-assignments', ['userId' => $groupSuperAdmin]))->toBe(1)
        ->and(Artisan::output())->toContain('only for an active user');
    DB::table('users')->where('id', $groupSuperAdmin)->update(['is_active' => true]);
    expect(Artisan::call('externa:restore-access-assignments', ['userId' => $groupSuperAdmin]))->toBe(0);
    expect($resolver->permissionsFor(User::query()->findOrFail($groupSuperAdmin)))->toBe([PermissionEnum::CanShowUsers->value]);
    expect(DB::table('archived_access_assignments')->where('user_id', $groupSuperAdmin)->whereNotNull('restored_at')->count())->toBe(2);

    DB::table('user_group_user')->where('user_group_id', $superAdminGroup)->where('user_id', $directSuperAdmin)->delete();
    DB::table('model_has_roles')->where('role_id', $superAdminRole)->where('model_id', $directSuperAdmin)->delete();
    expect(Artisan::call('externa:restore-access-assignments', ['userId' => $directSuperAdmin]))->toBe(0);
    expect($resolver->permissionsFor(User::query()->findOrFail($directSuperAdmin)))->toBe([PermissionEnum::CanShowUsers->value]);
    expect(DB::table('activity_log')->where('event', 'access_assignment_restored')->count())->toBe(3);

    // The later activation release would publish this epoch after fencing its writers.
    DB::table('access_rollout_state')->where('id', 1)->update(['cutover_epoch' => 1]);
    $rolloutExpansion = require database_path('migrations/2026_12_03_114016_expand_resource_grant_rollback_state.php');
    $rolloutExpansion->up();
    expect(DB::table('access_rollout_state')->value('cutover_epoch'))->toEqual(1);
    $unrevokedKeyId = array_values(array_diff(array_keys($fallbackSecrets), [$revokedKey->id]))[0];
    $this->withToken($fallbackSecrets[$revokedKey->id])->getJson('/api/v1/collections/incident-files/items')->assertForbidden();
    $this->withToken($fallbackSecrets[$unrevokedKeyId])->getJson('/api/v1/collections/incident-files/items')
        ->assertOk()->assertJsonPath('data.0.data', ['title' => 'Incident record'])->assertJsonPath('meta.total', 1);
    $this->postJson('/api/graphql', [
        'query' => 'query { items(collection: "incident-files") { data { id data } meta { total } } }',
    ])->assertOk()->assertJsonMissingPath('errors')->assertJsonPath('data.items.meta.total', 1);

    Schema::table('user_groups', fn ($table) => $table->dropUnique('user_groups_name_unique'));
    (new AssertsGroupTablesSchema(DB::connection(), Organisation::DEFAULT_ID))->assertShape();
});

test('upgrading v1.5.10 keeps an mcp:read-only key admitted to MCP with exactly its released denials', function (): void {
    $releaseTree = sys_get_temp_dir().'/externa-release-'.bin2hex(random_bytes(4));
    File::ensureDirectoryExists($releaseTree);

    try {
        Process::path(base_path())
            ->run('git archive v1.5.10 database/migrations | tar -x -C '.escapeshellarg($releaseTree))
            ->throw();
        expect(Artisan::call('migrate:fresh', [
            '--path' => $releaseTree.'/database/migrations', '--realpath' => true, '--force' => true,
        ]))->toBe(0, Artisan::output());

        $roleId = DB::table('roles')->insertGetId(['name' => 'Desk assistant', 'guard_name' => 'web']);
        $ownerId = DB::table('users')->insertGetId([
            'first_name' => 'Desk editor', 'email' => 'desk-editor@example.test',
            'password' => 'unused', 'email_verified_at' => now(),
        ]);
        DB::table('model_has_roles')->insert(['role_id' => $roleId, 'model_id' => $ownerId, 'model_type' => (new User)->getMorphClass()]);

        foreach ([PermissionEnum::CanUseAi->value, PermissionEnum::CanShowCollections->value, PermissionEnum::CanEditCollections->value] as $name) {
            DB::table('role_has_permissions')->insert([
                'role_id' => $roleId,
                'permission_id' => DB::table('permissions')->insertGetId(['name' => $name, 'guard_name' => 'web']),
            ]);
        }

        $collectionId = DB::table('collections')->insertGetId(['name' => 'Desk', 'slug' => 'desk']);
        $titleField = DB::table('collections_fields')->insertGetId(['collection_id' => $collectionId, 'name' => 'title', 'type' => FieldTypeEnum::String->value]);
        $itemId = DB::table('collections_items')->insertGetId(['collection_id' => $collectionId]);
        DB::table('collections_items_values')->insert(['item_id' => $itemId, 'field_id' => $titleField, 'value' => json_encode('Released copy', JSON_THROW_ON_ERROR)]);

        foreach (['read', 'create', 'update'] as $action) {
            DB::table('collection_permissions')->insert(['role_id' => $roleId, 'collection_id' => $collectionId, 'action' => $action, 'allowed' => true]);
        }

        $secret = ApiKey::generateSecret();
        $keyUuid = (string) Str::uuid();
        $keyId = DB::table('api_keys')->insertGetId([
            'uuid' => $keyUuid, 'name' => 'Desk assistant', 'key_prefix' => $secret['prefix'],
            'key_hash' => $secret['hash'], 'role_id' => $roleId, 'owner_id' => $ownerId,
            'scopes' => json_encode(['mcp:read'], JSON_THROW_ON_ERROR),
        ]);

        expect(Artisan::call('migrate', ['--force' => true]))->toBe(0, Artisan::output());
    } finally {
        File::deleteDirectory($releaseTree);
    }

    config(['ai.mcp.enabled' => true, 'ai.mcp.write_enabled' => true, 'ai.tools.enabled' => true,
        'ai.tools.write_enabled' => true, 'ai.tools.write_allow' => ['ManageCollectionItems']]);
    $mcp = fn (string $tool, array $arguments) => $this->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
        'params' => ['name' => $tool, 'arguments' => $arguments, '_meta' => [
            'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
            'io.modelcontextprotocol/clientCapabilities' => new stdClass,
            'io.modelcontextprotocol/clientInfo' => ['name' => 'Upgrade rehearsal', 'version' => '1.0.0'],
        ]],
    ], [
        'Authorization' => 'Bearer '.$secret['plain'], 'Accept' => 'application/json, text/event-stream',
        'MCP-Protocol-Version' => '2026-07-28', 'Mcp-Method' => 'tools/call', 'Mcp-Name' => $tool,
    ])->json() ?? [];

    // 1.5.10 admitted the key, then refused each item action for lack of a resource scope.
    $listed = $mcp('list_collections', []);
    $read = $mcp('get_item', ['item_id' => $itemId]);
    $write = $mcp('create_item', ['collection_id' => $collectionId, 'data_json' => '{"title":"New"}']);
    $key = DB::table('api_keys')->where('id', $keyId)->first();

    expect($key->scopes)->toBe('["mcp:read"]')
        ->and((bool) $key->is_legacy_mcp_only)->toBeTrue()
        ->and($key->ceiling_principal_id)->not->toBeNull()
        ->and(DB::table('resource_grants')->where('source_public_id', $keyUuid)->count())->toBe(0)
        ->and($listed)->toHaveKey('jsonrpc')
        ->and(($read['result']['isError'] ?? false) || isset($read['error']))->toBeTrue()
        ->and(json_encode($read))->not->toContain('Released copy')
        ->and(($write['result']['isError'] ?? false) || isset($write['error']))->toBeTrue()
        ->and(DB::table('collections_items')->count())->toBe(1);

    $this->getJson('/api/v1/collections/desk/items', ['Authorization' => 'Bearer '.$secret['plain']])
        ->assertForbidden()->assertJsonPath('scope', 'collections:read');
});

/**
 * 114004 turns the group TIMESTAMP columns into DATETIME read in UTC: seed and snapshot in UTC
 * too, or a MySQL server in another time zone reports the same instants as rewritten.
 */
function useUtcSession(): void
{
    if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
        DB::statement("SET time_zone = '+00:00'");
    }
}

/**
 * Tables, columns, indexes and foreign keys by content (index and constraint names left out),
 * with the order columns were added in left out too: an upgrade appends where a fresh install
 * declares in place.
 *
 * @return array<string, mixed>
 */
function schemaShape(): array
{
    $shape = [];

    foreach (Schema::getTableListing(Schema::getCurrentSchemaListing(), schemaQualified: false) as $table) {
        $shape[$table] = [
            'columns' => collect(Schema::getColumns($table))
                ->mapWithKeys(fn (array $column): array => [$column['name'] => [$column['type'], $column['nullable'], $column['default'], $column['auto_increment']]])
                ->sortKeys()
                ->all(),
            'indexes' => collect(Schema::getIndexes($table))
                ->map(fn (array $index): string => ($index['primary'] ? 'primary' : ($index['unique'] ? 'unique' : 'index')).'('.implode(',', $index['columns']).')')
                ->sort()
                ->values()
                ->all(),
            'foreignKeys' => collect(Schema::getForeignKeys($table))
                ->map(fn (array $key): string => implode(',', $key['columns']).'->'.$key['foreign_table'].'('.implode(',', $key['foreign_columns']).') '.$key['on_delete'].' '.$key['on_update'])
                ->sort()
                ->values()
                ->all(),
        ];
    }

    ksort($shape);

    return [
        'tables' => $shape,
        'views' => collect(Schema::getViews(Schema::getCurrentSchemaListing()))->pluck('name')->sort()->values()->all(),
    ];
}

/**
 * Runs one migrate command as managed MySQL (Laravel Cloud) would, which refuses keyless tables
 * (error 3750). The session is reset after: the connection outlives the test, and the release
 * migrations create keyless tables.
 *
 * @param  array<string, mixed>  $options
 */
function migrateRequiringPrimaryKeys(string $command, array $options): void
{
    ReleaseSchema::requiringPrimaryKeys(
        fn () => expect(Artisan::call($command, [...$options, '--force' => true]))->toBe(0, Artisan::output()),
    );
}

test('a fresh install and an upgraded install of the last release end with the same schema', function () {
    ReleaseSchema::migrateFresh(ReleaseSchema::lastTag());

    migrateRequiringPrimaryKeys('migrate', []);
    $upgradedShape = schemaShape();

    migrateRequiringPrimaryKeys('migrate:fresh', ['--drop-views' => true]);

    expect($upgradedShape)->toBe(schemaShape());
});
