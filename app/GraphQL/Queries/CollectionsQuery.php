<?php

declare(strict_types=1);

namespace App\GraphQL\Queries;

use App\Data\Api\ApiAccessData;
use App\Enums\CollectionPermissionActionEnum;
use App\Models\Collection;
use App\Services\Api\CollectionPermissionGuardService;
use App\Services\Authorization\CollectionReadPerimeterService;
use Illuminate\Support\Facades\Gate;

final class CollectionsQuery
{
    /**
     * @param  array<string, mixed>  $args
     * @return list<array<string, mixed>>
     */
    public function __invoke(mixed $_, array $args): array
    {
        $query = Collection::query()->active()->ordered();
        $perimeter = app(CollectionReadPerimeterService::class);

        if ($perimeter->isEnabled()) {
            $perimeter->constrainCollections($query);
        }

        $collections = $query->get(['id', 'name', 'slug', 'is_singleton']);
        if (! $perimeter->isEnabled()) {
            $access = app(ApiAccessData::class);
            $matrix = app(CollectionPermissionGuardService::class)->matrixForRole($access->roleId());
            $gate = Gate::forUser(request()->user());
            $collections = $collections
                ->filter(fn (Collection $collection): bool => (bool) ($matrix[$collection->id][CollectionPermissionActionEnum::Read->value] ?? false))
                ->filter(fn (Collection $collection): bool => $gate->allows('viewItems', $collection));
        }

        return $collections
            ->map(fn (Collection $collection): array => [
                'id' => $collection->id,
                'name' => $collection->name,
                'slug' => $collection->slug,
                'is_singleton' => (bool) $collection->is_singleton,
            ])
            ->values()
            ->all();
    }
}
