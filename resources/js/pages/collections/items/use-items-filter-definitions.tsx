import { useTranslation } from 'react-i18next';
import { ItemFiltersBuilder } from '@/pages/collections/items/item-filters-builder';
import type { FilterRule } from '@/lib/item-list-filters';
import type { FilterDefinition } from '@/lib/filter-bar';
import type { CollectionFieldRow } from '@/types';

type UseItemsFilterDefinitionsOptions = {
    fields: CollectionFieldRow[];
    rules: FilterRule[];
    onChangeRules: (rules: FilterRule[]) => void;
    onApply: () => void;
    onClear: () => void;
    hasAdvancedFilters: boolean;
    versioningEnabled: boolean;
    hasDraftFilter: boolean;
    approvalsRequired: boolean;
    inReviewFilter: boolean;
    visit: (overrides: { has_draft?: boolean; in_review?: boolean }) => void;
};

/**
 * The items list's two Filters fields: the advanced rule builder and the trash flag.
 * Kept out of the page so the page stays inside the fleet's file-size limit.
 */
export function useItemsFilterDefinitions({
    fields,
    rules,
    onChangeRules,
    onApply,
    onClear,
    hasAdvancedFilters,
    versioningEnabled,
    hasDraftFilter,
    approvalsRequired,
    inReviewFilter,
    visit,
}: UseItemsFilterDefinitionsOptions): FilterDefinition[] {
    const { t } = useTranslation();

    return [
        {
            key: 'advanced',
            label: t('collections.itemsList.advancedFilters'),
            type: 'custom',
            fromQuery: () => (hasAdvancedFilters ? true : undefined),
            toParams: () => ({}),
            valueText: t('collections.itemsList.filtersApplied'),
            editor: (onDone) => (
                <ItemFiltersBuilder
                    fields={fields}
                    rules={rules}
                    onChange={onChangeRules}
                    onApply={() => {
                        onApply();
                        onDone();
                    }}
                    onClear={() => {
                        onClear();
                        onDone();
                    }}
                    showHasDraft={versioningEnabled}
                    hasDraft={hasDraftFilter}
                    onHasDraftChange={(value) => {
                        visit({ has_draft: value });
                        onDone();
                    }}
                    showInReview={approvalsRequired}
                    inReview={inReviewFilter}
                    onInReviewChange={(value) => {
                        visit({ in_review: value });
                        onDone();
                    }}
                />
            ),
        },
        {
            key: 'trashed',
            label: t('collections.itemsList.trash'),
            type: 'boolean',
            queryValue: 'true',
        },
    ];
}
