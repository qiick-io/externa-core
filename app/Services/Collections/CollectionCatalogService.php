<?php

declare(strict_types=1);

namespace App\Services\Collections;

use App\Models\Collection;
use App\Services\Api\CollectionPermissionEnforcerService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/** Use the same SQL visibility rules for complete catalogs on every surface. */
final readonly class CollectionCatalogService
{
    public function __construct(private CollectionPermissionEnforcerService $permissions) {}

    /**
     * The insert guard limits new schemas to 1,000 collections per installation, including trash.
     * Older installations above the ceiling still get every readable row.
     *
     * @return Builder<Collection>
     */
    public function readableQuery(Request $request): Builder
    {
        $collections = Collection::query();
        $this->permissions->constrainReadableCollections($request, $collections);

        return $collections;
    }
}
