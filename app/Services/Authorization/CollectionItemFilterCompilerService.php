<?php

declare(strict_types=1);

namespace App\Services\Authorization;

use App\Services\Collections\CollectionLocaleResolverService;
use Closure;
use Illuminate\Database\Query\Builder;
use Qiick\Access\Contracts\ResourceConstraintCompilerContract;

/** Requires a typed witness for every condition of the filter in the requested locale. */
final class CollectionItemFilterCompilerService implements ResourceConstraintCompilerContract
{
    private ?string $locale = null;

    public function __construct(private readonly CollectionLocaleResolverService $locales) {}

    /**
     * Preserve an explicit GraphQL or controller locale while compiling the request's predicates.
     *
     * @template Value
     *
     * @param  Closure(): Value  $compile
     * @return Value
     */
    public function withRequestedLocale(?string $locale, Closure $compile): mixed
    {
        $previousLocale = $this->locale;
        $this->locale = $locale;

        try {
            return $compile();
        } finally {
            $this->locale = $previousLocale;
        }
    }

    public function constrain(Builder $predicate, string $operator, string $candidateColumn, string $operandColumn): void
    {
        $database = $predicate->getConnection();
        $locale = $this->locales->resolve($this->locale);
        $matching = $database->table('access_item_filter_witnesses as filter_witness')->select('filter_witness.item_id')
            ->whereColumn('filter_witness.filter_id', $operandColumn)
            ->where(fn (Builder $translated) => $translated->whereNull('filter_witness.locale')->orWhere('filter_witness.locale', $locale));
        $predicate->whereIn($candidateColumn, $matching);
    }
}
