<?php

declare(strict_types=1);

namespace App\GraphQL\Queries;

use App\Models\Collection;
use App\Services\Collections\CollectionCatalogService;

/** Preserve the legacy list while allowing the entire readable catalog to be paged. */
final class CollectionsQuery
{
    /**
     * @param  array<string, mixed>  $args
     * @return list<array<string, mixed>>
     */
    public function __invoke(mixed $_, array $args): array
    {
        return $this->connection(null, [])['data'];
    }

    /**
     * @param  array{first?: int|null, after?: string|null}  $args
     * @return array{data: list<array<string, mixed>>, showing: int, total: int, nextCursor: string|null}
     */
    public function connection(mixed $_, array $args): array
    {
        ['page' => $page, 'total' => $total] = app(CollectionCatalogService::class)->read(
            request(),
            $args['first'] ?? CollectionCatalogService::MAX_PAGE_SIZE,
            $args['after'] ?? null,
        );

        return [
            'data' => array_values($page->getCollection()->map(fn (Collection $collection): array => [
                'id' => $collection->id,
                'name' => $collection->name,
                'slug' => $collection->slug,
                'is_singleton' => $collection->is_singleton,
            ])->all()),
            'showing' => $page->count(),
            'total' => $total,
            'nextCursor' => $page->nextCursor()?->encode(),
        ];
    }
}
