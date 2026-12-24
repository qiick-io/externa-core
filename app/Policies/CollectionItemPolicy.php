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

/**
 * Record-level item access: the item must belong to the collection and sit inside the actor's
 * item_filter.
 *
 * The collection is passed explicitly (strict models forbid lazy-loading `$item->collection`).
 * The rules stay in {@see CollectionPermissionEnforcerService}. `update` and `delete` check the
 * record only: callers gate the collection action first through {@see CollectionPolicy}.
 */
final class CollectionItemPolicy
{
    public function __construct(
        private CollectionPermissionEnforcerService $enforcer,
        private PolicyRequestResolverService $requestResolver,
    ) {}

    /**
     * Collection Read grant and item_filter; an unreadable item is answered as not found.
     */
    public function view(?User $user, CollectionItem $item, Collection $collection, ?string $locale = null): Response
    {
        if (! $this->belongsToCollection($item, $collection)) {
            return Response::denyAsNotFound();
        }

        return $this->enforcer->isItemReadable($this->requestResolver->forUser($user), $collection, $item, $locale)
            ? Response::allow()
            : Response::denyAsNotFound();
    }

    public function update(?User $user, CollectionItem $item, Collection $collection): Response
    {
        return $this->decideWrite($user, $item, $collection, CollectionPermissionActionEnum::Update);
    }

    public function delete(?User $user, CollectionItem $item, Collection $collection): Response
    {
        return $this->decideWrite($user, $item, $collection, CollectionPermissionActionEnum::Delete);
    }

    /**
     * Mirrors {@see CollectionPermissionEnforcerService::assertItemWritable()} with its exact 403
     * messages. An item the actor cannot read either is answered as not found.
     */
    private function decideWrite(?User $user, CollectionItem $item, Collection $collection, CollectionPermissionActionEnum $action): Response
    {
        if (! $this->belongsToCollection($item, $collection)) {
            return Response::denyAsNotFound();
        }

        $request = $this->requestResolver->forUser($user);
        $denialMessage = $this->enforcer->itemWriteDenialMessage($request, $collection, $item, $action);

        if ($denialMessage === null) {
            return Response::allow();
        }

        return $this->enforcer->isItemHidden($request, $collection, $item, $action)
            ? Response::denyAsNotFound()
            : Response::deny($denialMessage);
    }

    private function belongsToCollection(CollectionItem $item, Collection $collection): bool
    {
        return $item->collection_id === $collection->id;
    }
}
