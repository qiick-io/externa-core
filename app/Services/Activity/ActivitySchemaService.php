<?php

declare(strict_types=1);

namespace App\Services\Activity;

use Illuminate\Support\Facades\Schema;

/** Lets the application write activity while the 1.6 migrations still have columns to add. */
final class ActivitySchemaService
{
    private bool $isComplete = false;

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed> the attributes the table has a column for
     */
    public function storable(string $table, array $attributes): array
    {
        if ($this->isComplete) {
            return $attributes;
        }

        $storable = array_intersect_key($attributes, array_flip(Schema::getColumnListing($table)));
        $this->isComplete = count($storable) === count($attributes);

        return $storable;
    }
}
