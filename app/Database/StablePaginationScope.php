<?php

declare(strict_types=1);

namespace App\Database;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Gives tied sort values a total order across page queries.
 */
final readonly class StablePaginationScope
{
    /** @param  'asc'|'desc'  $direction */
    public function __construct(private string $direction = 'asc') {}

    /**
     * @param  Builder<covariant Model>  $query
     */
    public function __invoke(Builder $query): void
    {
        $query->orderBy($query->getModel()->getQualifiedKeyName(), $this->direction);
    }
}
