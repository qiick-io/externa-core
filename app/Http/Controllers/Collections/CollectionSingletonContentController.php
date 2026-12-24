<?php

declare(strict_types=1);

namespace App\Http\Controllers\Collections;

use App\Actions\Collections\UpsertSingletonCollectionContentAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Collections\UpsertSingletonCollectionItemRequest;
use App\Models\Collection;
use App\Models\CollectionItem;
use App\Services\Collections\CollectionItemFormSaveService;
use Illuminate\Http\RedirectResponse;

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
        CollectionItemFormSaveService $formSave,
    ): RedirectResponse {
        abort_unless($collection->is_singleton, 404);

        $item = $collection->items()->first();

        if ($item instanceof CollectionItem) {
            $formSave->assertUnchangedSince($item, $request->validated('expected_updated_at'));
        }

        $incoming = $request->validated('data') ?? [];
        if (! is_array($incoming)) {
            $incoming = [];
        }

        $wasCreated = $upsertSingletonContent->execute($request, $collection, $incoming);

        return redirect()->route('collections.show', $collection)
            ->with('success', $wasCreated ? __('Content saved.') : __('Content updated.'));
    }
}
