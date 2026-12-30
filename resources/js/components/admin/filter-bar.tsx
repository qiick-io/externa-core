import { SearchX, X } from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { useLayoutEffect, useRef, useState, useSyncExternalStore } from 'react';
import type {
    KeyboardEvent,
    ReactNode,
    RefObject,
    SyntheticEvent,
} from 'react';
import { useTranslation } from 'react-i18next';
import { TimeRangeMenu } from '@/components/admin/filter-bar-fields';
import type { FilterBarTimeRange } from '@/components/admin/filter-bar-fields';
import {
    FilterPopover,
    FilterSearchInput,
    FilterSheet,
    useFilterValueText,
} from '@/components/admin/filter-bar-menu';
import { SavedViewsMenu } from '@/components/admin/filter-bar-views';
import type { FilterBarView } from '@/components/admin/filter-bar-views';
import { PageEmptyState } from '@/components/admin/page-empty-state';
import { RemovableBadge } from '@/components/removable-badge';
import { Button } from '@/components/ui/button';
import { cn } from '@/lib/utils';
import {
    activeFilters,
    defaultFilterValues,
    filterBarOverflowCount,
} from '../../lib/filter-bar';
import type {
    FilterDefinition,
    FilterValue,
    FilterValues,
    OptionLabels,
} from '../../lib/filter-bar';

export type {
    FilterBarTimePreset,
    FilterBarTimeRange,
} from '@/components/admin/filter-bar-fields';
export type { FilterBarView } from '@/components/admin/filter-bar-views';

/** One action on the selected rows. Data, not markup, so every selection bar looks the same. */
export type FilterBarBulkAction = {
    /** Unique in the bar; `data-test` is `bulk-<id>`. */
    id: string;
    label: string;
    icon: LucideIcon;
    onSelect: () => void;
    /** Deletes, or cannot be undone. Rejecting or ignoring an item is not destructive. */
    isDestructive?: boolean;
    isDisabled?: boolean;
};

export type FilterBarProps = {
    /** The product's saved views: a dropdown right after the search, with counts. */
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
    /** The column / view menu, just before Filters (a `DropdownMenu` with a text label). */
    viewMenu?: ReactNode;
    /**
     * Resets every filter, the search and the time range to their defaults in ONE visit
     * ("Clear all" under the chips and "Clear all filters" in the menu). Without it the bar
     * calls `onValuesChange`, `onSearchChange` and `timeRange.onPresetChange` one by one.
     */
    onClearAll?: () => void;
    /** How many view menu settings differ from their defaults (hidden columns, …): counted on Filters while the menu sits inside it. */
    viewMenuActiveCount?: number;
    /**
     * First use: the resource has never had a record, so no control can change the result. The
     * bar keeps its layout (never hide it: the page would jump when the first record arrives)
     * and every control is `aria-disabled`: focusable and announced, but it neither opens nor
     * types. Give the `viewMenu` trigger `aria-disabled` too. Never set it when the filters just
     * match nothing: that state keeps every control enabled (see `FilterBarNoResults`).
     */
    isDisabled?: boolean;
    selectedCount?: number;
    onClearSelection?: () => void;
    /** The actions on the selected rows, the most used first and destructive ones last. */
    bulkActions?: FilterBarBulkAction[];
    /** The product's AI control for the selection ("Ask AI"), before the actions. Nothing else goes here (F63). */
    bulkAiAction?: ReactNode;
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

/** The narrowest the search gets in the row before it moves into the Filters menu too. */
const SEARCH_MIN_WIDTH = 160;

/** The row's `gap-2`. */
const ROW_GAP = 8;

/** Spare room a moved control needs before it comes back: no flicker at the edge. */
const RETURN_SLACK = 24;

/** The Filters button's width until it has been measured (it is not shown with nothing in it). */
const FILTERS_FALLBACK_WIDTH = 96;

/** Keys that press a button or open a menu; Tab still moves through the disabled bar. */
const ACTIVATION_KEYS = new Set(['Enter', ' ', 'ArrowDown', 'ArrowUp']);

/** The controls between the search and Filters, left to right; they move right to left. */
type OverflowControl = 'views' | 'timeRange' | 'viewMenu';

/** A row control's wrapper, found by its `data-overflow` name ('filters' for Filters). */
function rowElement(
    bar: HTMLElement,
    name: OverflowControl | 'filters',
): HTMLElement | null {
    return bar.querySelector<HTMLElement>(`[data-overflow="${name}"]`);
}

/**
 * How many of `controls` (and then the search) sit in the Filters menu, from the bar's own
 * width: the viewport says nothing about a bar inside a narrow card. Each control's width is
 * remembered from when it was last in the row, so a moved control knows what it needs to come
 * back. Measured before paint and on every resize of the bar or a control; nothing moves while
 * `isFrozen` (the Filters menu is open) or before the bar has a width (jsdom).
 *
 * When a move removes the focused element (a control, its open dropdown, the search), focus
 * goes to the Filters button instead of the page.
 */
function useOverflowCount(
    barRef: RefObject<HTMLDivElement | null>,
    controls: OverflowControl[],
    hasFilters: boolean,
    isFrozen: boolean,
): number {
    const [overflowCount, setOverflowCount] = useState(0);
    const widths = useRef<Partial<Record<OverflowControl, number>>>({});
    const filtersWidth = useRef(FILTERS_FALLBACK_WIDTH);
    const focusBeforeMove = useRef<Element | null>(null);
    const controlKey = controls.join(' ');

    useLayoutEffect(() => {
        const focused = focusBeforeMove.current;
        focusBeforeMove.current = null;

        if (focused && !focused.isConnected && barRef.current) {
            rowElement(barRef.current, 'filters')
                ?.querySelector('button')
                ?.focus();
        }
    }, [overflowCount, barRef]);

    useLayoutEffect(() => {
        const bar = barRef.current;

        if (!bar || isFrozen) {
            return;
        }

        // Rebuilt from the key: `controls` is a new array on every render.
        const rowControls = controlKey
            .split(' ')
            .filter(Boolean) as OverflowControl[];

        const measure = (): void => {
            for (const control of rowControls) {
                const element = rowElement(bar, control);

                if (element) {
                    widths.current[control] = element.offsetWidth;
                }
            }

            const filtersElement = rowElement(bar, 'filters');

            if (filtersElement) {
                filtersWidth.current = filtersElement.offsetWidth;
            }

            if (bar.clientWidth === 0) {
                return;
            }

            const nextCount = filterBarOverflowCount({
                barWidth: bar.clientWidth,
                searchMinWidth: SEARCH_MIN_WIDTH,
                filtersWidth: filtersWidth.current,
                hasFilters,
                controlWidths: rowControls.map(
                    (control) => widths.current[control] ?? 0,
                ),
                gap: ROW_GAP,
                currentCount: overflowCount,
                returnSlack: RETURN_SLACK,
            });

            if (nextCount !== overflowCount) {
                focusBeforeMove.current = document.activeElement;
                setOverflowCount(nextCount);
            }
        };
        measure();

        if (typeof ResizeObserver === 'undefined') {
            return;
        }

        const observer = new ResizeObserver(measure);
        observer.observe(bar);
        bar.querySelectorAll('[data-overflow]').forEach((element) =>
            observer.observe(element),
        );

        return () => observer.disconnect();
    }, [barRef, controlKey, hasFilters, isFrozen, overflowCount]);

    return overflowCount;
}

/**
 * The compact filter bar of a list page (docs/list-page.md, "Filter bar"): ONE row in a fixed
 * order the product cannot change: the search on the left (the only growing element), then,
 * right-aligned, the saved views dropdown ("Unresolved 9", "Custom" once the filters are
 * edited), one time range dropdown, an optional view menu and the Filters button, always
 * last. The active filters show as removable chips on a line of their own, only while there
 * are any, with "Clear all". Filters opens a searchable menu: pick a field, then its values.
 *
 * Priority+ overflow: as the bar narrows, the control next to Filters moves into its menu, one
 * at a time (view menu, time range, views), each with its whole UI; when only the search and
 * Filters are left and still do not fit, the search moves in too, at the top of the menu. The
 * badge counts the moved controls' non-default values with the filters. Phones get a bottom
 * sheet, and only the chips scroll sideways. Never a wrapping row of buttons.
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
    onClearAll,
    viewMenu,
    viewMenuActiveCount = 0,
    isDisabled = false,
    selectedCount = 0,
    onClearSelection,
    bulkActions = [],
    bulkAiAction,
    className,
}: FilterBarProps) {
    const { t } = useTranslation();
    const isNarrow = useIsNarrowScreen();
    const [isMenuOpen, setIsMenuOpen] = useState(false);
    const barRef = useRef<HTMLDivElement>(null);
    const hasViews = views !== undefined && views.length > 0;
    const controls: OverflowControl[] = [];

    if (hasViews) {
        controls.push('views');
    }

    if (timeRange) {
        controls.push('timeRange');
    }

    if (viewMenu) {
        controls.push('viewMenu');
    }

    const [announcement, setAnnouncement] = useState('');
    const hasSelection = selectedCount > 0;
    const selectedText = t('dataTable.selectedRows', { count: selectedCount });

    // The count takes over the live region: an older message must not be read again after it.
    if (hasSelection && announcement !== '') {
        setAnnouncement('');
    }

    const overflowCount = useOverflowCount(
        barRef,
        controls,
        filters.length > 0,
        isMenuOpen || hasSelection,
    );
    const movedControls = new Set(
        controls.slice(Math.max(0, controls.length - overflowCount)),
    );
    const isSearchMoved = overflowCount > controls.length;
    const isInRow = (control: OverflowControl): boolean =>
        controls.includes(control) && !movedControls.has(control);
    // A Map kept for the component's life; picking an option adds its label.
    const [labels] = useState<OptionLabels>(() => new Map());
    const active = activeFilters(filters, values);
    const movedActiveCount =
        (movedControls.has('timeRange') &&
        timeRange?.defaultValue !== undefined &&
        timeRange.value !== timeRange.defaultValue
            ? 1
            : 0) +
        (movedControls.has('viewMenu') ? viewMenuActiveCount : 0) +
        (isSearchMoved && search !== '' ? 1 : 0);

    const setValue = (key: string, value: FilterValue | undefined): void => {
        onValuesChange?.({ ...values, [key]: value });
    };
    const removeFilter = (key: string): void =>
        setValue(key, defaultFilterValues(filters)[key]);
    const isTimeRangeChanged =
        timeRange?.defaultValue !== undefined &&
        timeRange.value !== timeRange.defaultValue;
    const canClearAll =
        active.length > 0 || search !== '' || isTimeRangeChanged;
    // Read by screen readers after a clear: the chips vanish and the menu closes silently.
    const clearAll = (): void => {
        if (onClearAll) {
            onClearAll();
        } else {
            onValuesChange?.({ ...values, ...resetValues(filters, active) });

            if (search !== '') {
                onSearchChange('');
            }

            if (isTimeRangeChanged && timeRange.defaultValue !== undefined) {
                timeRange.onPresetChange(timeRange.defaultValue);
            }
        }

        setIsMenuOpen(false);
        setAnnouncement(t('filterBar.cleared'));

        if (barRef.current) {
            rowElement(barRef.current, 'filters')
                ?.querySelector('button')
                ?.focus();
        }
    };
    const searchProps = {
        value: search,
        onChange: onSearchChange,
        placeholder: searchPlaceholder,
        maxLength: searchMaxLength,
        isDisabled,
    };
    // `aria-disabled` keeps a control focusable, so the bar swallows what would open it, in the
    // capture phase before Radix sees it; this also covers the product's own view menu.
    const blockWhileDisabled = (event: SyntheticEvent): void => {
        if (isDisabled) {
            event.preventDefault();
            event.stopPropagation();
        }
    };

    const menu = {
        filters,
        values,
        labels: labels,
        onValueChange: setValue,
        activeCount: active.length + movedActiveCount,
        // The controls the row has no room for become parts of the menu.
        views: movedControls.has('views') ? views : undefined,
        activeViewId,
        timeRange: movedControls.has('timeRange') ? timeRange : undefined,
        viewMenu: movedControls.has('viewMenu') ? viewMenu : undefined,
        search: isSearchMoved ? searchProps : undefined,
        isOpen: isMenuOpen,
        onOpenChange: setIsMenuOpen,
        onClearAll: clearAll,
        canClearAll,
        isDisabled,
    };

    return (
        <div
            ref={barRef}
            data-slot="filter-bar"
            className={cn('flex min-w-0 flex-1 flex-col gap-2', className)}
        >
            <div
                className={cn(
                    'flex min-w-0 flex-nowrap items-center justify-end gap-2',
                    isDisabled &&
                        '[&_[aria-disabled=true]]:cursor-not-allowed [&_button[aria-disabled=true]]:opacity-50',
                )}
                onPointerDownCapture={blockWhileDisabled}
                onClickCapture={blockWhileDisabled}
                onKeyDownCapture={(event: KeyboardEvent) => {
                    if (ACTIVATION_KEYS.has(event.key)) {
                        blockWhileDisabled(event);
                    }
                }}
            >
                {hasSelection ? (
                    <>
                        <Button
                            type="button"
                            variant="ghost"
                            className="mr-auto shrink-0"
                            aria-label={`${selectedText}, ${t('picker.clearSelection')}`}
                            onClick={onClearSelection}
                        >
                            <X className="size-4" aria-hidden="true" />
                            {selectedText}
                        </Button>
                        <div className="flex min-w-0 flex-1 flex-nowrap items-center gap-2 overflow-x-auto">
                            {bulkAiAction}
                            {bulkActions.map(
                                ({
                                    id,
                                    label,
                                    icon: Icon,
                                    onSelect,
                                    isDestructive = false,
                                    isDisabled: isActionDisabled = false,
                                }) => (
                                    <Button
                                        key={id}
                                        type="button"
                                        variant={
                                            isDestructive
                                                ? 'destructive-outline'
                                                : 'outline'
                                        }
                                        disabled={isActionDisabled}
                                        data-test={`bulk-${id}`}
                                        onClick={onSelect}
                                    >
                                        <Icon
                                            className="size-4"
                                            aria-hidden="true"
                                        />
                                        {label}
                                    </Button>
                                ),
                            )}
                        </div>
                    </>
                ) : (
                    <>
                        {isSearchMoved ? null : (
                            <FilterSearchInput {...searchProps} />
                        )}
                        {isInRow('views') && views ? (
                            <div data-overflow="views" className="shrink-0">
                                <SavedViewsMenu
                                    views={views}
                                    activeViewId={activeViewId}
                                    isDisabled={isDisabled}
                                />
                            </div>
                        ) : null}
                        {isInRow('timeRange') && timeRange ? (
                            <div data-overflow="timeRange" className="shrink-0">
                                <TimeRangeMenu
                                    timeRange={timeRange}
                                    isDisabled={isDisabled}
                                />
                            </div>
                        ) : null}
                        {isInRow('viewMenu') ? (
                            <div data-overflow="viewMenu" className="shrink-0">
                                {viewMenu}
                            </div>
                        ) : null}
                        {filters.length > 0 || overflowCount > 0 ? (
                            <div data-overflow="filters" className="shrink-0">
                                {isNarrow ? (
                                    <FilterSheet {...menu} />
                                ) : (
                                    <FilterPopover {...menu} />
                                )}
                            </div>
                        ) : null}
                    </>
                )}
            </div>
            <div role="status" className="sr-only">
                {hasSelection ? selectedText : announcement}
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

/**
 * The table's empty state while the filters, the search or the time range match nothing
 * (docs/list-page.md, "Empty list"): it replaces the table under the bar, which stays as it is
 * with every control enabled. It offers "Clear all filters" (pass the bar's `onClearAll`, or
 * nothing while every filter is at its default) and, on a page with a time range, suggests
 * widening it. The title is a live status, so screen readers hear it after a filter change.
 */
export function FilterBarNoResults({
    onClearAll,
    hasTimeRange = false,
    className,
}: {
    onClearAll?: () => void;
    hasTimeRange?: boolean;
    className?: string;
}) {
    const { t } = useTranslation();

    return (
        <PageEmptyState
            icon={SearchX}
            title={<span role="status">{t('filterBar.noResultsTitle')}</span>}
            description={t(
                hasTimeRange
                    ? 'filterBar.noResultsWidenRange'
                    : 'filterBar.noResultsDescription',
            )}
            action={
                onClearAll ? (
                    <Button type="button" onClick={onClearAll}>
                        {t('filterBar.clearAllFilters')}
                    </Button>
                ) : undefined
            }
            className={className}
        />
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
