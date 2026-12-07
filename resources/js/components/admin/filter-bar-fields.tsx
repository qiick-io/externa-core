import { ArrowLeft, Check, Clock } from 'lucide-react';
import { useEffect, useState } from 'react';
import type { FormEvent, ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { DateRangePicker } from '@/components/admin/date-range-picker';
import type { DateRangeValue } from '@/components/admin/date-range-picker';
import { UserAvatar } from '@/components/admin/user-avatar';
import { Button } from '@/components/ui/button';
import {
    Command,
    CommandEmpty,
    CommandGroup,
    CommandInput,
    CommandItem,
    CommandList,
    CommandSeparator,
} from '@/components/ui/command';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Popover,
    PopoverAnchor,
    PopoverContent,
    PopoverTrigger,
} from '@/components/ui/popover';
import { formatWireDate, optionLabelKey } from '@/lib/filter-bar';
import type {
    FilterDefinition,
    FilterOption,
    FilterRangeValue,
    FilterValue,
    OptionLabels,
} from '@/lib/filter-bar';
import { cn } from '@/lib/utils';

/**
 * The value steps of the filter bar's menu (one per filter type) and its time range
 * dropdown. Split from `filter-bar.tsx` to keep both files readable; only the bar uses them.
 */

/** One product-defined preset of the time range dropdown ("1h" labelled "Last hour"). */
export type FilterBarTimePreset = { value: string; label: string };

/** The single time range control of a list: product presets plus a custom from–to range. */
export type FilterBarTimeRange = {
    presets: FilterBarTimePreset[];
    /** The active preset's `value`, or `'custom'` while `customRange` applies. */
    value: string;
    /**
     * The preset the list starts on. Any other range counts on the Filters badge while the
     * time range sits in the Filters menu; without it the time range never counts.
     */
    defaultValue?: string;
    /** The custom range as `DateRangePicker` wire strings (local time with `withTime`). */
    customRange: DateRangeValue;
    onPresetChange: (preset: string) => void;
    onCustomRangeChange: (range: DateRangeValue) => void;
    /** Adds start and end times to the custom range. */
    withTime?: boolean;
    min?: Date;
    max?: Date;
};

export function FieldStep({
    title,
    onBack,
    children,
}: {
    title: string;
    onBack: () => void;
    children: ReactNode;
}) {
    const { t } = useTranslation();

    return (
        <div className="flex flex-col">
            <div className="flex items-center gap-1 border-b p-1">
                <Button
                    type="button"
                    variant="ghost"
                    size="icon-sm"
                    aria-label={t('filterBar.back')}
                    onClick={onBack}
                >
                    <ArrowLeft aria-hidden="true" />
                </Button>
                <span className="text-sm font-medium">{title}</span>
            </div>
            <div data-slot="filter-step-body">{children}</div>
        </div>
    );
}

/** The value step of one field, by its type. */
export function FilterValueEditor({
    definition,
    value,
    labels,
    onChange,
    onDone,
}: {
    definition: FilterDefinition;
    value: FilterValue | undefined;
    labels: OptionLabels;
    onChange: (value: FilterValue | undefined) => void;
    onDone: () => void;
}) {
    switch (definition.type) {
        case 'select':
        case 'multiSelect':
        case 'user':
            return (
                <OptionsEditor
                    definition={definition}
                    value={value}
                    labels={labels}
                    onChange={onChange}
                    onDone={onDone}
                />
            );
        case 'text':
            return (
                <TextEditor
                    label={definition.label}
                    placeholder={definition.placeholder}
                    value={typeof value === 'string' ? value : ''}
                    onApply={(text) => {
                        onChange(text.trim() || undefined);
                        onDone();
                    }}
                />
            );
        case 'numberRange':
            return (
                <NumberRangeEditor
                    definition={definition}
                    value={isRange(value) ? value : { from: '', to: '' }}
                    onApply={(range) => {
                        onChange(range);
                        onDone();
                    }}
                />
            );
        case 'dateRange':
            return (
                <DateRangeEditor
                    label={definition.label}
                    withTime={definition.withTime}
                    value={isRange(value) ? value : { from: '', to: '' }}
                    onChange={(range) => {
                        onChange(range);
                        onDone();
                    }}
                />
            );
        case 'custom':
            return <>{definition.editor(onDone)}</>;
        default:
            return null;
    }
}

function isRange(value: FilterValue | undefined): value is FilterRangeValue {
    return typeof value === 'object' && !Array.isArray(value);
}

/** Select, multi-select and user values: a searchable list; a loader is asked as you type. */
function OptionsEditor({
    definition,
    value,
    labels,
    onChange,
    onDone,
}: {
    definition: Extract<
        FilterDefinition,
        { type: 'select' | 'multiSelect' | 'user' }
    >;
    value: FilterValue | undefined;
    labels: OptionLabels;
    onChange: (value: FilterValue | undefined) => void;
    onDone: () => void;
}) {
    const { t } = useTranslation();
    const loadOptions =
        definition.type === 'select' ? undefined : definition.loadOptions;
    const [query, setQuery] = useState('');
    const [loaded, setLoaded] = useState<FilterOption[] | null>(null);
    const options = loaded ?? definition.options ?? [];
    const selected = Array.isArray(value)
        ? value
        : typeof value === 'string'
          ? [value]
          : [];
    const isMultiple = definition.type !== 'select';
    const searchLabel = t('filterBar.searchField', {
        field: definition.label,
    });

    useEffect(() => {
        if (!loadOptions) {
            return;
        }

        let isCurrent = true;
        // Typing pauses for 200ms before the loader runs, like the list search.
        const timer = window.setTimeout(() => {
            void loadOptions(query).then((results) => {
                if (isCurrent) {
                    setLoaded(results);
                }
            });
        }, 200);

        return () => {
            isCurrent = false;
            window.clearTimeout(timer);
        };
    }, [loadOptions, query]);

    const pick = (option: FilterOption): void => {
        labels.set(optionLabelKey(definition.key, option.value), option.label);

        if (!isMultiple) {
            onChange(option.value);
            onDone();

            return;
        }

        onChange(
            selected.includes(option.value)
                ? selected.filter((item) => item !== option.value)
                : [...selected, option.value],
        );
    };

    return (
        <Command
            loop
            className="bg-transparent"
            shouldFilter={!loadOptions}
            label={searchLabel}
        >
            <CommandInput
                placeholder={searchLabel}
                value={query}
                onValueChange={setQuery}
            />
            <CommandList>
                <CommandEmpty>{t('common.noResults')}</CommandEmpty>
                <CommandGroup>
                    {options.map((option) => {
                        const isSelected = selected.includes(option.value);

                        return (
                            <CommandItem
                                key={option.value}
                                value={option.value}
                                keywords={[option.label]}
                                data-checked={isSelected || undefined}
                                onSelect={() => pick(option)}
                            >
                                <OptionLead
                                    definition={definition}
                                    option={option}
                                />
                                <span className="flex-1 truncate">
                                    {option.label}
                                </span>
                                <Check
                                    aria-hidden="true"
                                    className={cn(!isSelected && 'invisible')}
                                />
                                <span className="sr-only">
                                    {isSelected ? t('filterBar.selected') : ''}
                                </span>
                            </CommandItem>
                        );
                    })}
                </CommandGroup>
                {isMultiple && selected.length > 0 ? (
                    <>
                        <CommandSeparator />
                        <CommandGroup>
                            <CommandItem
                                value="__clear"
                                onSelect={() => onChange(undefined)}
                                className="justify-center"
                            >
                                {t('common.clearFilters')}
                            </CommandItem>
                        </CommandGroup>
                    </>
                ) : null}
            </CommandList>
        </Command>
    );
}

function OptionLead({
    definition,
    option,
}: {
    definition: FilterDefinition;
    option: FilterOption;
}) {
    if (option.icon) {
        return <option.icon className="size-4 text-muted-foreground" />;
    }

    if (definition.type === 'user') {
        // Externa's UserAvatar takes an AdminUserRow-shaped user, not the registry's
        // generic id/name props; the numeric id only picks a deterministic swatch.
        return (
            <UserAvatar
                user={{
                    id: Number.parseInt(option.value, 10) || 0,
                    first_name: option.label,
                    last_name: null,
                    email: '',
                    avatar: option.imageUrl,
                }}
                size="sm"
            />
        );
    }

    return null;
}

function TextEditor({
    label,
    placeholder,
    value,
    onApply,
}: {
    label: string;
    placeholder?: string;
    value: string;
    onApply: (text: string) => void;
}) {
    const { t } = useTranslation();
    const [text, setText] = useState(value);

    return (
        <form
            className="flex flex-col gap-2 p-3"
            onSubmit={(event: FormEvent) => {
                event.preventDefault();
                onApply(text);
            }}
        >
            <Input
                value={text}
                onChange={(event) => setText(event.target.value)}
                placeholder={placeholder}
                aria-label={label}
                maxLength={255}
            />
            <Button type="submit" className="self-end">
                {t('filterBar.apply')}
            </Button>
        </form>
    );
}

function NumberRangeEditor({
    definition,
    value,
    onApply,
}: {
    definition: Extract<FilterDefinition, { type: 'numberRange' }>;
    value: FilterRangeValue;
    onApply: (range: FilterRangeValue) => void;
}) {
    const { t } = useTranslation();
    const [range, setRange] = useState(value);
    const bounds = { min: definition.min, max: definition.max };

    return (
        <form
            className="flex flex-col gap-3 p-3"
            onSubmit={(event: FormEvent) => {
                event.preventDefault();
                onApply(range);
            }}
        >
            <div className="grid grid-cols-2 gap-2">
                {(['from', 'to'] as const).map((bound) => (
                    <div key={bound} className="grid gap-1.5">
                        <Label htmlFor={`filter-${definition.key}-${bound}`}>
                            {t(`filterBar.${bound}`)}
                        </Label>
                        <Input
                            id={`filter-${definition.key}-${bound}`}
                            type="number"
                            inputMode="decimal"
                            {...bounds}
                            value={range[bound]}
                            onChange={(event) =>
                                setRange({
                                    ...range,
                                    [bound]: event.target.value,
                                })
                            }
                        />
                    </div>
                ))}
            </div>
            <Button type="submit" className="self-end">
                {t('filterBar.apply')}
            </Button>
        </form>
    );
}

function DateRangeEditor({
    label,
    withTime,
    value,
    onChange,
}: {
    label: string;
    withTime?: boolean;
    value: FilterRangeValue;
    onChange: (range: FilterRangeValue) => void;
}) {
    const { t } = useTranslation();

    return (
        <div className="p-3">
            <DateRangePicker
                value={value}
                onChange={onChange}
                placeholder={t('filterBar.pickDates')}
                clearLabel={t('common.clearFilters')}
                aria-label={label}
                withTime={withTime}
            />
        </div>
    );
}

/** What the time range control shows: the preset's label, or the custom range. */
export function timeRangeLabel(timeRange: FilterBarTimeRange): string {
    return (
        timeRange.presets.find((preset) => preset.value === timeRange.value)
            ?.label ?? ''
    );
}

/** Desktop: the one time range dropdown of the row. */
export function TimeRangeMenu({
    timeRange,
    isDisabled = false,
}: {
    timeRange: FilterBarTimeRange;
    /** First use: `aria-disabled` (the bar keeps it from opening). */
    isDisabled?: boolean;
}) {
    const { t, i18n } = useTranslation();
    const [isOpen, setIsOpen] = useState(false);
    const isCustom = timeRange.value === 'custom';
    const label = isCustom
        ? t('filterBar.between', {
              from: formatWireDate(timeRange.customRange.from, i18n.language),
              to: formatWireDate(timeRange.customRange.to, i18n.language),
          })
        : timeRangeLabel(timeRange);

    return (
        <Popover open={isOpen} onOpenChange={setIsOpen}>
            <div className="relative shrink-0">
                <PopoverTrigger asChild>
                    <Button
                        type="button"
                        variant="outline"
                        className="max-w-72 shrink-0"
                        aria-label={`${label}, ${t('filterBar.timeRange')}`}
                        aria-disabled={isDisabled || undefined}
                    >
                        <Clock className="size-4" aria-hidden="true" />
                        <span className="truncate">{label}</span>
                    </Button>
                </PopoverTrigger>
                {/* The label changes width with the range: anchor on the stable right edge. */}
                <PopoverAnchor className="absolute right-0 bottom-0" />
            </div>
            <PopoverContent align="end" className="w-64 p-0">
                <TimeRangePanel
                    timeRange={timeRange}
                    onDone={() => setIsOpen(false)}
                />
            </PopoverContent>
        </Popover>
    );
}

/** The presets as a list, then the custom range field (its calendar opens beside it). */
export function TimeRangePanel({
    timeRange,
    onDone,
}: {
    timeRange: FilterBarTimeRange;
    onDone: () => void;
}) {
    const { t } = useTranslation();
    const isCustom = timeRange.value === 'custom';

    return (
        <div className="flex flex-col">
            <div
                role="group"
                aria-label={t('filterBar.timeRange')}
                className="flex flex-col p-1"
            >
                {timeRange.presets.map((preset) => {
                    const isActive = preset.value === timeRange.value;

                    return (
                        <Button
                            key={preset.value}
                            type="button"
                            variant="ghost"
                            aria-pressed={isActive}
                            className="justify-between font-normal"
                            onClick={() => {
                                timeRange.onPresetChange(preset.value);
                                onDone();
                            }}
                        >
                            {preset.label}
                            <Check
                                aria-hidden="true"
                                className={cn(!isActive && 'invisible')}
                            />
                        </Button>
                    );
                })}
            </div>
            <div className="grid gap-1.5 border-t p-2">
                <span className="px-1 text-xs font-medium text-muted-foreground">
                    {t('filterBar.customRange')}
                </span>
                <DateRangePicker
                    value={
                        isCustom ? timeRange.customRange : { from: '', to: '' }
                    }
                    onChange={(range) => {
                        timeRange.onCustomRangeChange(range);
                        onDone();
                    }}
                    placeholder={t('filterBar.pickDates')}
                    clearLabel={t('common.clearFilters')}
                    aria-label={t('filterBar.customRange')}
                    withTime={timeRange.withTime}
                    min={timeRange.min}
                    max={timeRange.max}
                />
            </div>
        </div>
    );
}
