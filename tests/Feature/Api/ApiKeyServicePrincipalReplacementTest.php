<?php

declare(strict_types=1);

use App\Actions\ApiKeys\ImportOwnerlessApiKeysAction;
use App\Actions\ApiKeys\ReplaceApiKeyServicePrincipalAction;
use App\Data\Api\ApiAccessData;
use App\Enums\ApiKeyScopeEnum;
use App\Enums\CollectionPermissionActionEnum;
use App\Enums\RoleEnum;
use App\Models\ApiKey;
use App\Models\Collection;
use App\Models\CollectionItem;
use App\Models\CollectionPermission;
use App\Models\Organisation;
use App\Models\Role;
use App\Models\User;
use App\Services\Api\ApiKeyAuthenticatorService;
use App\Services\Authorization\ExternaResourceRegistryService;
use App\Services\Authorization\ResourceGrantImportContextService;
use Database\Migrations\Support\ReleasedOwnerlessKeyImportAction;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Qiick\Access\Contracts\PrincipalDirectoryContract;
use Qiick\Access\Data\PerimeterRequestData;
use Qiick\Access\Data\ResourceGrantData;
use Qiick\Access\Data\ResourceScopeData;
use Qiick\Access\Enums\GrantEffectEnum;
use Qiick\Access\Enums\GrantSubjectEnum;
use Qiick\Access\Principals\Principal;
use Qiick\Access\Resources\PerimeterEvaluatorService;
use Qiick\Access\Resources\WriteResourceGrantAction;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
});

it('confirms the row-loss report and replaces an immutable service principal without changing its credential', function (): void {
    $previousRoot = User::factory()->create()->assignRole(RoleEnum::SuperAdmin->value);
    $newRoot = User::factory()->create()->assignRole(RoleEnum::Admin->value);
    $directory = app(PrincipalDirectoryContract::class);
    $newRootPrincipal = $directory->forMember($newRoot, Organisation::DEFAULT_ID);
    $secret = ApiKey::generateSecret();
    $collection = Collection::factory()->create();
    $item = CollectionItem::factory()->for($collection)->create();
    $retainedCollection = Collection::factory()->create();
    $retainedItem = CollectionItem::factory()->for($retainedCollection)->create();
    $key = ApiKey::factory()->readOnly()->withSecret($secret)->create([
        'organisation_id' => Organisation::DEFAULT_ID,
        'collection_slugs' => [$collection->slug, $retainedCollection->slug],
    ]);
    CollectionPermission::query()->create([
        'role_id' => $key->role_id,
        'collection_id' => $collection->id,
        'action' => CollectionPermissionActionEnum::Read->value,
        'allowed' => true,
    ]);
    CollectionPermission::query()->create([
        'role_id' => $key->role_id,
        'collection_id' => $retainedCollection->id,
        'action' => CollectionPermissionActionEnum::Read->value,
        'allowed' => true,
    ]);
    $adminRole = Role::findByName(RoleEnum::Admin->value);
    CollectionPermission::query()->create([
        'role_id' => $adminRole->id,
        'collection_id' => $retainedCollection->id,
        'action' => CollectionPermissionActionEnum::Read->value,
        'allowed' => true,
    ]);

    $writeGrants = app(WriteResourceGrantAction::class);
    app(ResourceGrantImportContextService::class)->run(Organisation::DEFAULT_ID, function () use ($writeGrants, $key, $adminRole, $retainedCollection): void {
        foreach ([ExternaResourceRegistryService::SERVICE_KEY_AUDIENCE, ExternaResourceRegistryService::SUPER_ADMIN_AUDIENCE] as $audience) {
            $writeGrants->create(new ResourceGrantData(
                GrantSubjectEnum::Audience, $audience, Organisation::DEFAULT_ID, ExternaResourceRegistryService::ITEMS,
                new ResourceScopeData('boundary'), 'read', GrantEffectEnum::Allow,
            ), isProvisioning: true);
        }

        $writeGrants->create(new ResourceGrantData(
            GrantSubjectEnum::Role, $key->role->public_id, Organisation::DEFAULT_ID, ExternaResourceRegistryService::ITEMS,
            new ResourceScopeData('boundary'), 'read', GrantEffectEnum::Allow,
        ), isProvisioning: true);
        $writeGrants->create(new ResourceGrantData(
            GrantSubjectEnum::Role, $adminRole->public_id, Organisation::DEFAULT_ID, ExternaResourceRegistryService::ITEMS,
            new ResourceScopeData('collection', $retainedCollection->public_id), 'read', GrantEffectEnum::Allow,
        ), isProvisioning: true);
    });
    expect(app(ImportOwnerlessApiKeysAction::class)->execute())->toBe(1);
    $key->refresh();
    $original = $key->ownerPrincipal()->firstOrFail();
    $ceiling = $key->ceilingPrincipal()->firstOrFail();
    $visibleRows = function () use ($secret, $item, $retainedItem): array {
        $credential = app(ApiKeyAuthenticatorService::class)->findByToken($secret['plain'], '127.0.0.1');
        request()->attributes->set('apiAccess', new ApiAccessData('api_key', $credential->role, $credential));

        try {
            return app(PerimeterEvaluatorService::class)->allowsMany(
                new PerimeterRequestData(ExternaResourceRegistryService::ITEMS, 'read', Organisation::DEFAULT_ID, new ResourceScopeData('boundary')),
                [$item->id, $retainedItem->id],
            );
        } finally {
            request()->attributes->remove('apiAccess');
        }
    };
    expect($visibleRows())->toEqualCanonicalizing([$item->id, $retainedItem->id]);

    $action = app(ReplaceApiKeyServicePrincipalAction::class);
    DB::enableQueryLog();
    $firstPreview = $action->execute($previousRoot, $original->id, $newRoot->id);
    $previewQueries = array_column(DB::getQueryLog(), 'query');
    DB::disableQueryLog();
    expect(implode("\n", $previewQueries))->not->toContain('access_locks', 'for update');
    $secondPreview = $action->execute($previousRoot, $original->id, $newRoot->id);
    expect($firstPreview->impact->losses)->toBe([
        ['keyPublicId' => $key->uuid, 'collectionSlug' => $collection->slug, 'resource' => 'collection-items', 'rowIds' => [$item->id], 'action' => 'read', 'actionLost' => true],
    ]);
    expect($firstPreview->confirmation)->toBe($secondPreview->confirmation);
    expect($key->fresh()->owner_principal_id)->toBe($original->id);
    expect(fn () => $action->execute($previousRoot, $original->id, $newRoot->id, str_repeat('0', 64)))
        ->toThrow(HttpException::class, 'The replacement impact changed.');

    DB::table('api_keys')->where('id', $key->id)->update(['last_used_at' => now()]);
    expect(fn () => $action->execute($previousRoot, $original->id, $newRoot->id, $firstPreview->confirmation))
        ->toThrow(HttpException::class, 'The replacement impact changed.');
    $firstPreview = $action->execute($previousRoot, $original->id, $newRoot->id);
    $secondPreview = $action->execute($previousRoot, $original->id, $newRoot->id);

    $change = $action->execute($previousRoot, $original->id, $newRoot->id, $firstPreview->confirmation);
    $replacement = Principal::query()->findOrFail($change->replacementPrincipalId);
    $updatedKey = app(ApiKeyAuthenticatorService::class)->findByToken($secret['plain'], '127.0.0.1');
    $newCeiling = $updatedKey->ceilingPrincipal()->firstOrFail();

    expect($updatedKey->id)->toBe($key->id)
        ->and($updatedKey->key_hash)->toBe($key->key_hash)
        ->and($updatedKey->key_prefix)->toBe($key->key_prefix)
        ->and($updatedKey->collection_slugs)->toBe($key->collection_slugs)
        ->and($updatedKey->grantedScopes())->toBe($key->grantedScopes())
        ->and($updatedKey->ceiling_principal_id)->not->toBe($ceiling->id)
        ->and($newCeiling->owner_principal_id)->toBe($newRootPrincipal->id)
        ->and($updatedKey->owner_principal_id)->toBe($replacement->id)
        ->and($updatedKey->ceiling_version)->toBe(2)
        ->and($replacement->owner_principal_id)->toBe($newRootPrincipal->id)
        ->and($replacement->user_id)->toBeNull()
        ->and($directory->isActive($original->id))->toBeFalse()
        ->and($directory->isActive($ceiling->id))->toBeFalse();

    $readCeiling = fn (Principal $profile): array => DB::table('resource_grants')->where('principal_id', $profile->id)
        ->orderBy('source_slot')->get(['resource_type', 'action_key', 'scope_kind', 'scope_public_id', 'predicate_digest', 'starts_at', 'expires_at'])->toArray();
    expect($readCeiling($newCeiling))->toEqual($readCeiling($ceiling));
    expect(DB::table('resource_grants')->where('principal_id', $ceiling->id)->whereNull('revoked_at')->doesntExist())->toBeTrue();
    expect($visibleRows())->toEqualCanonicalizing([$retainedItem->id]);

    expect(fn () => $action->execute($previousRoot, $original->id, $newRoot->id, $secondPreview->confirmation))
        ->toThrow(HttpException::class, 'This service principal was already replaced or deactivated.');

    $audit = DB::table('activity_log')->where('event', 'api_key_service_principal_replaced')->sole();
    $details = json_decode($audit->properties, true, flags: JSON_THROW_ON_ERROR);
    expect($details)->toMatchArray(['previous_principal_id' => $original->id, 'replacement_principal_id' => $replacement->id]);
    expect($details['keys'])->toBe([['key_public_id' => $key->uuid, 'previous_ceiling_id' => $ceiling->id, 'replacement_ceiling_id' => $newCeiling->id]]);
});

it('refuses a root with wider authority and retains the live principal and key ceiling', function (): void {
    $previousRoot = User::factory()->create()->assignRole(RoleEnum::Admin->value);
    $newRoot = User::factory()->create()->assignRole(RoleEnum::SuperAdmin->value);
    $administrator = User::factory()->create()->assignRole(RoleEnum::SuperAdmin->value);
    $directory = app(PrincipalDirectoryContract::class);
    $rootPrincipal = $directory->forMember($previousRoot, Organisation::DEFAULT_ID);
    $directory->forMember($newRoot, Organisation::DEFAULT_ID);
    $original = $directory->createService('service', Organisation::DEFAULT_ID, 'Imported credentials', $rootPrincipal, metadata: [
        'provenance' => ReplaceApiKeyServicePrincipalAction::PROVENANCE,
    ]);
    $ceiling = $directory->createService('ceiling', Organisation::DEFAULT_ID, 'Limited collections');
    $key = ApiKey::factory()->create([
        'organisation_id' => Organisation::DEFAULT_ID,
        'owner_principal_id' => $original->id,
        'ceiling_principal_id' => $ceiling->id,
    ]);

    expect(fn () => app(ReplaceApiKeyServicePrincipalAction::class)->execute($administrator, $original->id, $newRoot->id))
        ->toThrow(HttpException::class, 'could widen a key’s access');

    expect($key->fresh()->owner_principal_id)->toBe($original->id)
        ->and($key->fresh()->ceiling_principal_id)->toBe($ceiling->id)
        ->and($directory->isActive($original->id))->toBeTrue()
        ->and(DB::table('activity_log')->where('event', 'api_key_service_principal_replaced')->doesntExist())->toBeTrue();
});

it('rejects a confirmed replacement when a stored grant fails integrity verification', function (): void {
    $previousRoot = User::factory()->create()->assignRole(RoleEnum::SuperAdmin->value);
    $newRoot = User::factory()->create()->assignRole(RoleEnum::Admin->value);
    $directory = app(PrincipalDirectoryContract::class);
    $directory->forMember($newRoot, Organisation::DEFAULT_ID);
    $key = ApiKey::factory()->withScopes(ApiKeyScopeEnum::FilesRead)->create(['organisation_id' => Organisation::DEFAULT_ID]);
    expect(app(ImportOwnerlessApiKeysAction::class)->execute())->toBe(1);
    $key->refresh();
    $original = $key->ownerPrincipal()->firstOrFail();
    $ceiling = $key->ceilingPrincipal()->firstOrFail();

    $grant = DB::table('resource_grants')->where('principal_id', $ceiling->id)->first();
    DB::table('resource_grants')->where('id', $grant->id)->update(['predicate_digest' => str_repeat('0', 64)]);

    $action = app(ReplaceApiKeyServicePrincipalAction::class);
    $preview = $action->execute($previousRoot, $original->id, $newRoot->id);

    expect(fn () => $action->execute($previousRoot, $original->id, $newRoot->id, $preview->confirmation))
        ->toThrow(HttpException::class, 'The key ceiling terms no longer match their grant.');
    expect($key->fresh()->owner_principal_id)->toBe($original->id)
        ->and($key->fresh()->ceiling_principal_id)->toBe($ceiling->id)
        ->and($directory->isActive($original->id))->toBeTrue()
        ->and($directory->isActive($ceiling->id))->toBeTrue()
        ->and(DB::table('activity_log')->where('event', 'api_key_service_principal_replaced')->doesntExist())->toBeTrue();
});

it('imports each active ownerless key once with its own scope and role ceiling', function (string $importAction): void {
    $root = User::factory()->create()->assignRole(RoleEnum::SuperAdmin->value);
    $secret = ApiKey::generateSecret();
    $restrictedCollection = Collection::factory()->create();
    $otherCollection = Collection::factory()->create();
    $key = ApiKey::factory()->withSecret($secret)->withScopes(ApiKeyScopeEnum::CollectionsRead)->create([
        'organisation_id' => Organisation::DEFAULT_ID,
        'collection_slugs' => [$restrictedCollection->slug],
    ]);
    $otherKey = ApiKey::factory()->withScopes(ApiKeyScopeEnum::FilesRead)->create(['organisation_id' => Organisation::DEFAULT_ID]);
    $expired = ApiKey::factory()->expired()->create(['organisation_id' => Organisation::DEFAULT_ID]);
    $revoked = ApiKey::factory()->revoked()->create(['organisation_id' => Organisation::DEFAULT_ID]);

    $import = app($importAction);
    expect($import->execute())->toBe(2)
        ->and($import->execute())->toBe(0);

    $updatedKey = app(ApiKeyAuthenticatorService::class)->findByToken($secret['plain'], '127.0.0.1');
    $otherKey->refresh();
    $principal = $updatedKey->ownerPrincipal()->firstOrFail();
    expect($updatedKey->id)->toBe($key->id)
        ->and($updatedKey->owner_id)->toBeNull()
        ->and($updatedKey->owner_principal_id)->toBe($otherKey->owner_principal_id)
        ->and($updatedKey->ceiling_principal_id)->not->toBe($otherKey->ceiling_principal_id)
        ->and($principal->user_id)->toBeNull()
        ->and($principal->owner()->firstOrFail()->user_id)->toBe($root->id)
        ->and($expired->fresh()->owner_principal_id)->toBeNull()
        ->and($revoked->fresh()->owner_principal_id)->toBeNull();

    $collectionGrants = DB::table('resource_grants')->where('principal_id', $updatedKey->ceiling_principal_id)->get();
    expect($collectionGrants->pluck('resource_type')->sort()->values()->all())->toBe(['collection-item-fields', 'collection-items', 'collections'])
        ->and($collectionGrants->pluck('action_key')->unique()->all())->toBe(['read'])
        ->and($collectionGrants->pluck('scope_kind')->unique()->all())->toBe(['boundary']);
    $collectionTerms = DB::table('resource_grant_terms')->whereIn('grant_id', $collectionGrants->pluck('id'));
    expect((clone $collectionTerms)->where('constraint_name', 'collection-slug')->pluck('value_text')->unique()->all())->toBe([$restrictedCollection->slug])
        ->not->toContain($otherCollection->slug);
    expect($collectionTerms->where('constraint_name', 'access.role-binding')->pluck('value_uuid')->unique()->all())
        ->toBe([$key->role()->firstOrFail()->public_id]);
    expect(DB::table('resource_grants')->where('principal_id', $otherKey->ceiling_principal_id)->orderBy('action_key')->pluck('action_key')->all())
        ->toBe(['content', 'read', 'transform']);
    expect(DB::table('activity_log')->where('event', 'api_key_service_owner_imported')->count())->toBe(2);
})->with([ImportOwnerlessApiKeysAction::class, ReleasedOwnerlessKeyImportAction::class]);

it('stops the ownerless import before changing credentials if the organisation has no eligible administrator', function (string $importAction): void {
    $key = ApiKey::factory()->create(['organisation_id' => Organisation::DEFAULT_ID]);

    $previousGrants = DB::table('resource_grants')->get()->all();

    expect(fn () => app($importAction)->execute())
        ->toThrow(RuntimeException::class, 'Organisation '.Organisation::DEFAULT_ID.': active ownerless API keys require an active verified administrator.');
    expect($key->fresh()->owner_principal_id)->toBeNull()
        ->and(Principal::query()->where('type', 'service')->doesntExist())->toBeTrue()
        ->and(DB::table('resource_grants')->get()->all())->toEqual($previousGrants);
})->with([ImportOwnerlessApiKeysAction::class, ReleasedOwnerlessKeyImportAction::class]);

it('resumes after a committed key without selecting a new root or repeating its audit entry', function (string $importAction): void {
    $root = User::factory()->create()->assignRole(RoleEnum::Admin->value);
    [$first, $second] = ApiKey::factory()->count(2)->withScopes(ApiKeyScopeEnum::FilesRead)->create()->values()->all();
    $auditWrites = 0;
    DB::listen(static function (QueryExecuted $query) use (&$auditWrites): void {
        if (in_array('api_key_service_owner_imported', $query->bindings, true) && ++$auditWrites === 2) {
            throw new RuntimeException('Interrupted on the second key.');
        }
    });

    $import = app($importAction);
    expect(fn () => $import->execute())->toThrow(RuntimeException::class, 'Interrupted on the second key.');
    $first->refresh();
    $service = $first->ownerPrincipal()->firstOrFail();
    $firstCeiling = $first->ceiling_principal_id;
    expect($service->owner()->firstOrFail()->user_id)->toBe($root->id)
        ->and($second->fresh()->owner_principal_id)->toBeNull()
        ->and(DB::table('activity_log')->where('event', 'api_key_service_owner_imported')->count())->toBe(1);

    User::factory()->create(['created_at' => now()->subYear()])->assignRole(RoleEnum::SuperAdmin->value);
    $this->artisan('externa:report-api-key-upgrade')
        ->expectsOutput("Default organisation: proposed service root user ID {$root->id}.")
        ->assertSuccessful();
    expect($import->execute())->toBe(1)
        ->and($import->execute())->toBe(0)
        ->and($first->fresh()->ceiling_principal_id)->toBe($firstCeiling)
        ->and($second->fresh()->owner_principal_id)->toBe($service->id)
        ->and(DB::table('activity_log')->where('event', 'api_key_service_owner_imported')->count())->toBe(2);
})->with([ImportOwnerlessApiKeysAction::class, ReleasedOwnerlessKeyImportAction::class]);
