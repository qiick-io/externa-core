<?php

declare(strict_types=1);

use App\Actions\ApiKeys\ImportOwnedApiKeysAction;
use App\Actions\Roles\ImportRoleResourceGrantsAction;
use App\Data\Api\ApiAccessData;
use App\Enums\ApiKeyScopeEnum;
use App\Enums\CollectionPermissionActionEnum;
use App\Enums\FieldTypeEnum;
use App\Enums\FilePermissionActionEnum;
use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Exceptions\ApiKeyRejectedException;
use App\Models\Activity;
use App\Models\ApiKey;
use App\Models\Collection;
use App\Models\CollectionField;
use App\Models\CollectionItem;
use App\Models\File;
use App\Models\Organisation;
use App\Models\Role;
use App\Models\User;
use App\Services\Api\ApiKeyAuthenticatorService;
use App\Services\Api\ApiKeyOwnerService;
use App\Services\Api\ApiKeyUpgradeReportService;
use App\Services\Api\CollectionPermissionGuardService;
use App\Services\Api\CollectionPermissionSyncService;
use App\Services\Authorization\EffectivePermissionResolverService;
use App\Services\Authorization\ExternaPerimeterActorResolverService;
use App\Services\Authorization\ExternaResourceRegistryService;
use App\Services\Collections\CollectionItemValuesWriterService;
use App\Services\Settings\ProjectSettingsService;
use App\Services\Settings\SettingsRepositoryService;
use Database\Migrations\Support\ReleasedOwnerlessKeySelectorService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Inertia\Testing\AssertableInertia as Assert;
use Qiick\Access\Contracts\PrincipalDirectoryContract;
use Qiick\Access\Data\PerimeterRequestData;
use Qiick\Access\Data\ResourceScopeData;
use Qiick\Access\Resources\PerimeterEvaluatorService;

beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
    $this->seed(RoleSeeder::class);
});

it('preserves a released key for an unverified owner until verification and disables it with the owner', function (): void {
    $collection = makePostsCollection();
    $other = Collection::factory()->create(['slug' => 'restricted']);
    $ownerRole = makeAclOwner($collection, [CollectionPermissionActionEnum::Read]);
    $ownerRole['role']->givePermissionTo(PermissionEnum::CanShowUsers->value);
    $owner = $ownerRole['user'];
    $owner->forceFill(['email_verified_at' => null])->save();
    $credential = makeApiKeyForRole();
    $key = $credential['key'];
    $key->forceFill(['owner_id' => $owner->id, 'collection_slugs' => [$collection->slug], 'scopes' => [ApiKeyScopeEnum::CollectionsRead->value]])->save();
    grantRoleActions($credential['role'], $collection, [CollectionPermissionActionEnum::Read]);
    grantRoleActions($credential['role'], $other, [CollectionPermissionActionEnum::Read]);
    $visible = CollectionItem::factory()->for($collection)->create();
    $restricted = CollectionItem::factory()->for($other)->create();
    app(ImportRoleResourceGrantsAction::class)->execute();

    $this->artisan('externa:report-api-key-upgrade')
        ->expectsOutputToContain('"operation":"bindUnverifiedOwner","keyPublicId":"'.$key->uuid.'","ownerUserId":'.$owner->id)
        ->assertSuccessful();

    $import = app(ImportOwnedApiKeysAction::class);
    expect($import->execute())->toBe(1)->and($import->execute())->toBe(0);
    $imported = app(ApiKeyAuthenticatorService::class)->authenticate(new Request, $credential['plain']);
    $principalId = $imported->owner_principal_id;
    expect($principalId)->not->toBeNull()
        ->and($imported->has_legacy_unverified_owner)->toBeTrue()
        ->and($imported->role_id)->toBe($key->role_id)
        ->and($imported->key_hash)->toBe($key->key_hash)
        ->and($imported->grantedScopes())->toBe([ApiKeyScopeEnum::CollectionsRead])
        ->and($imported->collection_slugs)->toBe([$collection->slug]);

    $scope = new ResourceScopeData('boundary');
    $read = new PerimeterRequestData(ExternaResourceRegistryService::ITEMS, 'read', Organisation::DEFAULT_ID, $scope);
    $write = new PerimeterRequestData(ExternaResourceRegistryService::ITEMS, 'update', Organisation::DEFAULT_ID, $scope);
    $this->actingAs($owner->refresh());
    $this->getJson(route('users.index'))->assertForbidden()->assertJsonPath('message', 'Your email address is not verified.');
    $actors = app(ExternaPerimeterActorResolverService::class);
    expect($actors->resolve($read))->toBeNull();
    request()->attributes->set('apiAccess', new ApiAccessData('api_key', $credential['role'], $imported));

    try {
        expect($actors->resolve($read)?->isCredential)->toBeTrue()
            ->and($actors->resolve($read)?->isDelegated)->toBeFalse()
            ->and(app(PerimeterEvaluatorService::class)->allowsMany($read, [$visible->id, $restricted->id]))->toBe([$visible->id])
            ->and(app(PerimeterEvaluatorService::class)->allows($write, $visible->id))->toBeFalse();
    } finally {
        request()->attributes->remove('apiAccess');
    }

    $verificationLink = URL::temporarySignedRoute('verification.verify', now()->addMinutes(10), [
        'id' => $owner->id,
        'hash' => sha1($owner->email),
    ]);
    $this->get($verificationLink)->assertRedirect();
    $this->getJson(route('users.index'))->assertOk();
    expect($actors->resolve($read)?->principalId)->toBe($principalId)
        ->and($imported->refresh()->has_legacy_unverified_owner)->toBeFalse()
        ->and(app(ApiKeyAuthenticatorService::class)->authenticate(new Request, $credential['plain'])->owner_principal_id)->toBe($principalId);

    $owner->forceFill(['is_active' => false])->save();
    expect(app(PrincipalDirectoryContract::class)->isActive($principalId))->toBeFalse()
        ->and($imported->refresh()->isRevoked())->toBeTrue();
    expect(fn () => app(ApiKeyAuthenticatorService::class)->authenticate(new Request, $credential['plain']))
        ->toThrow(ApiKeyRejectedException::class);
});

it('flags an unverified key owner in the admin list and rejects new keys for that owner', function (): void {
    $administrator = User::factory()->create()->assignRole(RoleEnum::SuperAdmin->value);
    $unverified = User::factory()->unverified()->create();
    $key = ApiKey::factory()->create(['owner_id' => $unverified->id]);
    $this->actingAs($administrator);

    $this->get(route('api-keys.index'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('apiKeys.data.0.is_owner_unverified', true)
            ->where('apiKeys.data.0.owner.id', $unverified->id));
    expect($this->getJson(route('api-keys.owners'))->assertOk()->json('data.*.id'))->not->toBeEmpty()->not->toContain($unverified->id);

    $this->postJson(route('api-keys.store'), [
        'name' => 'Pending owner',
        'owner_id' => $unverified->id,
        'role_id' => $key->role_id,
        'scopes' => [ApiKeyScopeEnum::CollectionsRead->value],
        'expires_at' => now()->addDays(90)->toIso8601String(),
    ])->assertUnprocessable()->assertJsonValidationErrors(['owner_id']);
    expect(ApiKey::query()->where('name', 'Pending owner')->doesntExist())->toBeTrue();
});

/**
 * Owner with a collection ACL role (not Spatie-only unrestricted).
 *
 * @param  list<CollectionPermissionActionEnum|string>  $actions
 * @return array{user: User, role: Role}
 */
function makeAclOwner(Collection $collection, array $actions): array
{
    $role = Role::query()->create([
        'name' => 'owner-acl-'.uniqid(),
        'guard_name' => 'web',
        'is_system' => false,
        'is_assignable' => true,
    ]);
    grantRoleActions($role, $collection, $actions);

    $user = User::factory()->create(['is_active' => true]);
    $user->syncRoles([$role]);

    return ['user' => $user, 'role' => $role];
}

it('defaults owner_id to the creator when storing an API key', function (): void {
    $creator = User::factory()->create();
    $role = Role::query()->create([
        'name' => 'api-store-'.uniqid(),
        'guard_name' => 'web',
        'is_system' => false,
        'is_assignable' => true,
    ]);

    $managerRole = Role::query()->firstOrCreate([
        'name' => 'api-key-manager-'.uniqid(),
        'guard_name' => config('auth.defaults.guard', 'web'),
    ]);
    $managerRole->syncPermissions([
        PermissionEnum::CanShowApiKeys->value,
        PermissionEnum::CanManageApiKeys->value,
        PermissionEnum::CanShowCollections->value,
    ]);
    $creator->syncRoles([$managerRole, $role]);

    $this->actingAs($creator)
        ->post(route('api-keys.store'), [
            'name' => 'Partner key',
            'role_id' => $role->id,
            'scopes' => ['collections:read'],
            'expires_at' => now()->addDays(90)->toIso8601String(),
        ])
        ->assertRedirect(route('api-keys.index'));

    $key = ApiKey::query()->where('name', 'Partner key')->first();
    expect($key)->not->toBeNull()
        ->and($key->created_by)->toBe($creator->id)
        ->and($key->owner_id)->toBe($creator->id)
        ->and($key->hasOwner())->toBeTrue();
});

it('backfills owner_id from created_by, else first admin, else leaves ownerless', function (): void {
    $admin = User::factory()->create(['is_active' => true]);
    $admin->assignRole(RoleEnum::Admin->value);

    $creator = User::factory()->create(['is_active' => true]);
    // Soft-deleted creator still occupies created_by FK; backfill must skip deleted_at rows.
    $softDeletedCreator = User::factory()->create(['is_active' => true]);

    $role = Role::query()->create([
        'name' => 'backfill-role-'.uniqid(),
        'guard_name' => 'web',
        'is_system' => false,
        'is_assignable' => true,
    ]);

    $withCreator = makeApiKeyForRole($role);
    $withCreator['key']->forceFill([
        'created_by' => $creator->id,
        'owner_id' => null,
    ])->save();

    $orphanCreator = makeApiKeyForRole($role);
    $orphanCreator['key']->forceFill([
        'created_by' => $softDeletedCreator->id,
        'owner_id' => null,
    ])->save();
    $softDeletedCreator->delete();

    $noCreator = makeApiKeyForRole($role);
    $noCreator['key']->forceFill([
        'created_by' => null,
        'owner_id' => null,
    ])->save();

    $service = app(ApiKeyOwnerService::class);
    expect($service->resolveBackfillOwnerId($creator->id))->toBe($creator->id)
        ->and($service->resolveBackfillOwnerId($softDeletedCreator->id))->toBe($admin->id)
        ->and($service->resolveBackfillOwnerId(null))->toBe($admin->id);

    $updated = $service->backfillMissingOwners();
    expect($updated)->toBe(3)
        ->and($withCreator['key']->fresh()->owner_id)->toBe($creator->id)
        ->and($orphanCreator['key']->fresh()->owner_id)->toBe($admin->id)
        ->and($noCreator['key']->fresh()->owner_id)->toBe($admin->id);

    // No admin left → stay ownerless.
    $admin->syncRoles([]);
    app(EffectivePermissionResolverService::class)->forget($admin);

    $lonely = makeApiKeyForRole($role);
    $lonely['key']->forceFill([
        'created_by' => null,
        'owner_id' => null,
    ])->save();

    expect($service->firstAdminUserId())->toBeNull()
        ->and($service->backfillMissingOwners())->toBe(0)
        ->and($lonely['key']->fresh()->owner_id)->toBeNull()
        ->and($lonely['key']->fresh()->hasOwner())->toBeFalse();
});

it('backfills keys created by a deactivated user to the first active super-admin and keeps them working', function (): void {
    $inactiveSuperAdmin = User::factory()->create(['is_active' => false]);
    $inactiveSuperAdmin->assignRole(RoleEnum::SuperAdmin->value);
    $superAdmin = User::factory()->create(['is_active' => true]);
    $superAdmin->assignRole(RoleEnum::SuperAdmin->value);
    $admin = User::factory()->create(['is_active' => true]);
    $admin->assignRole(RoleEnum::Admin->value);
    $deactivatedCreator = User::factory()->create(['is_active' => false]);

    $posts = makePostsCollection();
    $item = CollectionItem::factory()->create(['collection_id' => $posts->id]);
    $auth = makeApiKeyForRole();
    grantRoleActions($auth['role'], $posts, [CollectionPermissionActionEnum::Read]);
    // 1.3.0 shape: created_by set, owner_id not yet backfilled.
    $auth['key']->forceFill([
        'created_by' => $deactivatedCreator->id,
        'owner_id' => null,
    ])->save();

    $service = app(ApiKeyOwnerService::class);

    expect($service->resolveBackfillOwnerId($deactivatedCreator->id))->toBe($superAdmin->id)
        ->and($service->backfillMissingOwners())->toBe(1)
        ->and($auth['key']->fresh()->owner_id)->toBe($superAdmin->id);

    $this->withToken($auth['plain'])
        ->getJson("/api/v1/collections/posts/items/{$item->id}")
        ->assertOk();
});

it('ownerless keys keep legacy REST behaviour', function (): void {
    $posts = makePostsCollection();
    $item = CollectionItem::factory()->create(['collection_id' => $posts->id]);
    $auth = makeApiKeyForRole();
    grantRoleActions($auth['role'], $posts, [
        CollectionPermissionActionEnum::Read,
        CollectionPermissionActionEnum::Create,
    ]);
    expect($auth['key']->owner_id)->toBeNull();

    $this->withToken($auth['plain'])
        ->getJson("/api/v1/collections/posts/items/{$item->id}")
        ->assertOk();
    $this->withToken($auth['plain'])
        ->postJson('/api/v1/collections/posts/items', ['data' => []])
        ->assertCreated();
});

it('requires owned API keys to match both the key and owner item filters', function (): void {
    $collection = makePostsCollection();
    CollectionField::factory()->for($collection)->create(['name' => 'department', 'type' => FieldTypeEnum::String]);
    CollectionField::factory()->for($collection)->create(['name' => 'status', 'type' => FieldTypeEnum::String]);
    $owner = makeAclOwner($collection, [CollectionPermissionActionEnum::Read]);
    $credential = makeApiKeyForRole();
    $credential['key']->forceFill(['owner_id' => $owner['user']->id])->save();

    $permissions = app(CollectionPermissionSyncService::class);
    $permissions->sync($credential['role'], [$collection->id => [
        'read' => true,
        'rules' => ['item_filter' => ['logic' => 'and', 'rules' => [
            ['field' => 'department', 'operator' => 'equals', 'value' => 'sales'],
        ]]],
    ]]);
    $permissions->sync($owner['role'], [$collection->id => [
        'read' => true,
        'rules' => ['item_filter' => ['logic' => 'and', 'rules' => [
            ['field' => 'status', 'operator' => 'equals', 'value' => 'published'],
        ]]],
    ]]);

    $createItem = function (string $department, string $status) use ($collection): CollectionItem {
        $item = CollectionItem::factory()->for($collection)->create();
        app(CollectionItemValuesWriterService::class)->sync($item, $collection, [
            'department' => $department,
            'status' => $status,
        ]);

        return $item;
    };

    $allowed = $createItem('sales', 'published');
    $outsideKeyFilter = $createItem('finance', 'published');
    $outsideOwnerFilter = $createItem('sales', 'draft');

    $this->withToken($credential['plain']);
    $this->getJson('/api/v1/collections/posts/items')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $allowed->id);
    $this->getJson("/api/v1/collections/posts/items/{$allowed->id}")->assertOk();
    $this->getJson("/api/v1/collections/posts/items/{$outsideKeyFilter->id}")->assertNotFound();
    $this->getJson("/api/v1/collections/posts/items/{$outsideOwnerFilter->id}")->assertNotFound();

    $unaffectedKey = ApiKey::factory()->for($owner['role'])->create(['owner_id' => $owner['user']->id]);
    $expiredKey = ApiKey::factory()->expired()->for($credential['role'])->create(['owner_id' => $owner['user']->id]);
    config(['cache.default' => 'database']);
    DB::enableQueryLog();

    $this->artisan('externa:report-api-key-upgrade')
        ->expectsOutputToContain('"keyPublicId":"'.$credential['key']->uuid.'"')
        ->expectsOutputToContain('"listingRowsLostByLocale":{"en":1')
        ->expectsOutputToContain('"detailRowsLost":1')
        ->doesntExpectOutputToContain($unaffectedKey->uuid)
        ->doesntExpectOutputToContain($expiredKey->uuid)
        ->assertSuccessful();

    expect(collect(DB::getQueryLog())->pluck('query')->filter(
        fn (string $query): bool => preg_match('/^\s*(insert|update|delete|replace)\b/i', $query) === 1,
    ))->toBeEmpty();
});

it('reports when the legacy default organisation has no eligible administrator for active ownerless keys', function (): void {
    $credential = makeApiKeyForRole();

    $this->artisan('externa:report-api-key-upgrade')
        ->expectsOutput('Default organisation: active ownerless API keys require an active verified administrator.')
        ->assertFailed();

    $administrator = User::factory()->create(['is_active' => true]);
    $administrator->assignRole(RoleEnum::Admin->value);

    $this->artisan('externa:report-api-key-upgrade')->assertSuccessful();
    expect($credential['key']->fresh()->owner_id)->toBeNull();
});

it('chooses a root covering all ownerless keys or reports the fallback and lost rows', function (bool $hasParityRoot): void {
    $collection = makePostsCollection();
    CollectionField::factory()->for($collection)->create(['name' => 'department', 'type' => FieldTypeEnum::String]);
    $credential = makeApiKeyForRole();
    grantRoleActions($credential['role'], $collection, [CollectionPermissionActionEnum::Read]);
    grantFileActions($credential['role'], [FilePermissionActionEnum::Read, FilePermissionActionEnum::ReadPrivate]);
    $oldestAdmin = makeAclOwner($collection, [CollectionPermissionActionEnum::Read]);
    $oldestAdmin['user']->assignRole(RoleEnum::Admin->value);
    grantFileActions($oldestAdmin['role'], [FilePermissionActionEnum::Read]);
    app(CollectionPermissionSyncService::class)->sync($oldestAdmin['role'], [$collection->id => [
        'read' => true,
        'rules' => ['item_filter' => ['logic' => 'and', 'rules' => [
            ['field' => 'department', 'operator' => 'equals', 'value' => 'sales'],
        ]]],
    ]]);

    $salesItem = CollectionItem::factory()->for($collection)->create();
    $financeItem = CollectionItem::factory()->for($collection)->create();
    $writer = app(CollectionItemValuesWriterService::class);
    $writer->sync($salesItem, $collection, ['department' => 'sales']);
    $writer->sync($financeItem, $collection, ['department' => 'finance']);
    $privateFile = File::factory()->private()->create();
    $publicFile = File::factory()->public()->create();

    $candidate = $oldestAdmin['user'];

    if ($hasParityRoot) {
        $youngerAdmin = makeAclOwner($collection, [CollectionPermissionActionEnum::Read]);
        $youngerAdmin['user']->assignRole(RoleEnum::Admin->value);
        grantFileActions($youngerAdmin['role'], [FilePermissionActionEnum::Read, FilePermissionActionEnum::ReadPrivate]);
        $candidate = $youngerAdmin['user'];
    }

    $report = $this->artisan('externa:report-api-key-upgrade')
        ->expectsOutput("Default organisation: proposed service root user ID {$candidate->id}.");

    if ($hasParityRoot) {
        $report->doesntExpectOutputToContain('candidateRootUserId');
    } else {
        $report->expectsOutputToContain('"candidateRootUserId":'.$candidate->id)
            ->expectsOutputToContain('"keyPublicId":"'.$credential['key']->uuid.'"')
            ->expectsOutputToContain('"collectionSlug":"posts"')
            ->expectsOutputToContain('"resource":"collection-items","rowIds":['.$financeItem->id.']')
            ->expectsOutputToContain('"resource":"files","rowIds":['.$privateFile->id.']')
            ->doesntExpectOutputToContain('"resource":"files","rowIds":['.$privateFile->id.','.$publicFile->id.']');
    }

    $report->assertSuccessful();
    $livePlan = app(ApiKeyUpgradeReportService::class)->defaultOrganisationServiceRoot();
    expect(app(ReleasedOwnerlessKeySelectorService::class)->select(Organisation::DEFAULT_ID, shouldReportLosses: true))
        ->toBe(['rootUserId' => $candidate->id, 'losses' => $livePlan->losses]);
    expect($credential['key']->fresh()->owner_id)->toBeNull();
})->with([
    'later admin covers the legacy rows' => [true],
    'fallback admin would narrow the key' => [false],
]);

it('requires action and field parity even when an ownerless key keeps every readable row', function (): void {
    $collection = makePostsCollection();
    CollectionField::factory()->for($collection)->create(['name' => 'title', 'type' => FieldTypeEnum::String]);
    CollectionField::factory()->for($collection)->create(['name' => 'notes', 'type' => FieldTypeEnum::String]);
    $credential = makeApiKeyForRole();
    grantRoleActions($credential['role'], $collection, CollectionPermissionActionEnum::cases());
    grantFileActions($credential['role'], [FilePermissionActionEnum::Create, FilePermissionActionEnum::Update, FilePermissionActionEnum::Delete]);
    $reader = makeAclOwner($collection, [CollectionPermissionActionEnum::Read]);
    $reader['user']->assignRole(RoleEnum::Admin->value);
    app(CollectionPermissionSyncService::class)->sync($reader['role'], [$collection->id => [
        'read' => true, 'rules' => ['fields' => ['title' => ['read' => true]]],
    ]]);
    $item = CollectionItem::factory()->for($collection)->create();
    app(CollectionItemValuesWriterService::class)->sync($item, $collection, ['title' => 'Overview', 'notes' => 'Release notes']);

    $this->artisan('externa:report-api-key-upgrade')
        ->expectsOutput("Default organisation: proposed service root user ID {$reader['user']->id}.")
        ->expectsOutputToContain('"action":"read","fields":["notes"]')
        ->expectsOutputToContain('"action":"create","actionLost":true')
        ->expectsOutputToContain('"action":"update","actionLost":true')
        ->expectsOutputToContain('"action":"delete","actionLost":true')
        ->expectsOutputToContain('"operation":"checkWriteAction","keyPublicId":"'.$credential['key']->uuid.'","collectionSlug":"posts","action":"delete"')
        ->expectsOutputToContain('"resource":"files","rowIds":[],"action":"create","actionLost":true')
        ->expectsOutputToContain('"resource":"files","rowIds":[],"action":"update","actionLost":true')
        ->expectsOutputToContain('"resource":"files","rowIds":[],"action":"delete","actionLost":true')
        ->assertSuccessful();

    $livePlan = app(ApiKeyUpgradeReportService::class)->defaultOrganisationServiceRoot();
    expect(app(ReleasedOwnerlessKeySelectorService::class)->select(Organisation::DEFAULT_ID, shouldReportLosses: true))
        ->toBe(['rootUserId' => $reader['user']->id, 'losses' => $livePlan->losses]);

    $later = makeAclOwner($collection, CollectionPermissionActionEnum::cases());
    $later['user']->assignRole(RoleEnum::Admin->value);
    grantFileActions($later['role'], [FilePermissionActionEnum::Create, FilePermissionActionEnum::Update, FilePermissionActionEnum::Delete]);
    $this->artisan('externa:report-api-key-upgrade')
        ->expectsOutput("Default organisation: proposed service root user ID {$later['user']->id}.")
        ->doesntExpectOutputToContain('candidateRootUserId')
        ->assertSuccessful();
});

it('treats a Spatie-only administrator with unrestricted collection read as a parity root', function (): void {
    $collection = makePostsCollection();
    $credential = makeApiKeyForRole();
    $credential['key']->update(['scopes' => [ApiKeyScopeEnum::CollectionsRead->value]]);
    grantRoleActions($credential['role'], $collection, [CollectionPermissionActionEnum::Read]);
    CollectionItem::factory()->for($collection)->create();
    $administrator = User::factory()->create()->assignRole(RoleEnum::Admin->value);

    $this->artisan('externa:report-api-key-upgrade')
        ->expectsOutput("Default organisation: proposed service root user ID {$administrator->id}.")
        ->doesntExpectOutputToContain('candidateRootUserId')
        ->assertSuccessful();
});

it('combines repeated field conditions in role filters consistently', function (): void {
    $collection = makePostsCollection();
    CollectionField::factory()->for($collection)->create(['name' => 'department', 'type' => FieldTypeEnum::String]);
    $credential = makeApiKeyForRole();
    app(CollectionPermissionSyncService::class)->sync($credential['role'], [$collection->id => [
        'read' => true,
        'rules' => ['item_filter' => ['logic' => 'and', 'rules' => [
            ['field' => 'department', 'operator' => 'not_equals', 'value' => 'sales'],
            ['field' => 'department', 'operator' => 'not_equals', 'value' => 'finance'],
        ]]],
    ]]);

    $salesItem = CollectionItem::factory()->for($collection)->create();
    $supportItem = CollectionItem::factory()->for($collection)->create();
    $writer = app(CollectionItemValuesWriterService::class);
    $writer->sync($salesItem, $collection, ['department' => 'sales']);
    $writer->sync($supportItem, $collection, ['department' => 'support']);

    $this->withToken($credential['plain'])->getJson('/api/v1/collections/posts/items')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $supportItem->id);

    $this->artisan('externa:report-api-key-upgrade')
        ->expectsOutputToContain('"keyPublicId":"'.$credential['key']->uuid.'"')
        ->expectsOutputToContain('"listingRowIdsLostByLocale":{"en":['.$salesItem->id.']')
        ->assertFailed();
});

it('reports affected rows for a localized role condition by request locale', function (string $operator, string $reportField, string $firstLocale): void {
    app(SettingsRepositoryService::class)->setMany(SettingsRepositoryService::SCOPE_PROJECT, 'project', [
        'content_locales' => ['en', 'it'],
        'default_content_locale' => 'en',
        'fallback_content_locales' => ['en'],
    ]);
    app(ProjectSettingsService::class)->forgetRawCache();

    $collection = makePostsCollection();
    CollectionField::factory()->for($collection)->create(['name' => 'status', 'type' => FieldTypeEnum::String, 'translatable' => true]);
    $credential = makeApiKeyForRole();
    app(CollectionPermissionSyncService::class)->sync($credential['role'], [$collection->id => [
        'read' => true,
        'rules' => ['item_filter' => ['logic' => 'and', 'rules' => [
            ['field' => 'status', 'operator' => $operator, 'value' => 'ready'],
        ]]],
    ]]);
    $item = CollectionItem::factory()->for($collection)->create();
    app(CollectionItemValuesWriterService::class)->sync($item, $collection, [
        'status' => ['en' => 'ready', 'it' => 'draft'],
    ]);

    $this->artisan('externa:report-api-key-upgrade')
        ->expectsOutputToContain('"keyPublicId":"'.$credential['key']->uuid.'"')
        ->expectsOutputToContain('"'.$reportField.'":{"'.$firstLocale.'":['.$item->id.']')
        ->assertFailed();
})->with([
    'equals' => ['equals', 'detailRowIdsLostByLocale', 'en'],
    'not equals' => ['not_equals', 'listingRowIdsLostByLocale', 'it'],
]);

it('owned key cannot exceed owner collection ACL on REST and GraphQL', function (): void {
    $posts = makePostsCollection();
    $pages = Collection::query()->create([
        'name' => 'Pages',
        'slug' => 'pages',
        'is_singleton' => false,
        'sort_order' => 2,
    ]);
    $postItem = CollectionItem::factory()->create(['collection_id' => $posts->id]);
    $pageItem = CollectionItem::factory()->create(['collection_id' => $pages->id]);

    $owner = makeAclOwner($posts, [CollectionPermissionActionEnum::Read]);

    $auth = makeApiKeyForRole();
    grantRoleActions($auth['role'], $posts, [CollectionPermissionActionEnum::Read]);
    grantRoleActions($auth['role'], $pages, [CollectionPermissionActionEnum::Read]);
    $auth['key']->forceFill(['owner_id' => $owner['user']->id])->save();

    $asKey = fn () => $this->withToken($auth['plain']);

    $asKey()->getJson("/api/v1/collections/posts/items/{$postItem->id}")->assertOk();
    $asKey()->getJson("/api/v1/collections/pages/items/{$pageItem->id}")->assertForbidden();
    $asKey()->getJson('/api/v1/collections')
        ->assertOk()
        ->assertJsonFragment(['slug' => 'posts'])
        ->assertJsonMissing(['slug' => 'pages']);

    $gqlOk = $asKey()->postJson('/api/graphql', [
        'query' => 'query { item(collection: "posts", id: "'.$postItem->id.'") { id } }',
    ]);
    $gqlOk->assertOk();
    expect($gqlOk->json('data.item.id'))->not->toBeNull();

    $gqlDenied = $asKey()->postJson('/api/graphql', [
        'query' => 'query { item(collection: "pages", id: "'.$pageItem->id.'") { id } }',
    ]);
    expect(in_array($gqlDenied->status(), [200, 403], true))->toBeTrue();
    if ($gqlDenied->status() === 200) {
        expect($gqlDenied->json('errors'))->not->toBeEmpty();
    }
});

it('owner role downgrade narrows key access on the next request', function (): void {
    $posts = makePostsCollection();
    $pages = Collection::query()->create([
        'name' => 'Pages',
        'slug' => 'pages-down',
        'is_singleton' => false,
        'sort_order' => 2,
    ]);
    $pageItem = CollectionItem::factory()->create(['collection_id' => $pages->id]);

    $wideOwnerRole = Role::query()->create([
        'name' => 'owner-wide-'.uniqid(),
        'guard_name' => 'web',
        'is_system' => false,
        'is_assignable' => true,
    ]);
    grantRoleActions($wideOwnerRole, $posts, [CollectionPermissionActionEnum::Read]);
    grantRoleActions($wideOwnerRole, $pages, [CollectionPermissionActionEnum::Read]);

    $narrowOwnerRole = Role::query()->create([
        'name' => 'owner-narrow-'.uniqid(),
        'guard_name' => 'web',
        'is_system' => false,
        'is_assignable' => true,
    ]);
    grantRoleActions($narrowOwnerRole, $posts, [CollectionPermissionActionEnum::Read]);

    $owner = User::factory()->create(['is_active' => true]);
    $owner->syncRoles([$wideOwnerRole]);

    $auth = makeApiKeyForRole();
    grantRoleActions($auth['role'], $posts, [CollectionPermissionActionEnum::Read]);
    grantRoleActions($auth['role'], $pages, [CollectionPermissionActionEnum::Read]);
    $auth['key']->forceFill(['owner_id' => $owner->id])->save();

    $this->withToken($auth['plain'])
        ->getJson("/api/v1/collections/{$pages->slug}/items/{$pageItem->id}")
        ->assertOk();

    $owner->syncRoles([$narrowOwnerRole]);
    app(EffectivePermissionResolverService::class)->forget($owner);
    app(CollectionPermissionGuardService::class)->forget($wideOwnerRole->id);
    app(CollectionPermissionGuardService::class)->forget($narrowOwnerRole->id);

    $this->withToken($auth['plain'])
        ->getJson("/api/v1/collections/{$pages->slug}/items/{$pageItem->id}")
        ->assertForbidden();
});

it('revokes owned keys when owner is deactivated, soft-deleted, or force-deleted', function (): void {
    $role = Role::query()->create([
        'name' => 'revoke-role-'.uniqid(),
        'guard_name' => 'web',
        'is_system' => false,
        'is_assignable' => true,
    ]);

    $deactivated = User::factory()->create(['is_active' => true]);
    $soft = User::factory()->create(['is_active' => true]);
    $force = User::factory()->create(['is_active' => true]);

    $keyDeactivated = makeApiKeyForRole($role)['key'];
    $keySoft = makeApiKeyForRole($role)['key'];
    $keyForce = makeApiKeyForRole($role)['key'];

    $keyDeactivated->forceFill(['owner_id' => $deactivated->id])->save();
    $keySoft->forceFill(['owner_id' => $soft->id])->save();
    $keyForce->forceFill(['owner_id' => $force->id])->save();

    Activity::query()->delete();

    $deactivated->update(['is_active' => false]);
    expect($keyDeactivated->fresh()->revoked_at)->not->toBeNull();
    expect(
        Activity::query()
            ->where('event', 'api_key_revoked')
            ->where('subject_id', $keyDeactivated->id)
            ->where('properties->reason', 'deactivated')
            ->exists()
    )->toBeTrue();

    $soft->delete();
    expect($keySoft->fresh()->revoked_at)->not->toBeNull();
    expect(
        Activity::query()
            ->where('event', 'api_key_revoked')
            ->where('subject_id', $keySoft->id)
            ->where('properties->reason', 'deleted')
            ->exists()
    )->toBeTrue();

    $force->forceDelete();
    expect($keyForce->fresh()->revoked_at)->not->toBeNull();
    expect(
        Activity::query()
            ->where('event', 'api_key_revoked')
            ->where('subject_id', $keyForce->id)
            ->where('properties->reason', 'deleted')
            ->exists()
    )->toBeTrue();
});

it('rejects requests when owned key owner is inactive even if not yet revoked', function (): void {
    $posts = makePostsCollection();
    $item = CollectionItem::factory()->create(['collection_id' => $posts->id]);
    $owner = User::factory()->create(['is_active' => true]);
    $auth = makeApiKeyForRole();
    grantRoleActions($auth['role'], $posts, [CollectionPermissionActionEnum::Read]);
    $auth['key']->forceFill(['owner_id' => $owner->id])->save();

    // Bypass lifecycle hook path: set inactive without firing revoke (direct DB).
    User::query()->whereKey($owner->id)->update(['is_active' => false]);

    $this->withToken($auth['plain'])
        ->getJson("/api/v1/collections/posts/items/{$item->id}")
        ->assertUnauthorized();
});

it('partitions response cache factors by owner_id', function (): void {
    $ownerA = User::factory()->create();
    $ownerB = User::factory()->create();
    $role = Role::query()->create([
        'name' => 'cache-role-'.uniqid(),
        'guard_name' => 'web',
        'is_system' => false,
        'is_assignable' => true,
    ]);

    $secretA = ApiKey::generateSecret();
    $keyA = ApiKey::query()->create([
        'name' => 'A',
        'key_prefix' => $secretA['prefix'],
        'key_hash' => $secretA['hash'],
        'role_id' => $role->id,
        'owner_id' => $ownerA->id,
    ]);

    $secretB = ApiKey::generateSecret();
    $keyB = ApiKey::query()->create([
        'name' => 'B',
        'key_prefix' => $secretB['prefix'],
        'key_hash' => $secretB['hash'],
        'role_id' => $role->id,
        'owner_id' => $ownerB->id,
    ]);

    $secretLegacy = ApiKey::generateSecret();
    $keyLegacy = ApiKey::query()->create([
        'name' => 'Legacy',
        'key_prefix' => $secretLegacy['prefix'],
        'key_hash' => $secretLegacy['hash'],
        'role_id' => $role->id,
        'owner_id' => null,
    ]);

    $factorsA = (new ApiAccessData('api_key', $role, $keyA))->responseCacheScopeFactors();
    $factorsB = (new ApiAccessData('api_key', $role, $keyB))->responseCacheScopeFactors();
    $factorsLegacy = (new ApiAccessData('api_key', $role, $keyLegacy))->responseCacheScopeFactors();

    expect($factorsA['api_key_scopes']['owner_id'])->toBe($ownerA->id)
        ->and($factorsB['api_key_scopes']['owner_id'])->toBe($ownerB->id)
        ->and($factorsLegacy['api_key_scopes']['owner_id'])->toBeNull()
        ->and($factorsA)->not->toBe($factorsB);
});
