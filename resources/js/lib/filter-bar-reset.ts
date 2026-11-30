import { defaultFilterValues, filterValuesToParams } from '@/lib/filter-bar';
import type { FilterDefinition } from '@/lib/filter-bar';

/**
 * The query of a list with every filter back to its default and the search emptied, for the
 * filter bar's `onClearAll`: one visit instead of one per filter plus the debounced search.
 * Kept out of `lib/filter-bar.ts`, which is the registry copy.
 *
 * @param searchParam - The list's search parameter (`search`, or `q` on the chat hub).
 */
export function resetFilterParams(
    definitions: FilterDefinition[],
    searchParam = 'search',
): Record<string, string | null> {
    return {
        ...filterValuesToParams(definitions, defaultFilterValues(definitions)),
        [searchParam]: null,
    };
}
