<?php

declare(strict_types=1);

namespace App\Http\Controllers\Collections;

use App\Actions\Collections\UpsertSingletonCollectionContentAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Collections\UpsertSingletonCollectionItemRequest;
use App\Models\Collection;
use App\Models\CollectionItem;
use App\Services\Api\CollectionPermissionEnforcerService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;

/**
 * Save the content of a singleton collection from its editor (the collection show page).
 */
class CollectionSingletonContentController extends Controller
{
    /**
     * Create or merge singleton collection content while preserving readonly fields.
     */
    public function upsertSingletonContent(
        UpsertSingletonCollectionItemRequest $request,
        Collection $collection,
        UpsertSingletonCollectionContentAction $upsertSingletonContent,
        CollectionPermissionEnforcerService $permissionEnforcer,
    ): RedirectResponse {
        abort_unless($collection->is_singleton, 404);

        $incoming = $request->validated('data') ?? [];
        if (! is_array($incoming)) {
            $incoming = [];
        }

        $item = $collection->items()->first();

        if ($item instanceof CollectionItem) {
            Gate::forUser($request->user())->authorize('update', [$item, $collection]);
        }

        $permissionEnforcer->assertWritableFields($request, $collection, $incoming, $item === null ? 'create' : 'update');

        $wasCreated = $upsertSingletonContent->execute($collection, $incoming);

        return redirect()->route('collections.show', $collection)
            ->with('success', $wasCreated ? __('Content saved.') : __('Content updated.'));
    }
}
