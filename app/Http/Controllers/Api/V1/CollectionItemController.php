<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\Collections\CreateCollectionItemAction;
use App\Actions\Collections\UpdateCollectionItemAction;
use App\Data\Collections\CollectionItemWriteData;
use App\Enums\CollectionPermissionActionEnum;
use App\Http\Controllers\Api\V1\Concerns\AuthorizesCollectionAccessTrait;
use App\Http\Controllers\Controller;
use App\Http\Resources\CollectionItemResource;
use App\Models\CollectionItem;
use App\Services\Api\CollectionPermissionEnforcerService;
use App\Services\Api\FilePermissionGuardService;
use App\Services\Api\PublicApiIncludeParserService;
use App\Services\Api\PublicApiResponseCacheService;
use App\Services\Api\PublicItemSortParserService;
use App\Services\Api\RelationIncludeHydratorService;
use App\Services\Api\UserRelationColumnService;
use App\Services\Authorization\CollectionReadPerimeterService;
use App\Services\Collections\CollectionItemQueryService;
use App\Services\Collections\CollectionLocaleResolverService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Public CMS API: CRUD for collection items gated by collection_permissions.
 *
 * Batch writes live in {@see CollectionItemBatchController}.
 */
class CollectionItemController extends Controller
{
    use AuthorizesCollectionAccessTrait;

    public function __construct(
        private CollectionItemQueryService $itemQueryService,
        private CreateCollectionItemAction $createCollectionItemAction,
        private UpdateCollectionItemAction $updateCollectionItemAction,
        private CollectionPermissionEnforcerService $permissionEnforcer,
        private PublicApiResponseCacheService $responseCache,
        private PublicItemSortParserService $sortParser,
    ) {}

    public function index(Request $request, string $slug): JsonResponse
    {
        $collection = $this->findCollectionBySlug($slug);
        $this->authorizeCollection($request, $collection, CollectionPermissionActionEnum::Read);

        $filters = $request->query('filter', []);
        if (! is_array($filters)) {
            $filters = [];
        }

        /** @var array<string, mixed> $stringFilters */
        $stringFilters = [];
        foreach ($filters as $key => $value) {
            if (! is_string($key) || $key === '') {
                continue;
            }
            if (is_string($value) || is_numeric($value) || is_bool($value) || is_array($value) || $value === null) {
                $stringFilters[$key] = $value;
            }
        }

        $maxPerPage = max(1, (int) config('api.max_per_page', 100));
        $perPage = min(max($request->integer('per_page', 15), 1), $maxPerPage);
        $page = max($request->integer('page', 1), 1);
        $sortKeys = $this->sortParser->parseRest($request, $collection);
        $locale = app(CollectionLocaleResolverService::class)->resolve();
        $include = app(PublicApiIncludeParserService::class)->parse($request->query('include'));
        $hydrator = app(RelationIncludeHydratorService::class);

        $version = $this->responseCache->version((int) $collection->id);
        $access = $this->apiAccess($request);
        $roleId = $access->roleId();
        $hash = $this->responseCache->hash([
            'filter' => $stringFilters,
            'page' => $page,
            'per_page' => $perPage,
            'sort' => $this->sortParser->cacheKey($sortKeys),
            'locale' => $request->query('locale'),
            'effective_locale' => $locale,
            'include_all_translations' => $request->boolean('include_all_translations'),
            'include' => $include,
            'role_id' => $roleId,
            'collection_rules' => $this->permissionEnforcer->resolveRules($request, $collection),
            // File field expansion depends on file grants, not only role_id.
            'file_grants' => $roleId === null ? [] : app(FilePermissionGuardService::class)->grantsForRole($roleId),
            ...$access->responseCacheScopeFactors(),
            'surface' => 'rest',
        ]);
        $key = $this->responseCache->itemsKey($slug, $version, $hash);

        $payload = $this->responseCache->remember($key, function () use ($request, $collection, $stringFilters, $perPage, $page, $sortKeys, $locale, $include, $hydrator): array {
            $collection->loadMissing('fields');

            $query = CollectionItem::query()
                ->where('collection_id', $collection->id)
                ->with([

                    'userCreated:'.app(UserRelationColumnService::class)->selectList(),
                    'userUpdated:'.app(UserRelationColumnService::class)->selectList(),
                    'collection' => fn ($q) => $q->with(['fields' => fn ($fq) => $fq->ordered()]),
                ]);
            $perimeter = app(CollectionReadPerimeterService::class);
            if (! $perimeter->isEnabled()) {
                $query->with('fieldValues');
            }

            $this->itemQueryService->applyFilters($query, $collection, $stringFilters, null, $request);
            $this->permissionEnforcer->applyItemFilterToQuery($request, $collection, $query, $locale);
            $this->itemQueryService->applyPublicSort($query, $collection, $sortKeys, $locale);

            $paginator = $query->paginate($perPage, ['*'], 'page', $page);
            $pageItems = $paginator->getCollection();
            if ($perimeter->isEnabled()) {
                $perimeter->loadFields($pageItems, $collection, $locale);
            }

            if ($include !== []) {
                $hydrator->prewarm($pageItems, $collection, $include, $request);
            }

            return [
                'data' => $pageItems
                    ->map(fn (CollectionItem $item): array => (new CollectionItemResource($item))->toArray($request))
                    ->values()
                    ->all(),
                'meta' => [
                    'current_page' => $paginator->currentPage(),
                    'last_page' => $paginator->lastPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                ],
            ];
        }, isCacheable: ! $hydrator->hasRelationIncludes($collection, $include));

        return response()->json($payload);
    }

    public function show(Request $request, string $slug, int $item): JsonResponse
    {
        $collection = $this->findCollectionBySlug($slug);
        $this->authorizeCollection($request, $collection, CollectionPermissionActionEnum::Read);

        $version = $this->responseCache->version((int) $collection->id);
        $access = $this->apiAccess($request);
        $roleId = $access->roleId();
        $include = app(PublicApiIncludeParserService::class)->parse($request->query('include'));
        $hash = $this->responseCache->hash([
            'locale' => $request->query('locale'),
            'effective_locale' => app(CollectionLocaleResolverService::class)->resolve(),
            'include_all_translations' => $request->boolean('include_all_translations'),
            'include' => $include,
            'role_id' => $roleId,
            'collection_rules' => $this->permissionEnforcer->resolveRules($request, $collection),
            'file_grants' => $roleId === null ? [] : app(FilePermissionGuardService::class)->grantsForRole($roleId),
            ...$access->responseCacheScopeFactors(),
            'surface' => 'rest',
        ]);
        $key = $this->responseCache->itemKey($slug, $item, $version, $hash);

        $payload = $this->responseCache->remember($key, function () use ($request, $collection, $item): array {
            $model = CollectionItem::query()
                ->where('collection_id', $collection->id)
                ->whereKey($item)
                ->with([

                    'userCreated:'.app(UserRelationColumnService::class)->selectList(),
                    'userUpdated:'.app(UserRelationColumnService::class)->selectList(),
                    'collection' => fn ($q) => $q->with(['fields' => fn ($fq) => $fq->ordered()]),
                ])
                ->first();

            if ($model === null) {
                abort(404);
            }

            abort_unless(Gate::forUser($request->user())->allows('view', [$model, $collection]), 404);

            return [
                'data' => (new CollectionItemResource($model))->toArray($request),
            ];
        }, isCacheable: ! app(RelationIncludeHydratorService::class)->hasRelationIncludes($collection, $include));

        return response()->json($payload);
    }

    public function store(Request $request, string $slug): JsonResponse
    {
        $collection = $this->findCollectionBySlug($slug);
        $this->authorizeCollection($request, $collection, CollectionPermissionActionEnum::Create);

        $data = $request->input('data', []);
        if (! is_array($data)) {
            $data = [];
        }

        $item = $this->createCollectionItemAction->execute(new CollectionItemWriteData(
            collection: $collection,
            data: $data,
            creating: true,
            request: $request,
            shouldAssertWritableFields: true,
            writableMode: 'create',
        ));
        $item->load(['collection' => fn ($q) => $q->with(['fields' => fn ($fq) => $fq->ordered()])]);

        return response()->json([
            'data' => (new CollectionItemResource($item))->toWriteResponse($request),
        ], 201);
    }

    public function update(Request $request, string $slug, int $item): JsonResponse
    {
        $collection = $this->findCollectionBySlug($slug);
        $this->authorizeCollection($request, $collection, CollectionPermissionActionEnum::Update);

        $model = CollectionItem::query()
            ->where('collection_id', $collection->id)
            ->whereKey($item)
            ->first();

        if ($model === null) {
            abort(404);
        }

        Gate::forUser($request->user())->authorize('update', [$model, $collection]);

        $data = $request->input('data', []);
        if (! is_array($data)) {
            $data = [];
        }

        $model = $this->updateCollectionItemAction->execute(new CollectionItemWriteData(
            collection: $collection,
            data: $data,
            item: $model,
            creating: false,
            version: $collection->versioning ? 'draft' : 'published',
            request: $request,
            shouldAssertWritableFields: true,
            writableMode: 'update',
        ));
        $model->load(['collection' => fn ($q) => $q->with(['fields' => fn ($fq) => $fq->ordered()])]);

        return response()->json([
            'data' => (new CollectionItemResource($model))->toWriteResponse($request),
        ]);
    }

    public function destroy(Request $request, string $slug, int $item): JsonResponse
    {
        $collection = $this->findCollectionBySlug($slug);
        $this->authorizeCollection($request, $collection, CollectionPermissionActionEnum::Delete);

        $model = CollectionItem::query()
            ->where('collection_id', $collection->id)
            ->whereKey($item)
            ->first();

        if ($model === null) {
            abort(404);
        }

        Gate::forUser($request->user())->authorize('delete', [$model, $collection]);

        $model->delete();

        return response()->json(null, 204);
    }
}
