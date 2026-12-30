<?php

namespace App\Http\Controllers\Collections;

use App\Actions\Collections\UpdateCollectionItemAction;
use App\Data\Collections\CollectionItemWriteData;
use App\Http\Controllers\Controller;
use App\Http\Requests\Collections\ListCollectionItemRevisionsRequest;
use App\Models\Collection;
use App\Models\CollectionItem;
use App\Models\CollectionItemRevision;
use App\Services\Api\CollectionPermissionEnforcerService;
use App\Services\Collections\CollectionFieldConvertService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * List, compare, and restore collection item revisions.
 */
class ItemRevisionController extends Controller
{
    private const DEFAULT_PER_PAGE = 20;

    private const MAX_PER_PAGE = ListCollectionItemRevisionsRequest::MAX_PER_PAGE;

    public function __construct(
        private UpdateCollectionItemAction $updateCollectionItemAction,
        private CollectionPermissionEnforcerService $permissionEnforcer,
        private CollectionFieldConvertService $fieldConvert,
    ) {}

    public function index(ListCollectionItemRevisionsRequest $request, Collection $collection, CollectionItem $item): Response|JsonResponse
    {
        $validated = $request->validated();

        $perPage = min(
            max((int) ($validated['per_page'] ?? self::DEFAULT_PER_PAGE), 1),
            self::MAX_PER_PAGE,
        );
        $dateFrom = isset($validated['date_from']) ? (string) $validated['date_from'] : '';
        $dateTo = isset($validated['date_to']) ? (string) $validated['date_to'] : '';

        $query = $item->revisions()
            ->with('user:id,first_name,last_name,email');

        if ($dateFrom !== '') {
            $query->whereDate('created_at', '>=', $dateFrom);
        }

        if ($dateTo !== '') {
            $query->whereDate('created_at', '<=', $dateTo);
        }

        $paginator = $query->paginate($perPage);

        $revisions = collect($paginator->items())
            ->each(function (CollectionItemRevision $revision) use ($request, $collection): void {
                $revision->data = $this->permissionEnforcer->stripData($request, $collection, $revision->data ?? []);
            })
            ->map(fn (CollectionItemRevision $revision): array => [
                'id' => $revision->id,
                'user' => $revision->user ? [
                    'id' => $revision->user->id,
                    'name' => trim(($revision->user->first_name ?? '').' '.($revision->user->last_name ?? '')) ?: $revision->user->email,
                ] : null,
                'created_at' => $revision->created_at?->toIso8601String(),
                'meta' => $revision->meta,
                'data' => $revision->data,
                'summary' => $this->revisionSummary($revision),
            ])
            ->values()
            ->all();

        $meta = [
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
            'has_more' => $paginator->hasMorePages(),
        ];

        $filters = [
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
        ];

        if ($request->wantsJson() || $request->boolean('json')) {
            return response()->json([
                'collection' => $collection->only(['id', 'name', 'slug']),
                'item' => ['id' => $item->id],
                'revisions' => $revisions,
                'meta' => $meta,
                'filters' => $filters,
            ]);
        }

        return Inertia::render('collections/items/revisions', [
            'collection' => $collection->only(['id', 'name', 'slug']),
            'item' => ['id' => $item->id],
            'revisions' => $revisions,
            'meta' => $meta,
            'filters' => $filters,
        ]);
    }

    /**
     * Short label for drawer rows (changed field count when meta lacks a message).
     */
    private function revisionSummary(CollectionItemRevision $revision): string
    {
        $meta = is_array($revision->meta) ? $revision->meta : [];
        $source = isset($meta['source']) && is_string($meta['source']) ? $meta['source'] : null;
        $version = isset($meta['version']) && is_string($meta['version']) ? $meta['version'] : null;

        if ($source === 'publish') {
            return 'Published';
        }
        if ($source === 'draft') {
            return 'Draft saved';
        }
        if ($source === 'discard_draft') {
            return 'Draft discarded';
        }
        if ($source === 'restore') {
            return 'Hard restore';
        }

        $keys = is_array($revision->data) ? count($revision->data) : 0;

        return $version !== null
            ? sprintf('%s · %d fields', ucfirst($version), $keys)
            : sprintf('%d fields', $keys);
    }

    public function restore(
        Request $request,
        Collection $collection,
        CollectionItem $item,
        CollectionItemRevision $revision,
    ): RedirectResponse {
        Gate::forUser($request->user())->authorize('updateItems', $collection);
        abort_unless((int) $item->collection_id === (int) $collection->id, 404);
        abort_unless((int) $revision->item_id === (int) $item->id, 404);
        abort_unless(Gate::forUser($request->user())->allows('view', [$item, $collection]), 404);
        Gate::forUser($request->user())->authorize('update', [$item, $collection]);

        $data = is_array($revision->data) ? $revision->data : [];
        $this->permissionEnforcer->assertWritableFields(
            $request,
            $collection,
            $data,
            'update',
        );

        $collection->load(['fields' => fn ($q) => $q->ordered()]);
        // Pre-conversion snapshots may not match the current field type (#220).
        $data = $this->fieldConvert->adaptSnapshotData($collection, $data);
        $item = $this->updateCollectionItemAction->execute(new CollectionItemWriteData(
            collection: $collection,
            data: $data,
            item: $item,
            creating: false,
            version: 'published',
            shouldValidate: false,
            shouldMergeIncoming: false,
            shouldEnforceVersioningGuard: false,
            revisionMeta: ['source' => 'restore'],
        ));

        // Versioning: align draft workspace with restored published values (like after publish).
        if ($collection->versioning) {
            $item->draft_data = null;
            $item->save();
        }

        return redirect()
            ->route('collections.items.show', array_filter([
                'collection' => $collection,
                'item' => $item,
                'version' => $collection->versioning ? 'draft' : null,
            ]))
            ->with('success', __('Revision restored.'));
    }
}
