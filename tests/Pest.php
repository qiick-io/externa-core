<?php

use App\Actions\ApiKeys\CreateApiKeyAction;
use App\Actions\Mcp\GrantMcpClientAccessAction;
use App\Data\Api\ApiAccessData;
use App\Data\Api\ApiKeyData;
use App\Data\Mcp\McpClientGrantData;
use App\Enums\ApiKeyScopeEnum;
use App\Enums\CollectionPermissionActionEnum;
use App\Enums\FilePermissionActionEnum;
use App\Enums\FileTypeEnum;
use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Models\ApiKey;
use App\Models\Collection;
use App\Models\CollectionPermission;
use App\Models\File;
use App\Models\FilePermission;
use App\Models\Role;
use App\Models\User;
use App\Services\Api\CollectionPermissionGuardService;
use App\Services\Api\FilePermissionGuardService;
use App\Services\Authorization\EffectivePermissionResolverService;
use App\Services\Settings\ProjectSettingsService;
use App\Services\Webhooks\OutboundWebhookTransportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Laravel\Passport\ClientRepository;
use Pest\Browser\Playwright\Page;
use Qiick\Outbound\Contracts\HostResolverContract;
use Qiick\Outbound\Http\OutboundHttpStackData;
use Qiick\Outbound\Testing\FakeHostResolver;
use Tests\Support\ActivityEventLabelsTestTrait;
use Tests\TestCase;

// `externa:upgrade` runs `optimize:clear`, which deletes the compiled package manifests. A parallel worker
// that boots at that moment gets no package providers (so bcrypt, not Argon2id): each process keeps its own.
foreach (['APP_PACKAGES_CACHE', 'APP_SERVICES_CACHE'] as $manifestVariable) {
    $manifestPath = sys_get_temp_dir().'/'.uniqid('externa-tests-'.getmypid().'-', true).'.php';
    $_ENV[$manifestVariable] = $_SERVER[$manifestVariable] = $manifestPath;
    register_shutdown_function(static fn (): bool => @unlink($manifestPath));
}

/** Route the webhook's private HTTP client through the test's HTTP fake. */
function fakeOutboundWebhookTransport(?HostResolverContract $resolver = null, bool $allowPrivateHosts = false): void
{
    $stack = OutboundHttpStackData::make(
        $resolver ?? new FakeHostResolver(['example.com' => ['93.184.216.34']]),
        allowPrivateHosts: $allowPrivateHosts,
        httpsOnly: false,
        httpFactory: Http::preventStrayRequests(),
    );

    app()->instance(OutboundWebhookTransportService::class, new OutboundWebhookTransportService(
        $stack->guard,
        $stack->client,
    ));
}

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind a different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class, ActivityEventLabelsTestTrait::class)
    ->beforeEach(function (): void {
        $this->recordActivityEventsForLabelCheck();
    })
    ->afterEach(function (): void {
        $this->assertRecordedActivityEventLabels();
    })
    ->in('Feature');

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Browser');

// Bounded Playwright waits — default 5s is tight for Inertia+AI drawer opens in CI.
pest()->browser()->timeout(10_000);

// Drop ProjectSettings memo between Browser tests — RefreshDatabase alone leaves stale two_factor_required etc.
uses()->afterEach(function () {
    if (app()->bound(ProjectSettingsService::class)) {
        app(ProjectSettingsService::class)->forgetRawCache();
    }
})->in('Browser');

pest()->extend(TestCase::class)
    ->in('Unit');

pest()->extend(TestCase::class)
    ->in('Arch');

// The release upgrade rehearsal rebuilds its own database (#792): no RefreshDatabase.
pest()->extend(TestCase::class)
    ->in('Upgrade');

// These suites assert the outcome of an operation after a browser has confirmed it.
uses()->beforeEach(function (): void {
    $this->confirmSensitiveRequests();
})->in(
    'Feature/Admin/AccountMaintenanceTest.php',
    'Feature/Admin/ActivityLogExportTest.php',
    'Feature/Admin/ActivityLogTest.php',
    'Feature/Admin/OrganisationAdministrationTest.php',
    'Feature/Admin/RoleDeleteWithApiKeysTest.php',
    'Feature/Admin/RoleDuplicateTest.php',
    'Feature/Admin/RolePermissionManagementTest.php',
    'Feature/Admin/SearchInputLimitsTest.php',
    'Feature/Admin/SuperAdminEscalationGuardTest.php',
    'Feature/Admin/UserGroupManagementTest.php',
    'Feature/Admin/UserManagementTest.php',
    'Feature/Api/ApiKeyOwnerBindingTest.php',
    'Feature/Api/PublicCollectionApiTest.php',
    'Feature/Auth/OidcAuthenticationTest.php',
    'Feature/Auth/RequireTwoFactorTest.php',
    'Feature/Deploy/DeployHookTest.php',
    'Feature/Security/PasswordPolicyTest.php',
    'Feature/Settings/LocaleTest.php',
    'Feature/Settings/Pr924DeltaFixTest.php',
    'Feature/Settings/Pr924ReviewFixTest.php',
    'Feature/Settings/ProfileUpdateTest.php',
    'Feature/Users/UserPublicIdTest.php',
    'Feature/Webhooks/OutboundWebhookPinTest.php',
    'Feature/Webhooks/OutboundWebhookTest.php',
    'Feature/Webhooks/WebhookSsrfGuardTest.php',
);

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

/** The activity log purge and `audit:check` refuse the array store of the test environment. */
function useSharedLockStore(): void
{
    $directory = storage_path('framework/testing/cache-'.(getenv('TEST_TOKEN') ?: getmypid()));
    config(['cache.default' => 'file', 'cache.stores.file.path' => $directory, 'cache.stores.file.lock_path' => $directory]);
}

/** Outbound's deploy check needs a store with atomic, owner-checked lock release. */
function useDatabaseCacheStore(): void
{
    config(['cache.default' => 'database']);
    app()->forgetInstance('cache.store');
}

function publicRole(): Role
{
    return Role::query()->where('name', RoleEnum::Public->value)->firstOrFail();
}

/**
 * @param  list<CollectionPermissionActionEnum|string>  $actions
 */
function grantRoleActions(Role $role, Collection $collection, array $actions): void
{
    foreach ($actions as $action) {
        $value = $action instanceof CollectionPermissionActionEnum ? $action->value : $action;
        CollectionPermission::query()->updateOrCreate(
            [
                'role_id' => $role->id,
                'collection_id' => $collection->id,
                'action' => $value,
            ],
            ['allowed' => true],
        );
    }

    app(CollectionPermissionGuardService::class)->forget($role->id);
}

/**
 * @param  list<CollectionPermissionActionEnum|string>  $actions
 */
function grantPublicActions(Collection $collection, array $actions): void
{
    grantRoleActions(publicRole(), $collection, $actions);
}

function makePostsCollection(): Collection
{
    return Collection::query()->create([
        'name' => 'Posts',
        'slug' => 'posts',
        'is_singleton' => false,
        'sort_order' => 1,
    ]);
}

/**
 * @return array{role: Role, plain: string, key: ApiKey}
 */
function makeApiKeyForRole(?Role $role = null): array
{
    $role ??= Role::factory()->create(['name' => 'api-consumer-'.uniqid()]);

    $secret = ApiKey::generateSecret();
    $key = ApiKey::factory()->withSecret($secret)->for($role)->create(['name' => 'Partner']);

    return ['role' => $role, 'plain' => $secret['plain'], 'key' => $key];
}

/**
 * Grant public Files API actions on a role (role ACL only; key scopes applied separately).
 *
 * @param  list<FilePermissionActionEnum|string>  $actions
 */
function grantFileActions(Role $role, array $actions): void
{
    foreach ($actions as $action) {
        $value = $action instanceof FilePermissionActionEnum ? $action->value : $action;
        FilePermission::query()->updateOrCreate(
            [
                'role_id' => $role->id,
                'action' => $value,
            ],
            ['allowed' => true],
        );
    }

    app(FilePermissionGuardService::class)->forget($role->id);
}

function filesPublicRole(): Role
{
    return Role::query()->where('name', RoleEnum::Public->value)->firstOrFail();
}

/**
 * @param  list<FilePermissionActionEnum|string>  $actions
 */
function grantPublicFileActions(array $actions): void
{
    grantFileActions(filesPublicRole(), $actions);
}

/**
 * Create a stored file row for Public API tests (caller must Storage::fake('assets')).
 */
function makeStoredFile(string $name = 'hero.jpg'): File
{
    Storage::disk('assets')->put('2026/07/'.$name, 'fake-bytes');

    return File::query()->create([
        'type' => FileTypeEnum::File,
        'name' => $name,
        'path' => '/'.$name,
        'disk' => 'assets',
        'storage_path' => '2026/07/'.$name,
        'mime_type' => 'image/jpeg',
        'size' => 10,
        'width' => 1600,
        'height' => 900,
        'hash' => hash('sha256', 'fake-bytes'),
    ]);
}

/**
 * Assign AI-related permissions to a user via a disposable test role.
 *
 * Creates a unique role per call so parallel tests do not share permission state.
 *
 * @param  list<string>  $permissions  Spatie permission names.
 */
function grantAiPermissions(User $user, array $permissions): User
{
    $role = Role::query()->firstOrCreate([
        'name' => 'test-ai-'.uniqid(),
        'guard_name' => config('auth.defaults.guard', 'web'),
    ]);
    $role->syncPermissions($permissions);
    $user->syncRoles([$role]);

    return $user;
}

/**
 * Run the callback as an MCP request from an API key owned by `$owner`, bound where the `/mcp`
 * middleware binds it, so a write the callback parks keeps the key (as every real MCP call does).
 *
 * The key gets a fresh role with no permissions unless `$role` is given: a key acts with its
 * own role's grants, never its owner's, so a test whose call needs a permission passes the role.
 *
 * @template TReturn
 *
 * @param  callable(): TReturn  $callback
 * @return TReturn
 */
function asMcpApiKey(User $owner, callable $callback, ?Role $role = null): mixed
{
    config(['ai.mcp.write_enabled' => true]);
    $apiKey = ApiKey::factory()
        ->withScopes(ApiKeyScopeEnum::CollectionsWrite, ApiKeyScopeEnum::FilesWrite)
        ->create(['owner_id' => $owner->id, ...($role !== null ? ['role_id' => $role->id] : [])]);

    app()->instance(ApiAccessData::class, new ApiAccessData(actor: 'api_key', role: $apiKey->role, apiKey: $apiKey));

    try {
        return $callback();
    } finally {
        app()->forgetInstance(ApiAccessData::class);
    }
}

/**
 * Spatie collection permission names used by admin collection routes.
 *
 * @return list<string>
 */
function allCollectionPermissions(): array
{
    return [
        PermissionEnum::CanShowCollections->value,
        PermissionEnum::CanCreateCollections->value,
        PermissionEnum::CanEditCollections->value,
        PermissionEnum::CanDeleteCollections->value,
        PermissionEnum::CanRestoreCollections->value,
        PermissionEnum::CanForceDeleteCollections->value,
        PermissionEnum::CanSubmitCollections->value,
        PermissionEnum::CanApproveCollections->value,
    ];
}

/**
 * Assign collection permissions to a user via a disposable test role.
 *
 * @param  list<string>|null  $permissions  Defaults to full collection CRUD set.
 */
function grantCollectionPermissions(User $user, ?array $permissions = null): User
{
    $role = Role::query()->firstOrCreate([
        'name' => 'test-collections-'.uniqid(),
        'guard_name' => config('auth.defaults.guard', 'web'),
    ]);
    $role->syncPermissions($permissions ?? allCollectionPermissions());
    $user->syncRoles([$role]);

    return $user;
}

/**
 * Assign project-settings permissions via a disposable test role.
 *
 * @param  list<string>  $permissions
 */
function grantProjectSettingsPermissions(User $user, array $permissions): User
{
    $role = Role::query()->firstOrCreate([
        'name' => 'test-project-settings-'.uniqid(),
        'guard_name' => config('auth.defaults.guard', 'web'),
    ]);
    $role->syncPermissions($permissions);
    $user->syncRoles([$role]);

    return $user;
}

/**
 * Assign file-manager permissions via a disposable test role.
 *
 * @param  list<string>  $permissions
 */
function grantFilePermissions(User $user, array $permissions): User
{
    $role = Role::query()->firstOrCreate([
        'name' => 'test-file-manager-'.uniqid(),
        'guard_name' => config('auth.defaults.guard', 'web'),
    ]);
    $role->syncPermissions($permissions);
    $user->syncRoles([$role]);

    return $user;
}

/**
 * @return list<array<string, mixed>>
 */
function sampleTransformPresets(): array
{
    return [
        [
            'key' => 'thumbnail',
            'fit' => 'contain',
            'width' => 128,
            'height' => 128,
            'quality' => 82,
            'without_enlargement' => true,
            'format' => 'auto',
        ],
        [
            'key' => 'hero',
            'fit' => 'cover',
            'width' => 800,
            'height' => 450,
            'quality' => 90,
            'without_enlargement' => false,
            'format' => 'webp',
        ],
    ];
}

/**
 * Minimal valid payload for PUT general project settings.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function baseProjectPayload(array $overrides = []): array
{
    return array_merge([
        'app_name' => null,
        'description' => null,
        'url' => null,
        'report_issue_url' => null,
        'report_bug_url' => null,
        'report_error_url' => null,
    ], $overrides);
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function baseLocalizationPayload(array $overrides = []): array
{
    return array_merge([
        'default_language' => 'en',
        'content_locales' => ['en', 'it'],
        'default_content_locale' => 'en',
        'fallback_content_locales' => ['en', 'it'],
    ], $overrides);
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function baseSecurityPayload(array $overrides = []): array
{
    return array_merge([
        'password_policy' => 'strong',
        'breach_check' => false,
        'login_max_attempts' => 5,
        'registration_enabled' => true,
        'email_verification_required' => false,
        'two_factor_required' => false,
        'oidc_enabled' => false,
        'oidc_jit_provisioning' => false,
        'oidc_auto_link' => false,
        'oidc_only' => false,
    ], $overrides);
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function baseContentPayload(array $overrides = []): array
{
    return array_merge([
        'preview_url_default' => null,
        'revision_retention_count' => null,
        'revision_retention_days' => null,
    ], $overrides);
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function baseFilesPayload(array $overrides = []): array
{
    return array_merge([
        'files_max_upload_bytes' => null,
        'chat_max_upload_bytes' => null,
        'allowed_transformations' => [],
        'preset_transformations' => sampleTransformPresets(),
    ], $overrides);
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function baseApiPayload(array $overrides = []): array
{
    return array_merge([
        'public_api_allowed_origins' => [],
    ], $overrides);
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function baseIntegrationsPayload(array $overrides = []): array
{
    return array_merge([
        'webhook_url' => null,
        'webhook_secret' => null,
        'notifier_slack_webhook_url' => null,
        'notifier_telegram_bot_token' => null,
        'notifier_telegram_chat_id' => null,
        'deploy_hooks' => [],
        'deploy_on_publish' => false,
    ], $overrides);
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function baseSidebarPayload(array $overrides = []): array
{
    return array_merge([
        'sidebar_modules' => config('settings.project.defaults.sidebar_modules'),
    ], $overrides);
}

/**
 * SQLite rebuilds `users` for a dropColumn / change() and cannot carry the users standard's
 * `lower(email)` expression index across it; tests that rebuild the table drop it first.
 */
function dropUsersEmailLowerIndexBeforeSqliteRebuild(): void
{
    if (DB::getDriverName() === 'sqlite') {
        DB::statement('DROP INDEX IF EXISTS users_email_lower_unique');
    }
}

/** Give Pest's acting user the browser session that a normal sign-in creates. */
function actAsBrowserUserForConfirmation(TestCase $test, User $user): void
{
    $test->actingAs($user);
    $guard = Auth::guard('web');
    $test->withSession([$guard->getName() => $user->getAuthIdentifier()]);
}

/** Complete the real identity confirmation dialog for a browser fixture. */
function confirmBrowserIdentity(Page $page, string $password = 'password'): void
{
    $credentials = 'form:has(input[autocomplete="current-password"])';
    $page->locator($credentials.' input[autocomplete="current-password"]')->fill($password);
    $page->locator($credentials.' button[type="submit"]')->click();
    $page->locator($credentials)->waitFor(['state' => 'hidden']);
}

/**
 * An API key and an OAuth grant of the person, issued the way the app issues them.
 *
 * @return array{key: ApiKey, token: string, grant: ApiKey}
 */
function issueKeyAndOAuthGrant(User $owner, Role $role, string $keyName): array
{
    $role->givePermissionTo(array_column(ApiKeyScopeEnum::CollectionsRead->requiredCreatorPermissions(), 'value'));
    app(EffectivePermissionResolverService::class)->forget($owner);
    $issued = app(CreateApiKeyAction::class)->execute(new ApiKeyData(
        $keyName, $role->id, $owner->id, $owner, null, [ApiKeyScopeEnum::CollectionsRead], ['127.0.0.1', '192.0.2.1'], null, now()->addMonth()->toImmutable(),
    ));
    $client = app(ClientRepository::class)->createAuthorizationCodeGrantClient('Connector', ['https://client.example.test/callback'], false);
    $grant = app(GrantMcpClientAccessAction::class)->execute(
        new McpClientGrantData($owner, $client, 'https://client.example.test/callback', $role->id, [ApiKeyScopeEnum::CollectionsRead], null),
    );

    return ['key' => $issued->apiKey->refresh(), 'token' => $issued->plainTextKey, 'grant' => $grant->refresh()];
}

/** @return list<string> the tables with a row that holds the text */
function tablesHolding(string $text): array
{
    return array_values(array_filter(
        Schema::getTableListing(Schema::getCurrentSchemaListing(), schemaQualified: false),
        fn (string $table): bool => str_contains((string) json_encode(DB::table($table)->get(), JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES), $text),
    ));
}
