<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Collection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** The v1 collection catalog summary, independent of the schema detail. */
final class CollectionSummaryResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var Collection $collection */
        $collection = $this->resource;

        return [
            'id' => $collection->id,
            'public_id' => $collection->public_id,
            'name' => $collection->name,
            'slug' => $collection->slug,
            'is_singleton' => $collection->is_singleton,
            'description' => $collection->description,
            'status' => $collection->status->value,
            'icon' => $collection->icon,
            'color' => $collection->color,
        ];
    }
}
