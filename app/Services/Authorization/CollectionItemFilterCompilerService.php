<?php

declare(strict_types=1);

namespace App\Services\Authorization;

use App\Services\Collections\CollectionLocaleResolverService;
use Illuminate\Database\Query\Builder;
use Qiick\Access\Contracts\ResourceConstraintCompilerContract;

/** Requires a typed witness for every condition of the filter in the requested locale. */
final readonly class CollectionItemFilterCompilerService implements ResourceConstraintCompilerContract
{
    public function __construct(private CollectionLocaleResolverService $locales) {}

    public function constrain(Builder $predicate, string $operator, string $candidateColumn, string $operandColumn): void
    {
        $database = $predicate->getConnection();
        $locale = $this->locales->resolve();
        $matching = $database->table('access_item_filter_witnesses as filter_witness')->select('filter_witness.item_id')
            ->whereColumn('filter_witness.filter_id', $operandColumn)
            ->where(fn (Builder $translated) => $translated->whereNull('filter_witness.locale')->orWhere('filter_witness.locale', $locale));
        $predicate->whereIn($candidateColumn, $matching);
    }
}
