<?php

namespace App\Ai\Concerns;

use App\Data\Api\ApiAccessData;
use App\Enums\CollectionPermissionActionEnum;
use App\Enums\PermissionEnum;
use App\Models\Collection;
use App\Models\CollectionField;
use App\Models\CollectionItem;
use App\Models\User;
use App\Policies\CollectionItemPolicy;
use App\Policies\CollectionPolicy;
use App\Services\Api\CollectionPermissionEnforcerService;
use App\Services\Authorization\EffectivePermissionResolverService;
use Illuminate\Contracts\Auth\Access\Gate as GateContract;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Apply collection ACL inside AI tools: abilities through {@see CollectionPolicy} and
 * {@see CollectionItemPolicy}, field ACL / item_filter scoping through CollectionPermissionEnforcerService.
 * Returns English Error strings instead of HTTP aborts.
 */
trait EnforcesAiCollectionPermissionsTrait
{
    protected function collectionPermissionEnforcer(): CollectionPermissionEnforcerService
    {
        return app(CollectionPermissionEnforcerService::class);
    }

    protected function aiPermissionRequest(): Request
    {
        $request = request();

        // AI tools often run outside an HTTP cycle; actingAs sets the guard but
        // the current Request may lack a user resolver until the next kernel hit.
        if ($request->user() === null) {
            $user = auth()->user();
            if ($user !== null) {
                $request->setUserResolver(static fn () => auth()->user());
            }
        }

        return $request;
    }

    /**
     * Gate for the actor of {@see aiPermissionRequest()}: the policies then judge that same
     * request (its `apiAccess` included) through PolicyRequestResolverService.
     */
    protected function aiCollectionGate(): GateContract
    {
        return Gate::forUser($this->aiPermissionRequest()->user());
    }

    /**
     * Collection-level gate (role grant, owner ceiling, API key `collection_slugs` / `collections:*` scope).
     *
     * A collection the actor cannot read answers "not found", so out-of-scope collections stay invisible.
     */
    protected function guardAiCollectionAction(
        Collection $collection,
        CollectionPermissionActionEnum $action,
    ): ?string {
        if ($this->aiCollectionGate()->allows($action->itemsAbility(), $collection)) {
            return null;
        }

        return $action === CollectionPermissionActionEnum::Read || ! $this->isAiCollectionReadable($collection)
            ? 'Error: Collection not found.'
            : 'Error: This action is unauthorized for the collection.';
    }

    /**
     * Gate for a change to the collection itself (settings, fields, trash). Every change also
     * needs Read, because the tool answers with the collection or its fields.
     *
     * @param  'viewDefinition'|'updateDefinition'|'deleteDefinition'  $ability
     */
    protected function guardAiCollectionDefinition(Collection $collection, string $ability): ?string
    {
        $gate = $this->aiCollectionGate();

        if (! $gate->allows('viewDefinition', $collection)) {
            return 'Error: Collection not found.';
        }

        return $gate->allows($ability, $collection) ? null : 'Error: This action is unauthorized for the collection.';
    }

    protected function isAiCollectionReadable(Collection $collection): bool
    {
        return $this->guardAiCollectionAction($collection, CollectionPermissionActionEnum::Read) === null;
    }

    /**
     * Loaded field definitions the actor may read (field ACL `read`), for schema payloads.
     *
     * @return EloquentCollection<int, CollectionField>
     */
    protected function readableAiFields(Collection $collection): EloquentCollection
    {
        $fieldNames = $collection->fields->pluck('name')->map(strval(...))->all();
        // ponytail: reuse the item stripper on a name-keyed map instead of a second field ACL resolver.
        $readableNames = array_map(
            strval(...),
            array_keys($this->stripAiItemData($collection, array_fill_keys($fieldNames, true))),
        );

        return $collection->fields
            ->filter(static fn (CollectionField $field): bool => in_array((string) $field->name, $readableNames, true))
            ->values();
    }

    /**
     * @param  Builder<CollectionItem>  $query
     */
    protected function applyAiItemFilter(Collection $collection, Builder $query): void
    {
        $this->collectionPermissionEnforcer()->applyItemFilterToQuery(
            $this->aiPermissionRequest(),
            $collection,
            $query,
        );
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function stripAiItemData(Collection $collection, array $data): array
    {
        return $this->collectionPermissionEnforcer()->stripData(
            $this->aiPermissionRequest(),
            $collection,
            $data,
        );
    }

    /**
     * The values a write tool answers with: none when the actor may change the item but not read it.
     * Like the read tools, this needs the global show permission besides any collection grant.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function readableAiItemData(Collection $collection, CollectionItem $item, array $data): array
    {
        $request = $this->aiPermissionRequest();
        $user = $request->user();

        if (! $user instanceof User || ! app(EffectivePermissionResolverService::class)->hasPermission($user, PermissionEnum::CanShowCollections->value)) {
            return [];
        }

        return $this->collectionPermissionEnforcer()->readableItemData($request, $collection, $item, $data);
    }

    protected function guardAiItemReadable(Collection $collection, CollectionItem $item): ?string
    {
        return $this->aiCollectionGate()->allows('view', [$item, $collection])
            ? null
            : 'Error: Item not found.';
    }

    /**
     * Like {@see guardAiCollectionAction()}, but a person without any collection grant keeps the reach
     * of the global permission the tool has already checked.
     */
    protected function guardAiCollectionReach(Collection $collection, CollectionPermissionActionEnum $action): ?string
    {
        $request = $this->aiPermissionRequest();

        if (! $request->attributes->get('apiAccess') instanceof ApiAccessData
            && $this->collectionPermissionEnforcer()->allowsWithinCollectionGrants($request, $collection, $action)) {
            return null;
        }

        return $this->guardAiCollectionAction($collection, $action);
    }

    /**
     * Collection grant and item filter for an action on one item. An item the actor cannot read
     * answers like a missing one, also when the whole collection is out of reach.
     */
    protected function guardAiItemAction(Collection $collection, CollectionItem $item, CollectionPermissionActionEnum $action): ?string
    {
        $error = $this->guardAiCollectionAction($collection, $action);

        return $error === null
            ? $this->guardAiItemWritable($collection, $item, $action === CollectionPermissionActionEnum::Delete ? 'delete' : 'update')
            : ($this->guardAiItemReadable($collection, $item) ?? $error);
    }

    /** @param  'update'|'delete'  $ability */
    protected function guardAiItemWritable(Collection $collection, CollectionItem $item, string $ability = 'update'): ?string
    {
        $response = $this->aiCollectionGate()->inspect($ability, [$item, $collection]);
        if ($response->allowed()) {
            return null;
        }

        if ($response->status() === 404) {
            return 'Error: Item not found.';
        }

        $message = trim((string) $response->message());

        return 'Error: '.($message !== '' ? $message : 'This item is outside your permission filter.');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function guardAiWritableFields(Collection $collection, array $data, string $operation): ?string
    {
        try {
            $this->collectionPermissionEnforcer()->assertWritableFields(
                $this->aiPermissionRequest(),
                $collection,
                $data,
                $operation,
            );
        } catch (ValidationException $e) {
            $first = collect($e->errors())->flatten()->first();

            return 'Error: '.(is_string($first) && $first !== '' ? $first : 'You cannot write those fields.');
        }

        return null;
    }
}
