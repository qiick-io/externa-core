import {
    Bookmark,
    ChevronRight,
    Clock,
    ListFilter,
    Search,
} from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import type { ComponentProps, ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import {
    FieldStep,
    FilterValueEditor,
    TimeRangePanel,
    timeRangeLabel,
} from '@/components/admin/filter-bar-fields';
import type { FilterBarTimeRange } from '@/components/admin/filter-bar-fields';
import {
    SavedViewsPanel,
    savedViewLabel,
} from '@/components/admin/filter-bar-views';
import type { FilterBarView } from '@/components/admin/filter-bar-views';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Command,
    CommandEmpty,
    CommandGroup,
    CommandInput,
    CommandItem,
    CommandList,
} from '@/components/ui/command';
import {
    Drawer,
    DrawerBody,
    DrawerContent,
    DrawerDescription,
    DrawerFooter,
    DrawerHeader,
    DrawerTitle,
    DrawerTrigger,
} from '@/components/ui/drawer';
import { Input } from '@/components/ui/input';
import {
    Popover,
    PopoverAnchor,
    PopoverContent,
    PopoverTrigger,
} from '@/components/ui/popover';
import { formatWireDate, isFilterActive, optionLabel } from '@/lib/filter-bar';
import type {
    FilterDefinition,
    FilterValue,
    FilterValues,
    OptionLabels,
} from '@/lib/filter-bar';

/**
 * The Filters button and what it opens: a popover on desktop, a bottom sheet on phones, both
 * with the same two steps (pick a field, then its values), plus whatever controls the row had
 * no room for. Split from `filter-bar.tsx`; only the bar uses them.
 */

/** The time range's pseudo field in the menu, once the row has no room for its dropdown. */
const TIME_RANGE_FIELD = '__time-range';

/** The saved views' pseudo field, once the row has no room for their dropdown. */
const VIEWS_FIELD = '__saved-views';

/** Each filter's value as chip text, without the field name. */
export function useFilterValueText(): (
    definition: FilterDefinition,
    value: FilterValue | undefined,
    labels: OptionLabels,
) => string {
    const { t, i18n } = useTranslation();

    return (definition, value, labels) => {
        if (definition.type === 'custom') {
            return definition.valueText ?? '';
        }

        if (value === undefined || typeof value === 'boolean') {
            return '';
        }

        if (Array.isArray(value)) {
            return value.length > 2
                ? t('common.selectedCount', { count: value.length })
                : value
                      .map((item) => optionLabel(definition, item, labels))
                      .join(', ');
        }

        if (typeof value === 'object') {
            const format = (bound: string): string =>
                definition.type === 'dateRange'
                    ? formatWireDate(bound, i18n.language)
                    : bound;

            if (value.to === '') {
                return t('filterBar.atLeast', { value: format(value.from) });
            }

            if (value.from === '') {
                return t('filterBar.atMost', { value: format(value.to) });
            }

            return t('filterBar.between', {
                from: format(value.from),
                to: format(value.to),
            });
        }

        return definition.type === 'select'
            ? optionLabel(definition, value, labels)
            : value;
    };
}

/** The bar's search, in the row or (on the narrowest bars) at the top of the Filters menu. */
export type FilterSearchProps = {
    value: string;
    onChange: (value: string) => void;
    placeholder: string;
    maxLength: number;
    /** First use: nothing to search yet, so the field is read-only and `aria-disabled`. */
    isDisabled?: boolean;
};

/** The search field: a magnifier inside the input, the placeholder as its accessible name. */
export function FilterSearchInput({
    value,
    onChange,
    placeholder,
    maxLength,
    isDisabled = false,
}: FilterSearchProps) {
    return (
        <div className="relative min-w-0 flex-1">
            <Search
                className="pointer-events-none absolute top-1/2 left-2.5 size-4 -translate-y-1/2 text-muted-foreground"
                aria-hidden="true"
            />
            <Input
                type="search"
                value={value}
                onChange={(event) => onChange(event.target.value)}
                placeholder={placeholder}
                aria-label={placeholder}
                maxLength={maxLength}
                readOnly={isDisabled}
                aria-disabled={isDisabled || undefined}
                className="pl-8"
            />
        </div>
    );
}

export type FilterMenuProps = {
    filters: FilterDefinition[];
    values: FilterValues;
    labels: OptionLabels;
    onValueChange: (key: string, value: FilterValue | undefined) => void;
    activeCount: number;
    /** Set while the row has no room for the time range dropdown. */
    timeRange?: FilterBarTimeRange;
    /** Set while the row has no room for the views dropdown. */
    views?: FilterBarView[];
    activeViewId?: string;
    /** Set while the row has no room for the view menu: shown whole under the fields. */
    viewMenu?: ReactNode;
    /** Set while the row has no room even for the search: first in the menu, and focused. */
    search?: FilterSearchProps;
    /** Resets every filter, the search and the time range; the menu's last item. */
    onClearAll: () => void;
    /** Whether anything differs from its default; "Clear all filters" is disabled otherwise. */
    canClearAll: boolean;
    /** First use: the Filters button is `aria-disabled` (the bar keeps it from opening). */
    isDisabled?: boolean;
};

/** The bar owns whether the menu is open, so its controls stay put while it is. */
type FilterMenuOpenProps = {
    isOpen: boolean;
    onOpenChange: (isOpen: boolean) => void;
};

/** The Filters button: outline, `ListFilter` icon, the active count as a badge. */
function FiltersButton({
    activeCount,
    ...props
}: ComponentProps<typeof Button> & { activeCount: number }) {
    const { t } = useTranslation();

    return (
        <Button type="button" variant="outline" className="shrink-0" {...props}>
            <ListFilter className="size-4" aria-hidden="true" />
            {t('filterBar.filters')}
            {activeCount > 0 ? (
                <Badge variant="secondary" className="h-5 px-1.5 tabular-nums">
                    <span aria-hidden="true">{activeCount}</span>
                    <span className="sr-only">
                        {t('filterBar.activeCount', { count: activeCount })}
                    </span>
                </Badge>
            ) : null}
        </Button>
    );
}

/** Desktop: the field list and the value step in one popover under the Filters button. */
export function FilterPopover({
    isOpen,
    onOpenChange,
    ...props
}: FilterMenuProps & FilterMenuOpenProps) {
    const [fieldKey, setFieldKey] = useState<string | null>(null);

    return (
        <Popover
            open={isOpen}
            onOpenChange={(isNextOpen) => {
                onOpenChange(isNextOpen);
                setFieldKey(null);
            }}
        >
            <div className="relative shrink-0">
                <PopoverTrigger asChild>
                    <FiltersButton
                        activeCount={props.activeCount}
                        aria-disabled={props.isDisabled || undefined}
                    />
                </PopoverTrigger>
                {/* The count badge changes the button's width while the menu is open; a
                    zero-size anchor on its stable right edge keeps the popover from
                    re-measuring in a ResizeObserver loop. */}
                <PopoverAnchor className="absolute right-0 bottom-0" />
            </div>
            <PopoverContent align="end" className="w-72 p-0">
                <FilterMenuSteps
                    {...props}
                    fieldKey={fieldKey}
                    onFieldKeyChange={setFieldKey}
                    onDone={() => onOpenChange(false)}
                />
            </PopoverContent>
        </Popover>
    );
}

/** Phones: every field, the time range included, in a bottom sheet with Done. */
export function FilterSheet({
    isOpen,
    onOpenChange,
    ...props
}: FilterMenuProps & FilterMenuOpenProps) {
    const { t } = useTranslation();
    const [fieldKey, setFieldKey] = useState<string | null>(null);

    return (
        <Drawer
            direction="bottom"
            open={isOpen}
            onOpenChange={(isNextOpen) => {
                onOpenChange(isNextOpen);
                setFieldKey(null);
            }}
        >
            <DrawerTrigger asChild>
                <FiltersButton
                    activeCount={props.activeCount}
                    aria-disabled={props.isDisabled || undefined}
                />
            </DrawerTrigger>
            <DrawerContent className="inset-x-0 bottom-0 h-auto max-h-[85dvh] rounded-t-xl">
                <DrawerHeader>
                    <DrawerTitle className="text-base">
                        {t('filterBar.filters')}
                    </DrawerTitle>
                    <DrawerDescription className="sr-only">
                        {t('filterBar.sheetDescription')}
                    </DrawerDescription>
                </DrawerHeader>
                <DrawerBody className="p-0">
                    <FilterMenuSteps
                        {...props}
                        fieldKey={fieldKey}
                        onFieldKeyChange={setFieldKey}
                        onDone={() => setFieldKey(null)}
                    />
                </DrawerBody>
                <DrawerFooter className="flex-row justify-end">
                    <Button type="button" onClick={() => onOpenChange(false)}>
                        {t('filterBar.done')}
                    </Button>
                </DrawerFooter>
            </DrawerContent>
        </Drawer>
    );
}

type FilterMenuStepProps = FilterMenuProps & {
    fieldKey: string | null;
    onFieldKeyChange: (key: string | null) => void;
    onDone: () => void;
};

/**
 * Step 1 lists the fields (searchable; a boolean toggles right there), after the moved search
 * and before the moved view menu; step 2 edits the picked field's value, with a Back button.
 * Each step focuses its first control (the moved search when there is one), so the keyboard
 * never lands on a control that just disappeared.
 */
function FilterMenuSteps(props: FilterMenuStepProps) {
    const stepRef = useRef<HTMLDivElement>(null);
    const { fieldKey } = props;

    // Each step starts on its first field, so focus never stays on a control that is gone.
    useEffect(() => {
        stepRef.current
            ?.querySelector<HTMLElement>(
                'input, [data-slot="filter-step-body"] button',
            )
            ?.focus();
    }, [fieldKey]);

    return (
        <div ref={stepRef}>
            <FilterMenuStep {...props} />
        </div>
    );
}

function FilterMenuStep({
    filters,
    values,
    labels,
    onValueChange,
    timeRange,
    views,
    activeViewId,
    viewMenu,
    search,
    onClearAll,
    canClearAll,
    fieldKey,
    onFieldKeyChange,
    onDone,
}: FilterMenuStepProps) {
    const { t } = useTranslation();
    const valueText = useFilterValueText();
    const definition = filters.find((filter) => filter.key === fieldKey);

    if (fieldKey === VIEWS_FIELD && views) {
        return (
            <FieldStep
                title={t('filterBar.savedViews')}
                onBack={() => onFieldKeyChange(null)}
            >
                <SavedViewsPanel views={views} activeViewId={activeViewId} />
            </FieldStep>
        );
    }

    if (fieldKey === TIME_RANGE_FIELD && timeRange) {
        return (
            <FieldStep
                title={t('filterBar.timeRange')}
                onBack={() => onFieldKeyChange(null)}
            >
                <TimeRangePanel timeRange={timeRange} onDone={onDone} />
            </FieldStep>
        );
    }

    if (definition) {
        return (
            <FieldStep
                title={definition.label}
                onBack={() => onFieldKeyChange(null)}
            >
                <FilterValueEditor
                    definition={definition}
                    value={values[definition.key]}
                    labels={labels}
                    onChange={(value) => onValueChange(definition.key, value)}
                    onDone={onDone}
                />
            </FieldStep>
        );
    }

    return (
        <>
            {search ? (
                <div className="border-b p-2">
                    <FilterSearchInput {...search} />
                </div>
            ) : null}
            <Command
                loop
                className="bg-transparent"
                label={t('filterBar.filterBy')}
            >
                <CommandInput placeholder={t('filterBar.filterBy')} />
                <CommandList>
                    <CommandEmpty>{t('common.noResults')}</CommandEmpty>
                    <CommandGroup>
                        {views ? (
                            <CommandItem
                                value={VIEWS_FIELD}
                                keywords={[t('filterBar.savedViews')]}
                                onSelect={() => onFieldKeyChange(VIEWS_FIELD)}
                            >
                                <Bookmark aria-hidden="true" />
                                <span className="flex-1">
                                    {t('filterBar.savedViews')}
                                </span>
                                <FieldValue>
                                    {savedViewLabel(
                                        views,
                                        activeViewId,
                                        t('filterBar.customView'),
                                    )}
                                </FieldValue>
                                <ChevronRight aria-hidden="true" />
                            </CommandItem>
                        ) : null}
                        {timeRange ? (
                            <CommandItem
                                value={TIME_RANGE_FIELD}
                                keywords={[t('filterBar.timeRange')]}
                                onSelect={() =>
                                    onFieldKeyChange(TIME_RANGE_FIELD)
                                }
                            >
                                <Clock aria-hidden="true" />
                                <span className="flex-1">
                                    {t('filterBar.timeRange')}
                                </span>
                                <FieldValue>
                                    {timeRange.value === timeRange.defaultValue
                                        ? t('filterBar.defaultValue', {
                                              value: timeRangeLabel(timeRange),
                                          })
                                        : timeRangeLabel(timeRange)}
                                </FieldValue>
                                <ChevronRight aria-hidden="true" />
                            </CommandItem>
                        ) : null}
                        {filters.map((filter) => {
                            const value = values[filter.key];
                            const isActive = isFilterActive(filter, value);
                            const isBoolean = filter.type === 'boolean';

                            return (
                                <CommandItem
                                    key={filter.key}
                                    value={filter.key}
                                    keywords={[filter.label]}
                                    aria-checked={
                                        isBoolean ? isActive : undefined
                                    }
                                    onSelect={() => {
                                        if (filter.type === 'boolean') {
                                            onValueChange(filter.key, !value);
                                            onDone();

                                            return;
                                        }

                                        onFieldKeyChange(filter.key);
                                    }}
                                >
                                    {filter.icon ? (
                                        <filter.icon aria-hidden="true" />
                                    ) : null}
                                    <span className="flex-1">
                                        {filter.label}
                                    </span>
                                    {isBoolean ? (
                                        <Checkbox
                                            checked={isActive}
                                            tabIndex={-1}
                                            aria-hidden="true"
                                            className="pointer-events-none"
                                        />
                                    ) : (
                                        <>
                                            <FieldValue>
                                                {isActive
                                                    ? valueText(
                                                          filter,
                                                          value,
                                                          labels,
                                                      )
                                                    : isDefaultOn(filter, value)
                                                      ? t(
                                                            'filterBar.defaultValue',
                                                            {
                                                                value: valueText(
                                                                    filter,
                                                                    value,
                                                                    labels,
                                                                ),
                                                            },
                                                        )
                                                      : ''}
                                            </FieldValue>
                                            <ChevronRight aria-hidden="true" />
                                        </>
                                    )}
                                </CommandItem>
                            );
                        })}
                    </CommandGroup>
                </CommandList>
            </Command>
            {viewMenu ? (
                <div className="flex border-t p-2">{viewMenu}</div>
            ) : null}
            <div className="border-t p-1">
                <Button
                    type="button"
                    variant="ghost"
                    className="w-full justify-start font-normal"
                    disabled={!canClearAll}
                    onClick={onClearAll}
                >
                    {t('filterBar.clearAllFilters')}
                </Button>
            </div>
        </>
    );
}

/**
 * A field's current value, right-aligned and muted. Shown only while the field narrows the
 * list: a changed value, or a default that filters ("Open (default)").
 */
function FieldValue({ children }: { children: string }) {
    return children === '' ? null : (
        <span className="max-w-32 truncate text-xs text-muted-foreground">
            {children}
        </span>
    );
}

/** A select whose default value filters the list (Status: Open), sitting at that default. */
function isDefaultOn(
    definition: FilterDefinition,
    value: FilterValue | undefined,
): boolean {
    return (
        definition.type === 'select' &&
        definition.defaultValue !== undefined &&
        value === definition.defaultValue
    );
}
