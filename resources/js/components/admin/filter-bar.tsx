import { Search, X } from 'lucide-react';
import { useLayoutEffect, useRef, useState, useSyncExternalStore } from 'react';
import type { ReactNode, RefObject } from 'react';
import { useTranslation } from 'react-i18next';
import { TimeRangeMenu } from '@/components/admin/filter-bar-fields';
import type { FilterBarTimeRange } from '@/components/admin/filter-bar-fields';
import {
    FilterPopover,
    FilterSheet,
    useFilterValueText,
} from '@/components/admin/filter-bar-menu';
import { SavedViewsMenu } from '@/components/admin/filter-bar-views';
import type { FilterBarView } from '@/components/admin/filter-bar-views';
import { RemovableBadge } from '@/components/removable-badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { activeFilters, defaultFilterValues } from '@/lib/filter-bar';
import type {
    FilterDefinition,
    FilterValue,
    FilterValues,
    OptionLabels,
} from '@/lib/filter-bar';
import { cn } from '@/lib/utils';

export type {
    FilterBarTimePreset,
    FilterBarTimeRange,
} from '@/components/admin/filter-bar-fields';
export type { FilterBarView } from '@/components/admin/filter-bar-views';

export type FilterBarProps = {
    /** The product's saved views: a dropdown first in the row, with counts. */
    views?: FilterBarView[];
    /** The view whose filters match the URL; none reads "Custom". */
    activeViewId?: string;
    search: string;
    onSearchChange: (value: string) => void;
    searchPlaceholder: string;
    searchMaxLength?: number;
    filters?: FilterDefinition[];
    values?: FilterValues;
    /** Called with every filter's next value; turn it into a visit with `filterValuesToParams`. */
    onValuesChange?: (values: FilterValues) => void;
    timeRange?: FilterBarTimeRange;
    /** The column / view menu, last in the row (a `DropdownMenu` with a text label). */
    viewMenu?: ReactNode;
    selectedCount?: number;
    onClearSelection?: () => void;
    bulkActions?: ReactNode;
    className?: string;
};

const NARROW_QUERY = '(max-width: 639px)';

function subscribeToNarrowScreen(onChange: () => void): () => void {
    const query = window.matchMedia(NARROW_QUERY);
    query.addEventListener('change', onChange);

    return () => query.removeEventListener('change', onChange);
}

/** Below Tailwind `sm` (640px) the Filters button opens a bottom sheet instead of a popover. */
function useIsNarrowScreen(): boolean {
    return useSyncExternalStore(
        subscribeToNarrowScreen,
        () => window.matchMedia(NARROW_QUERY).matches,
        () => false,
    );
}

/**
 * Below these bar widths the last controls of the row move into the Filters menu (or sheet),
 * last first: the time range, then the views dropdown. The search always stays and takes the
 * freed space.
 */
const TIME_RANGE_MIN_WIDTH = 640;
const VIEWS_MIN_WIDTH = 480;

/**
 * The bar's own width, measured before paint and on every resize: the viewport says nothing
 * about a bar inside a narrow card. `Infinity` until measured (and in jsdom), so nothing moves.
 */
function useBarWidth(element: RefObject<HTMLElement | null>): number {
    const [width, setWidth] = useState(Number.POSITIVE_INFINITY);

    useLayoutEffect(() => {
        const bar = element.current;

        if (!bar) {
            return;
        }

        const measure = (): void =>
            setWidth(
                bar.clientWidth > 0
                    ? bar.clientWidth
                    : Number.POSITIVE_INFINITY,
            );
        measure();

        if (typeof ResizeObserver === 'undefined') {
            return;
        }

        const observer = new ResizeObserver(measure);
        observer.observe(bar);

        return () => observer.disconnect();
    }, [element]);

    return width;
}

/**
 * The compact filter bar of a list page (docs/list-page.md, "Filter bar"): ONE row of
 * controls in a fixed order the product cannot change: the search (always first, the only
 * growing element), the saved views dropdown ("Unresolved 9", "Custom" once the filters are
 * edited), a Filters button, one time range dropdown and an optional view menu; the active
 * filters as removable chips on a line of their own, only while there are any, with "Clear
 * all". The Filters button opens a searchable menu: pick a field, then its values. On a
 * narrow bar the last controls move into that menu, last first: the time range below 640px,
 * the views below 480px; the search keeps the freed space. Phones get a bottom sheet, and
 * only the chips scroll sideways. Never a wrapping row of buttons.
 *
 * Controlled and server-driven: the product declares the filters, owns their values (parse
 * them with `parseFilterValues`) and turns changes into a visit (`useFilterBarVisit`). While
 * rows are selected the row becomes the selection bar.
 *
 * @param props - See {@link FilterBarProps}.
 */
export function FilterBar({
    views,
    activeViewId,
    search,
    onSearchChange,
    searchPlaceholder,
    searchMaxLength = 255,
    filters = [],
    values = {},
    onValuesChange,
    timeRange,
    viewMenu,
    selectedCount = 0,
    onClearSelection,
    bulkActions,
    className,
}: FilterBarProps) {
    const { t } = useTranslation();
    const isNarrow = useIsNarrowScreen();
    const barRef = useRef<HTMLDivElement>(null);
    const barWidth = useBarWidth(barRef);
    const hasViews = views !== undefined && views.length > 0;
    const isTimeRangeInRow =
        Boolean(timeRange) && barWidth >= TIME_RANGE_MIN_WIDTH;
    const isViewsInRow = hasViews && barWidth >= VIEWS_MIN_WIDTH;
    // A Map kept for the component's life; picking an option adds its label.
    const [labels] = useState<OptionLabels>(() => new Map());
    const active = activeFilters(filters, values);
    const hasSelection = selectedCount > 0;

    const setValue = (key: string, value: FilterValue | undefined): void => {
        onValuesChange?.({ ...values, [key]: value });
    };
    const removeFilter = (key: string): void =>
        setValue(key, defaultFilterValues(filters)[key]);
    const clearAll = (): void =>
        onValuesChange?.({ ...values, ...resetValues(filters, active) });

    const menu = {
        filters,
        values,
        labels: labels,
        onValueChange: setValue,
        activeCount: active.length,
        // The controls the row has no room for become the first fields of the menu.
        timeRange: isTimeRangeInRow ? undefined : timeRange,
        views: isViewsInRow ? undefined : views,
        activeViewId,
    };

    return (
        <div
            ref={barRef}
            data-slot="filter-bar"
            className={cn('flex min-w-0 flex-1 flex-col gap-2', className)}
        >
            <div className="flex min-w-0 flex-nowrap items-center gap-2">
                {hasSelection ? (
                    <>
                        <Button
                            type="button"
                            variant="ghost"
                            className="shrink-0"
                            onClick={onClearSelection}
                        >
                            <X className="size-4" aria-hidden="true" />
                            {t('common.selectedCount', {
                                count: selectedCount,
                            })}
                        </Button>
                        {bulkActions ? (
                            <div className="flex min-w-0 flex-1 flex-nowrap items-center gap-2 overflow-x-auto">
                                {bulkActions}
                            </div>
                        ) : null}
                    </>
                ) : (
                    <>
                        <div className="relative min-w-0 flex-1">
                            <Search
                                className="pointer-events-none absolute top-1/2 left-2.5 size-4 -translate-y-1/2 text-muted-foreground"
                                aria-hidden="true"
                            />
                            <Input
                                type="search"
                                value={search}
                                onChange={(event) =>
                                    onSearchChange(event.target.value)
                                }
                                placeholder={searchPlaceholder}
                                aria-label={searchPlaceholder}
                                maxLength={searchMaxLength}
                                className="pl-8"
                            />
                        </div>
                        {isViewsInRow && views ? (
                            <SavedViewsMenu
                                views={views}
                                activeViewId={activeViewId}
                            />
                        ) : null}
                        {filters.length > 0 ||
                        (timeRange && !isTimeRangeInRow) ||
                        (hasViews && !isViewsInRow) ? (
                            isNarrow ? (
                                <FilterSheet
                                    {...menu}
                                    onClearAll={
                                        active.length > 0 ? clearAll : undefined
                                    }
                                />
                            ) : (
                                <FilterPopover {...menu} />
                            )
                        ) : null}
                        {timeRange && isTimeRangeInRow ? (
                            <TimeRangeMenu timeRange={timeRange} />
                        ) : null}
                        {viewMenu}
                    </>
                )}
            </div>
            {active.length > 0 && !hasSelection ? (
                <div
                    role="group"
                    aria-label={t('filterBar.activeFilters')}
                    className="-m-1 flex min-w-0 flex-nowrap items-center gap-2 overflow-x-auto p-1 sm:flex-wrap sm:overflow-visible"
                >
                    {active.map((definition) => (
                        <FilterChip
                            key={definition.key}
                            definition={definition}
                            value={values[definition.key]}
                            labels={labels}
                            onRemove={() => removeFilter(definition.key)}
                        />
                    ))}
                    <Button
                        type="button"
                        variant="ghost"
                        size="sm"
                        className="shrink-0"
                        onClick={clearAll}
                    >
                        {t('filterBar.clearAll')}
                    </Button>
                </div>
            ) : null}
        </div>
    );
}

/** The given filters back at their defaults. */
function resetValues(
    filters: FilterDefinition[],
    toReset: FilterDefinition[],
): FilterValues {
    const defaults = defaultFilterValues(filters);

    return Object.fromEntries(
        toReset.map((definition) => [definition.key, defaults[definition.key]]),
    );
}

function FilterChip({
    definition,
    value,
    labels,
    onRemove,
}: {
    definition: FilterDefinition;
    value: FilterValue | undefined;
    labels: OptionLabels;
    onRemove: () => void;
}) {
    const { t } = useTranslation();
    const valueText = useFilterValueText()(definition, value, labels);

    return (
        <span className="shrink-0">
            <RemovableBadge
                removeLabel={t('filterBar.remove', {
                    filter: valueText
                        ? `${definition.label}: ${valueText}`
                        : definition.label,
                })}
                onRemove={onRemove}
            >
                {valueText ? (
                    <>
                        <span className="text-muted-foreground">
                            {definition.label}:
                        </span>
                        <span className="max-w-48 truncate">{valueText}</span>
                    </>
                ) : (
                    definition.label
                )}
            </RemovableBadge>
        </span>
    );
}
