import { Bookmark, Check, Clock, ListFilter } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import type { ComponentProps } from 'react';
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
 * with the same two steps (pick a field, then its values). Split from `filter-bar.tsx`; only
 * the bar uses them.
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
export function FilterPopover(props: FilterMenuProps) {
    const [isOpen, setIsOpen] = useState(false);
    const [fieldKey, setFieldKey] = useState<string | null>(null);

    return (
        <Popover
            open={isOpen}
            onOpenChange={(isNextOpen) => {
                setIsOpen(isNextOpen);
                setFieldKey(null);
            }}
        >
            <div className="relative shrink-0">
                <PopoverTrigger asChild>
                    <FiltersButton activeCount={props.activeCount} />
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
                    onDone={() => setIsOpen(false)}
                />
            </PopoverContent>
        </Popover>
    );
}

/** Phones: every field, the time range included, in a bottom sheet with Clear all and Done. */
export function FilterSheet({
    onClearAll,
    ...props
}: FilterMenuProps & { onClearAll?: () => void }) {
    const { t } = useTranslation();
    const [isOpen, setIsOpen] = useState(false);
    const [fieldKey, setFieldKey] = useState<string | null>(null);

    return (
        <Drawer
            direction="bottom"
            open={isOpen}
            onOpenChange={(isNextOpen) => {
                setIsOpen(isNextOpen);
                setFieldKey(null);
            }}
        >
            <DrawerTrigger asChild>
                <FiltersButton activeCount={props.activeCount} />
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
                    {onClearAll ? (
                        <Button
                            type="button"
                            variant="ghost"
                            onClick={onClearAll}
                        >
                            {t('filterBar.clearAll')}
                        </Button>
                    ) : null}
                    <Button type="button" onClick={() => setIsOpen(false)}>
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
 * Step 1 lists the fields (searchable; a boolean toggles right there), step 2 edits the
 * picked field's value, with a Back button. Each step focuses its first control, so the
 * keyboard never lands on a control that just disappeared.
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
                            <span className="truncate text-xs text-muted-foreground">
                                {savedViewLabel(
                                    views,
                                    activeViewId,
                                    t('filterBar.customView'),
                                )}
                            </span>
                        </CommandItem>
                    ) : null}
                    {timeRange ? (
                        <CommandItem
                            value={TIME_RANGE_FIELD}
                            keywords={[t('filterBar.timeRange')]}
                            onSelect={() => onFieldKeyChange(TIME_RANGE_FIELD)}
                        >
                            <Clock aria-hidden="true" />
                            <span className="flex-1">
                                {t('filterBar.timeRange')}
                            </span>
                            <span className="truncate text-xs text-muted-foreground">
                                {timeRangeLabel(timeRange)}
                            </span>
                        </CommandItem>
                    ) : null}
                    {filters.map((filter) => {
                        const value = values[filter.key];
                        const isActive = isFilterActive(filter, value);

                        return (
                            <CommandItem
                                key={filter.key}
                                value={filter.key}
                                keywords={[filter.label]}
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
                                <span className="flex-1">{filter.label}</span>
                                {filter.type === 'boolean' ? (
                                    isActive ? (
                                        <Check aria-hidden="true" />
                                    ) : null
                                ) : (
                                    <span className="max-w-32 truncate text-xs text-muted-foreground">
                                        {valueText(filter, value, labels)}
                                    </span>
                                )}
                            </CommandItem>
                        );
                    })}
                </CommandGroup>
            </CommandList>
        </Command>
    );
}
