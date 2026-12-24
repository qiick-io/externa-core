<?php

declare(strict_types=1);

namespace App\GraphQL\Concerns;

use App\Enums\CollectionPermissionActionEnum;
use App\Models\Collection;
use App\Models\CollectionItem;
use App\Policies\CollectionItemPolicy;
use App\Policies\CollectionPolicy;
use Illuminate\Support\Facades\Gate;

/**
 * Apply the collection and item policies with authorization errors Lighthouse can render.
 */
trait AuthorizesGraphqlCollectionTrait
{
    protected function findCollection(string $slug): Collection
    {
        $collection = Collection::query()->where('slug', $slug)->first();
        if ($collection === null) {
            abort(404, __('Collection not found.'));
        }

        return $collection;
    }

    /**
     * Entry gate: role ACL ∩ API key scopes via {@see CollectionPolicy}.
     *
     * Lighthouse converts the policy's AuthorizationException into a client-safe error.
     */
    protected function authorize(Collection $collection, CollectionPermissionActionEnum $action): void
    {
        Gate::forUser(request()->user())->authorize($action->itemsAbility(), $collection);
    }

    /**
     * The caller treats items outside the read filter as absent.
     *
     * @see CollectionItemPolicy::view()
     */
    protected function isItemReadable(Collection $collection, CollectionItem $item): bool
    {
        return Gate::forUser(request()->user())->allows('view', [$item, $collection]);
    }

    /**
     * Item inside the actor's write filter via {@see CollectionItemPolicy} (403 with its message, or 404 when the item cannot be read).
     */
    protected function authorizeItemWrite(string $ability, Collection $collection, CollectionItem $item): void
    {
        $response = Gate::forUser(request()->user())->inspect($ability, [$item, $collection]);
        abort_if($response->status() === 404, 404);
        $response->authorize();
    }
}
