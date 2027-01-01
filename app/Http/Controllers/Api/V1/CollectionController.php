<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Enums\CollectionPermissionActionEnum;
use App\Enums\FieldTypeEnum;
use App\Http\Controllers\Api\V1\Concerns\AuthorizesCollectionAccessTrait;
use App\Http\Controllers\Controller;
use App\Http\Resources\CollectionSummaryResource;
use App\Models\CollectionField;
use App\Services\Api\PublicApiResponseCacheService;
use App\Services\Collections\CollectionCatalogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Public CMS API: list and show collections the actor may read.
 */
class CollectionController extends Controller
{
    use AuthorizesCollectionAccessTrait;

    private const int FIELD_PAGE_SIZE = 100;

    public function __construct(
        private PublicApiResponseCacheService $responseCache,
    ) {}

    public function index(Request $request, CollectionCatalogService $catalog): JsonResponse
    {
        $input = $request->validate([
            'cursor' => ['sometimes', 'string', 'max:'.CollectionCatalogService::MAX_CURSOR_LENGTH],
        ]);
        $perPage = $request->integer('per_page', CollectionCatalogService::MAX_PAGE_SIZE, strict: true);
        ['page' => $page, 'total' => $total] = $catalog->read(
            $request,
            $perPage > 0 ? $perPage : CollectionCatalogService::MAX_PAGE_SIZE,
            $input['cursor'] ?? null,
        );
        $page->withQueryString();
        $response = CollectionSummaryResource::collection($page)
            ->additional(['meta' => ['showing' => $page->count(), 'total' => $total]])->response();

        foreach (['prev' => $page->previousPageUrl(), 'next' => $page->nextPageUrl()] as $relation => $url) {
            if ($url !== null) {
                $response->headers->set('Link', '<'.$url.'>; rel="'.$relation.'"', false);
            }
        }

        return $response;
    }

    public function show(Request $request, string $slug): JsonResponse
    {
        $collection = $this->findCollectionBySlug($slug);
        $this->authorizeCollection($request, $collection, CollectionPermissionActionEnum::Read);

        $validated = $request->validate(['fields_page' => ['sometimes', 'integer', 'min:1', 'max:2147483647']]);
        $fieldsPage = (int) ($validated['fields_page'] ?? 1);
        $version = $this->responseCache->version((int) $collection->id);
        $key = $this->responseCache->collectionKey($slug, $version, 'rest-paged-fields');

        $loadPage = function () use ($collection, $fieldsPage): array {
            $displayOnlyTypes = array_filter(FieldTypeEnum::cases(), fn (FieldTypeEnum $type): bool => $type->isNoData());
            $fields = $collection->fields()->whereNotIn('type', array_map(fn (FieldTypeEnum $type): string => $type->value, $displayOnlyTypes))
                ->reorder()->ordered()->orderBy('id')
                ->paginate(self::FIELD_PAGE_SIZE, ['id', 'name', 'type', 'settings'], 'fields_page', $fieldsPage);

            return [
                'data' => [
                    'id' => $collection->id,
                    'public_id' => $collection->public_id,
                    'name' => $collection->name,
                    'slug' => $collection->slug,
                    'is_singleton' => (bool) $collection->is_singleton,
                    'description' => $collection->description,
                    'status' => $collection->status instanceof \BackedEnum
                        ? $collection->status->value
                        : $collection->status,
                    'icon' => $collection->icon,
                    'color' => $collection->color,
                    'fields' => $fields->getCollection()->map(fn (CollectionField $field): array => [
                        'id' => $field->id,
                        'name' => $field->name,
                        'type' => $field->type instanceof \BackedEnum ? $field->type->value : $field->type,
                        'settings' => $field->settings,
                    ])->values()->all(),
                    'fields_meta' => [
                        'showing' => $fields->count(),
                        'current_page' => $fields->currentPage(),
                        'last_page' => $fields->lastPage(),
                        'per_page' => $fields->perPage(),
                        'total' => $fields->total(),
                    ],
                ],
            ];
        };

        // Avoid caching one key for every arbitrary page number supplied by a client.
        $payload = $fieldsPage === 1 ? $this->responseCache->remember($key, $loadPage) : $loadPage();

        return response()->json($payload);
    }
}
