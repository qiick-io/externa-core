<?php

declare(strict_types=1);

namespace App\GraphQL\Queries;

use App\Models\Collection;
use App\Services\Collections\CollectionCatalogService;

/** Return the full readable catalog under the existing GraphQL list contract. */
final class CollectionsQuery
{
    /**
     * @param  array<string, mixed>  $args
     * @return list<array<string, mixed>>
     */
    public function __invoke(mixed $_, array $args): array
    {
        // Collection creation enforces the installation's 1,000-row ceiling, including trash.
        return array_values(app(CollectionCatalogService::class)->readableQuery(request())
            ->active()->ordered()->orderBy('id')->get(['id', 'name', 'slug', 'is_singleton'])
            ->map(static fn (Collection $collection): array => [
                'id' => $collection->id,
                'name' => $collection->name,
                'slug' => $collection->slug,
                'is_singleton' => $collection->is_singleton,
            ])->all());
    }
}
