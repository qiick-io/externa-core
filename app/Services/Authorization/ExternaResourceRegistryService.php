<?php

declare(strict_types=1);

namespace App\Services\Authorization;

use App\Enums\CollectionPermissionActionEnum;
use Qiick\Access\Data\ResourceAttributeData;
use Qiick\Access\Data\ResourceRelationData;
use Qiick\Access\Data\ResourceSourceData;
use Qiick\Access\Data\ResourceTypeData;
use Qiick\Access\Resources\ResourceRegistryService;

/** Declares the tenant-scoped CMS resource types used by the grant import. */
final class ExternaResourceRegistryService
{
    public const string COLLECTIONS = 'collections';

    public const string ITEMS = 'collection-items';

    public const string FIELDS = 'collection-item-fields';

    public const string FILES = 'files';

    public const string CREDENTIAL_SOURCE = 'externa-api-key';

    public const string COLLECTION_ROLE_SOURCE = 'externa-collection-role';

    public const string FILE_ROLE_SOURCE = 'externa-file-role';

    public const string BASELINE_SOURCE = 'externa-access-baseline';

    public const string SUPER_ADMIN_AUDIENCE = 'externa-super-admin';

    public const string SERVICE_KEY_AUDIENCE = 'externa-service-key';

    public const string PUBLIC_AUDIENCE = 'externa-public';

    public const string ITEM_FILTER = 'item-filter';

    public function __construct(private readonly CollectionItemFilterCompilerService $itemFilters) {}

    public function build(): ResourceRegistryService
    {
        $collectionActions = CollectionPermissionActionEnum::values();
        $collectionScope = new ResourceRelationData('collections', 'id', 'public_id', 'organisation_id');
        $itemScope = new ResourceRelationData('access_collection_item_scope', 'id', 'collection_public_id', 'organisation_id');
        $slug = new ResourceAttributeData('collection_slug', 'text', ['equals']);
        $itemFilter = new ResourceAttributeData('id', 'uuid', ['equals'], compiler: $this->itemFilters);

        return new ResourceRegistryService([
            new ResourceTypeData(self::COLLECTIONS, 'access_collections', 'id', 'organisation_id', $collectionActions,
                scopes: ['collection' => $collectionScope], attributes: ['collection-slug' => $slug]),
            new ResourceTypeData(self::ITEMS, 'access_collection_items', 'id', 'organisation_id', $collectionActions,
                scopes: ['collection' => $itemScope], attributes: ['collection-slug' => $slug, self::ITEM_FILTER => $itemFilter]),
            new ResourceTypeData(self::FIELDS, 'access_collection_item_fields', 'id', 'organisation_id', $collectionActions,
                scopes: ['collection' => $itemScope],
                attributes: ['collection-slug' => $slug, 'field-name' => new ResourceAttributeData('field_name', 'text', ['equals']), self::ITEM_FILTER => $itemFilter],
                fieldColumn: 'field_name', parentType: self::ITEMS),
            new ResourceTypeData(self::FILES, 'access_files', 'id', 'organisation_id', ['read', 'content', 'transform', 'create', 'update', 'delete'],
                scopes: ['file' => 'uuid'],
                attributes: ['visibility' => new ResourceAttributeData('effective_access', 'text', ['equals'])]),
        ], sources: [
            self::CREDENTIAL_SOURCE => new ResourceSourceData,
            self::COLLECTION_ROLE_SOURCE => new ResourceSourceData,
            self::FILE_ROLE_SOURCE => new ResourceSourceData,
            self::BASELINE_SOURCE => new ResourceSourceData,
        ], audiences: [self::SUPER_ADMIN_AUDIENCE, self::SERVICE_KEY_AUDIENCE, self::PUBLIC_AUDIENCE]);
    }
}
