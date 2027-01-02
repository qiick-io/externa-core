<?php

declare(strict_types=1);

namespace App\Services\Api;

use App\Enums\CollectionPermissionActionEnum;
use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Models\ApiKey;
use App\Models\Collection;
use App\Models\CollectionPermission;
use App\Models\Organisation;
use App\Models\User;
use App\Services\Authorization\EffectivePermissionResolverService;
use App\Services\Authorization\OrganisationScopeService;
use Illuminate\Database\Eloquent\Collection as ModelCollection;
use Illuminate\Support\Facades\Schema;

/** Finds the key-role permissions that depended on the released Spatie-only owner fallback. */
final readonly class LegacyApiKeyCollectionGrantsService
{
    public function __construct(private EffectivePermissionResolverService $permissions) {}

    /** @return ModelCollection<int, CollectionPermission> */
    public function forKey(ApiKey $key): ModelCollection
    {
        $owner = $key->owner;

        if (! $key->isActive() || $key->getRawOriginal('oauth_client_id') !== null || ! $owner instanceof User || ! $owner->is_active
            || $key->role === null || $key->role->name === RoleEnum::SuperAdmin->value
            || $this->permissions->isSuperAdmin($owner)
            || ! $this->permissions->hasPermission($owner, PermissionEnum::CanShowCollections->value)) {
            return new ModelCollection;
        }

        $organisation = $key->getRawOriginal('organisation_id') ?? Organisation::DEFAULT_ID;
        // The upgrade report runs before the migrations, when only the default organisation exists.
        $ownerOrganisation = Schema::hasTable('organisation_user')
            ? app(OrganisationScopeService::class)->organisation($owner)
            : Organisation::DEFAULT_ID;
        if ($organisation !== $ownerOrganisation
            || $organisation !== ($key->role->getRawOriginal('organisation_id') ?? Organisation::DEFAULT_ID)) {
            return new ModelCollection;
        }

        // Any positive collection ACL put the owner on the explicit role path in 1.5.5.
        if (CollectionPermission::query()->whereIn('role_id', $this->permissions->effectiveRoleIds($owner))
            ->where('allowed', true)->exists()) {
            return new ModelCollection;
        }

        $canEdit = $this->permissions->hasPermission($owner, PermissionEnum::CanEditCollections->value);

        // Bounded: the unique (role_id, collection_id, action) index allows one grant per collection and
        // action, and collection creation stops at CollectionSchemaLimitService::COLLECTIONS_PER_INSTALLATION.
        return CollectionPermission::query()->where('role_id', $key->role_id)->where('allowed', true)
            ->with('collection')->orderBy('id')->get()->filter(function (CollectionPermission $permission) use ($key, $organisation, $canEdit): bool {
                $collection = $permission->collection;
                $action = $permission->getAttribute('action');

                return $action instanceof CollectionPermissionActionEnum
                    && $collection instanceof Collection
                    && $collection->isActive()
                    && ($collection->getRawOriginal('organisation_id') ?? Organisation::DEFAULT_ID) === $organisation
                    && ($action === CollectionPermissionActionEnum::Read || $canEdit)
                    && $key->allowsCollectionAction($action)
                    && $key->allowsCollectionSlug($collection->slug);
            })->values();
    }
}
