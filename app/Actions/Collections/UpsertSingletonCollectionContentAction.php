<?php

declare(strict_types=1);

namespace App\Actions\Collections;

use App\Data\Collections\CollectionItemWriteData;
use App\Models\Collection;
use App\Models\CollectionItem;
use App\Services\Api\CollectionPermissionEnforcerService;
use App\Services\Collections\CollectionItemValuesAssemblerService;
use App\Services\Collections\FieldConditionEvaluatorService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Create or merge the content of a singleton collection's single item.
 *
 * On merge, readonly fields keep their stored values and associative maps (per-locale
 * values) are merged key by key; lists (blocks, m2a, files) are replaced, never appended.
 * Versioned collections write the draft.
 */
final class UpsertSingletonCollectionContentAction
{
    public function __construct(
        private CreateCollectionItemAction $createCollectionItemAction,
        private UpdateCollectionItemAction $updateCollectionItemAction,
        private CollectionItemValuesAssemblerService $collectionItemValuesAssembler,
        private FieldConditionEvaluatorService $fieldConditionEvaluator,
        private CollectionPermissionEnforcerService $permissionEnforcer,
    ) {}

    /**
     * @param  array<string, mixed>  $incoming  submitted field values
     * @return bool true when the singleton item was created, false when it was updated
     *
     * @throws AuthorizationException when the actor may not do whichever of the two applies
     */
    public function execute(Request $request, Collection $collection, array $incoming): bool
    {
        return DB::transaction(function () use ($request, $collection, $incoming): bool {
            // Locked first, so the check and the write see the same item and only one item is created.
            Collection::query()->whereKey($collection->id)->lockForUpdate()->firstOrFail();
            $item = $collection->items()->lockForUpdate()->first();
            Gate::forUser($request->user())->authorize('saveSingletonContent', [$collection, $item]);
            $this->permissionEnforcer->assertWritableFields($request, $collection, $incoming, $item === null ? 'create' : 'update');

            return $this->write($collection, $item, $incoming);
        });
    }

    /** @param  array<string, mixed>  $incoming */
    private function write(Collection $collection, ?CollectionItem $item, array $incoming): bool
    {

        if (! $item instanceof CollectionItem) {
            $this->createCollectionItemAction->execute(new CollectionItemWriteData(
                collection: $collection,
                data: $incoming,
                creating: true,
                shouldValidate: false,
            ));

            return true;
        }

        $data = $this->collectionItemValuesAssembler->assemble($item);
        $collection->loadMissing('fields');
        $incoming = $this->fieldConditionEvaluator->withoutReadonlyFields(
            $collection->fields,
            array_replace($data, $incoming),
            $incoming,
        );

        foreach ($incoming as $key => $value) {
            // ponytail: array_merge appends list fields (blocks/m2a/files); only merge associative maps (locales).
            if (
                is_array($value)
                && isset($data[$key])
                && is_array($data[$key])
                && ! array_is_list($value)
            ) {
                $data[$key] = array_merge($data[$key], $value);
            } else {
                $data[$key] = $value;
            }
        }

        $this->updateCollectionItemAction->execute(new CollectionItemWriteData(
            collection: $collection,
            data: $data,
            item: $item,
            creating: false,
            version: $collection->versioning ? 'draft' : 'published',
            shouldValidate: false,
            shouldMergeIncoming: false,
            shouldEnforceVersioningGuard: false,
        ));

        return false;
    }
}
