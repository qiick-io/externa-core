<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Data\Api\ApiAccessData;
use App\Models\CollectionItem;
use App\Services\Api\CollectionPermissionEnforcerService;
use App\Services\Api\FileFieldExpanderService;
use App\Services\Api\MiniUserMapperService;
use App\Services\Api\PublicApiIncludeParserService;
use App\Services\Api\RelationIncludeHydratorService;
use App\Services\Api\UserRelationColumnService;
use App\Services\Authorization\CollectionReadPerimeterService;
use App\Services\Collections\CollectionItemDataAccessorService;
use App\Services\Collections\CollectionLocaleResolverService;
use Illuminate\Database\Eloquent\Collection as ModelCollection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Serialize a collection item with locale-aware flattened field data.
 *
 * @mixin CollectionItem
 */
class CollectionItemResource extends JsonResource
{
    private bool $isWriteResponse = false;

    /**
     * The answer to a create or update. The caller was checked for the write only, so the values
     * appear only when the item, as it is now stored, is one the caller may read.
     *
     * @return array<string, mixed>
     */
    public function toWriteResponse(Request $request): array
    {
        $this->isWriteResponse = true;

        return $this->toArray($request);
    }

    /**
     * Transform the item into an API/Inertia array using the resolved locale.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var CollectionItem $item */
        $item = $this->resource;
        $item->loadMissing('collection.fields');

        $includeAll = $request->boolean('include_all_translations');
        $resolver = app(CollectionLocaleResolverService::class);
        $queryLocale = $request->query('locale');
        $override = is_string($queryLocale) && $queryLocale !== '' ? $queryLocale : null;
        $resolver->assertRequestedLocaleAllowed($override);
        $locale = $resolver->resolve($override);

        $perimeter = app(CollectionReadPerimeterService::class);
        if ($perimeter->isEnabled() && $item->collection !== null && ! $item->relationLoaded('perimeterFieldValues')) {
            $perimeter->loadFields(new ModelCollection([$item]), $item->collection, $locale);
        }

        // Decided before anything is expanded, so an included relation cannot reveal the item either.
        $hasReadableData = ! $this->isWriteResponse || ($item->collection !== null
            && app(CollectionPermissionEnforcerService::class)->isItemReadable($request, $item->collection, $item));
        $data = $hasReadableData
            ? app(CollectionItemDataAccessorService::class)->flattenForLocale($item, $locale, $includeAll)
            : [];

        // Hidden fields leave before files and relations are looked up for the rest.
        if ($item->collection !== null) {
            $data = app(CollectionPermissionEnforcerService::class)
                ->stripData($request, $item->collection, $data);
        }

        $isPublicV1 = $request->is('api/v1/*');
        $includeParser = app(PublicApiIncludeParserService::class);
        $include = $isPublicV1 ? $includeParser->parse($request->query('include')) : [];

        // Public REST v1: slim by default; GraphQL / other api/* keep always-expand-files.
        $wantsFiles = $isPublicV1
            ? $includeParser->has($include, PublicApiIncludeParserService::TOKEN_FILES)
            : $request->is('api/*');
        $wantsUsers = $isPublicV1
            ? $includeParser->has($include, PublicApiIncludeParserService::TOKEN_USERS)
            : true;

        if ($hasReadableData && $wantsFiles && $item->collection !== null) {
            $access = $request->attributes->get('apiAccess');
            if (! $access instanceof ApiAccessData) {
                try {
                    $access = app(ApiAccessData::class);
                } catch (\Throwable) {
                    $access = null;
                }
            }

            $data = app(FileFieldExpanderService::class)->expand($data, $item->collection, $access);
        }

        if ($hasReadableData && $isPublicV1 && $item->collection !== null && $include !== []) {
            $data = app(RelationIncludeHydratorService::class)->hydrate($data, $item->collection, $include, $request);
        }

        // public_id fields always leave the database; load them even when MiniUser is omitted.
        // loadMissing: list/show already eager-load with selectList() (includes deleted_at).
        $userSelect = app(UserRelationColumnService::class)->selectList();
        $item->loadMissing([
            'userCreated:'.$userSelect,
            'userUpdated:'.$userSelect,
        ]);

        return [
            'id' => $item->id,
            'collection_id' => $item->collection_id,
            'data' => $data,
            'created_at' => $item->created_at?->toIso8601String(),
            'updated_at' => $item->updated_at?->toIso8601String(),
            'published_at' => $item->published_at?->toIso8601String(),
            'user_created_id' => $item->user_created_id,
            'user_updated_id' => $item->user_updated_id,
            'user_created_public_id' => $item->userCreated?->public_id,
            'user_updated_public_id' => $item->userUpdated?->public_id,
            'user_created' => $wantsUsers ? app(MiniUserMapperService::class)->toArray($item->userCreated, $request) : null,
            'user_updated' => $wantsUsers ? app(MiniUserMapperService::class)->toArray($item->userUpdated, $request) : null,
        ];
    }
}
