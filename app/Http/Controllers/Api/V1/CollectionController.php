<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Enums\CollectionPermissionActionEnum;
use App\Enums\FieldTypeEnum;
use App\Http\Controllers\Api\V1\Concerns\AuthorizesCollectionAccessTrait;
use App\Http\Controllers\Controller;
use App\Models\Collection;
use App\Models\CollectionField;
use App\Services\Api\CollectionPermissionEnforcerService;
use App\Services\Api\CollectionPermissionGuardService;
use App\Services\Api\PublicApiResponseCacheService;
use App\Services\Authorization\CollectionReadPerimeterService;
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

    public function index(Request $request): JsonResponse
    {
        $query = Collection::query()->active()->orderBy('sort_order')->orderBy('name');
        $perimeter = app(CollectionReadPerimeterService::class);

        if ($perimeter->isEnabled()) {
            $perimeter->constrainCollections($query);
        } else {
            $access = $this->apiAccess($request);
            $matrix = app(CollectionPermissionGuardService::class)->matrixForRole($access->roleId());
            $readableIds = array_keys(array_filter($matrix, fn (array $actions): bool => ($actions['read'] ?? false) === true));
            $query->whereIn('id', $readableIds);
        }

        $collections = $query->get(['id', 'name', 'slug', 'is_singleton', 'sort_order', 'description', 'status', 'icon', 'color']);
        if (! $perimeter->isEnabled()) {
            $enforcer = app(CollectionPermissionEnforcerService::class);
            $collections = $collections->filter(fn (Collection $collection): bool => $enforcer->isCollectionReadable($request, $collection));
        }

        return response()->json([
            'data' => $collections->map(fn (Collection $collection): array => [
                'id' => $collection->id,
                'name' => $collection->name,
                'slug' => $collection->slug,
                'is_singleton' => (bool) $collection->is_singleton,
                'description' => $collection->description,
                'status' => $collection->status instanceof \BackedEnum
                    ? $collection->status->value
                    : $collection->status,
                'icon' => $collection->icon,
                'color' => $collection->color,
            ])->values()->all(),
        ]);
    }

    public function show(Request $request, string $slug): JsonResponse
    {
        $collection = $this->findCollectionBySlug($slug);
        $this->authorizeCollection($request, $collection, CollectionPermissionActionEnum::Read);

        $version = $this->responseCache->version((int) $collection->id);
        $key = $this->responseCache->collectionKey($slug, $version);

        $payload = $this->responseCache->remember($key, function () use ($collection): array {
            $collection->load(['fields' => fn ($q) => $q->ordered()]);

            return [
                'data' => [
                    'id' => $collection->id,
                    'name' => $collection->name,
                    'slug' => $collection->slug,
                    'is_singleton' => (bool) $collection->is_singleton,
                    'description' => $collection->description,
                    'status' => $collection->status instanceof \BackedEnum
                        ? $collection->status->value
                        : $collection->status,
                    'icon' => $collection->icon,
                    'color' => $collection->color,
                    'fields' => $collection->fields
                        ->filter(function (CollectionField $field): bool {
                            $type = $field->type instanceof FieldTypeEnum
                                ? $field->type
                                : FieldTypeEnum::tryFrom((string) $field->type);

                            return $type === null || ! $type->isNoData();
                        })
                        ->map(fn (CollectionField $field): array => [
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
