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

    public function __construct(
        private PublicApiResponseCacheService $responseCache,
    ) {}

    public function index(Request $request, CollectionCatalogService $catalog): JsonResponse
    {
        // The schema insert guard caps new installations at 1,000 collections, including trash.
        $collections = $catalog->readableQuery($request)->active()->ordered()->orderBy('name')->orderBy('id')
            ->get(['id', 'public_id', 'name', 'slug', 'is_singleton', 'description', 'status', 'icon', 'color']);

        return CollectionSummaryResource::collection($collections)->response();
    }

    public function show(Request $request, string $slug): JsonResponse
    {
        $collection = $this->findCollectionBySlug($slug);
        $this->authorizeCollection($request, $collection, CollectionPermissionActionEnum::Read);

        $version = $this->responseCache->version((int) $collection->id);
        $key = $this->responseCache->collectionKey($slug, $version, 'rest-complete-fields');

        $payload = $this->responseCache->remember($key, function () use ($collection): array {
            $displayOnlyTypes = array_filter(FieldTypeEnum::cases(), fn (FieldTypeEnum $type): bool => $type->isNoData());
            // Field insertion caps collections at 500 definitions. V1 still reads complete legacy schemas.
            $fields = $collection->fields()->whereNotIn('type', array_map(fn (FieldTypeEnum $type): string => $type->value, $displayOnlyTypes))
                ->reorder()->ordered()->orderBy('id')
                ->get(['id', 'name', 'type', 'settings']);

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
                    'fields' => $fields->map(fn (CollectionField $field): array => [
                        'id' => $field->id,
                        'name' => $field->name,
                        'type' => $field->type instanceof \BackedEnum ? $field->type->value : $field->type,
                        'settings' => $field->settings,
                    ])->values()->all(),
                ],
            ];
        });

        return response()->json($payload);
    }
}
