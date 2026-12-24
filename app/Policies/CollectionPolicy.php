<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\CollectionPermissionActionEnum;
use App\Models\Collection;
use App\Models\CollectionItem;
use App\Models\User;
use App\Services\Api\CollectionPermissionEnforcerService;
use App\Services\Authorization\PolicyRequestResolverService;
use Illuminate\Auth\Access\Response;
use Illuminate\Support\Facades\Gate;

/**
 * Collection-level actions, on the items and on the definition: role ACL (collection_permissions) for admin users, and role
 * ACL ∩ API key scopes ∩ owner ceiling for API actors.
 *
 * The rules stay in {@see CollectionPermissionEnforcerService}; super-admins are granted there.
 * Field ACL and item_filter query scoping are not abilities and stay in the enforcer too.
 */
final class CollectionPolicy
{
    public function __construct(
        private CollectionPermissionEnforcerService $enforcer,
        private PolicyRequestResolverService $requestResolver,
    ) {}

    public function viewItems(?User $user, Collection $collection): Response
    {
        return $this->decide($user, $collection, CollectionPermissionActionEnum::Read);
    }

    public function createItems(?User $user, Collection $collection): Response
    {
        return $this->decide($user, $collection, CollectionPermissionActionEnum::Create);
    }

    public function updateItems(?User $user, Collection $collection): Response
    {
        return $this->decide($user, $collection, CollectionPermissionActionEnum::Update);
    }

    public function deleteItems(?User $user, Collection $collection): Response
    {
        return $this->decide($user, $collection, CollectionPermissionActionEnum::Delete);
    }

    /** Creating a singleton's content needs Create; changing it needs Update and the item inside the filter. */
    public function saveSingletonContent(?User $user, Collection $collection, ?CollectionItem $item): Response
    {
        if ($item === null) {
            return $this->createItems($user, $collection);
        }

        $decision = $this->updateItems($user, $collection);

        return $decision->allowed() ? Gate::forUser($user)->inspect('update', [$item, $collection]) : $decision;
    }

    /** Read the collection's settings and field definitions. */
    public function viewDefinition(?User $user, Collection $collection): Response
    {
        return $this->decideDefinition($user, $collection, CollectionPermissionActionEnum::Read);
    }

    /** Change the collection's settings, fields or layout, or restore it from the trash. */
    public function updateDefinition(?User $user, Collection $collection): Response
    {
        return $this->decideDefinition($user, $collection, CollectionPermissionActionEnum::Update);
    }

    public function deleteDefinition(?User $user, Collection $collection): Response
    {
        return $this->decideDefinition($user, $collection, CollectionPermissionActionEnum::Delete);
    }

    private function decideDefinition(?User $user, Collection $collection, CollectionPermissionActionEnum $action): Response
    {
        return $this->enforcer->allowsWithinCollectionGrants($this->requestResolver->forUser($user), $collection, $action)
            ? Response::allow()
            : Response::deny(__('This action is unauthorized for the collection.'));
    }

    /**
     * Denies with the message {@see CollectionPermissionEnforcerService::assertCollectionAction()} aborts with.
     */
    private function decide(?User $user, Collection $collection, CollectionPermissionActionEnum $action): Response
    {
        $request = $this->requestResolver->forUser($user);

        return $this->enforcer->allowsCollectionAction($request, $collection, $action)
            ? Response::allow()
            : Response::deny(__('This action is unauthorized for the collection.'));
    }
}
