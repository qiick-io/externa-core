import type { ComponentType, ReactNode } from 'react';

/**
 * Filter definitions and values of the list filter bar (docs/list-page.md, "Filter bar"), and
 * their URL query form. Pure, so the server-driven page, the bar and the tests share one
 * reading of the query string.
 */

/** One pickable value of a select, multi-select or user filter. */
export type FilterOption = {
    value: string;
    label: string;
    /** Shown before the label (and instead of the avatar of a user filter). */
    icon?: ComponentType<{ className?: string }>;
    /** User filters: the avatar image; without it the initials are shown. */
    imageUrl?: string | null;
};

/**
 * Loads the options matching a search, for filters whose values do not fit in the page props
 * (thousands of users). Called with `''` when the field opens.
 */
export type FilterOptionsLoader = (search: string) => Promise<FilterOption[]>;

type FilterDefinitionBase = {
    /** Stable id of the filter, the key of its value in `FilterValues`. */
    key: string;
    /** Visible name, in the field list and on the chip ("Assignee"). */
    label: string;
    /** Query parameter; defaults to `key`. */
    param?: string;
    icon?: ComponentType<{ className?: string }>;
};

/** A one-of list: status, environment. */
export type SelectFilterDefinition = FilterDefinitionBase & {
    type: 'select';
    options: FilterOption[];
    /** The value the list shows without a parameter (status "Open"); never a chip. */
    defaultValue?: string;
};

/** A many-of list; `user` shows avatars (assignee, author). */
export type MultiSelectFilterDefinition = FilterDefinitionBase & {
    type: 'multiSelect' | 'user';
    options?: FilterOption[];
    loadOptions?: FilterOptionsLoader;
};

/** An on / off flag ("Assigned to me", "New in 24 hours"). */
export type BooleanFilterDefinition = FilterDefinitionBase & {
    type: 'boolean';
    /** The query value while on (`assigned=me`); defaults to `1`. */
    queryValue?: string;
};

/** Free text matched by the server (a release, a host). */
export type TextFilterDefinition = FilterDefinitionBase & {
    type: 'text';
    placeholder?: string;
};

/** A from–to bound: numbers (duration, count) or days (`YYYY-MM-DD`, with `withTime` local times). */
export type RangeFilterDefinition = FilterDefinitionBase &
    (
        | { type: 'numberRange'; min?: number; max?: number }
        | { type: 'dateRange'; withTime?: boolean }
    );

/**
 * A product-owned editor shown as the field's second step. Externa uses it for the
 * collection items' advanced rule builder, whose nested query cannot be expressed by the
 * registry's select / range fields. The page owns the visit; `toParams` keeps the chip and
 * the query in sync without duplicating that visit.
 */
export type CustomFilterDefinition = FilterDefinitionBase & {
    type: 'custom';
    editor: (onDone: () => void) => ReactNode;
    fromQuery?: (query: URLSearchParams) => FilterValue | undefined;
    toParams?: (
        value: FilterValue | undefined,
    ) => Record<string, string | null>;
    valueText?: string;
};

export type FilterDefinition =
    | SelectFilterDefinition
    | MultiSelectFilterDefinition
    | BooleanFilterDefinition
    | TextFilterDefinition
    | RangeFilterDefinition
    | CustomFilterDefinition;

/** Both bounds as wire strings; `''` is an open bound. */
export type FilterRangeValue = { from: string; to: string };

export type FilterValue = string | string[] | boolean | FilterRangeValue;

/** The value of every filter by `key`; an absent key is an unset filter. */
export type FilterValues = Record<string, FilterValue | undefined>;

/** Separates the bounds of a range in the query (`duration=100..500`, `seen=2026-11-01..`). */
const RANGE_SEPARATOR = '..';

/** Separates the values of a multi-select in the query (`assignee=3,7,none`). */
const LIST_SEPARATOR = ',';

/** The query parameter of a definition. */
export function filterParam(definition: FilterDefinition): string {
    return definition.param ?? definition.key;
}

/** Whether a value means "no filter": unset, `''`, `false`, `[]` or a range with no bound. */
export function isFilterValueEmpty(value: FilterValue | undefined): boolean {
    if (value === undefined || value === '' || value === false) {
        return true;
    }

    if (Array.isArray(value)) {
        return value.length === 0;
    }

    if (typeof value === 'object') {
        return value.from === '' && value.to === '';
    }

    return false;
}

/**
 * Whether a filter narrows the list beyond its default: what gets a chip, counts on the
 * Filters button and goes into the query string.
 */
export function isFilterActive(
    definition: FilterDefinition,
    value: FilterValue | undefined,
): boolean {
    if (isFilterValueEmpty(value)) {
        return false;
    }

    return !(definition.type === 'select' && value === definition.defaultValue);
}

/** The definitions whose filter is active, in definition order. */
export function activeFilters(
    definitions: FilterDefinition[],
    values: FilterValues,
): FilterDefinition[] {
    return definitions.filter((definition) =>
        isFilterActive(definition, values[definition.key]),
    );
}

/**
 * The values a URL query holds. Unknown and malformed parameters are ignored: the server
 * validates the same query, this only drives the bar.
 */
export function parseFilterValues(
    definitions: FilterDefinition[],
    query: URLSearchParams,
): FilterValues {
    const values: FilterValues = {};

    for (const definition of definitions) {
        const raw = query.get(filterParam(definition));

        if (definition.type === 'custom') {
            values[definition.key] = definition.fromQuery?.(query);

            continue;
        }

        if (raw === null || raw === '') {
            if (definition.type === 'select' && definition.defaultValue) {
                values[definition.key] = definition.defaultValue;
            }

            continue;
        }

        switch (definition.type) {
            case 'multiSelect':
            case 'user':
                values[definition.key] = raw
                    .split(LIST_SEPARATOR)
                    .filter((item) => item !== '');

                break;
            case 'boolean':
                values[definition.key] = raw === (definition.queryValue ?? '1');

                break;
            case 'numberRange':
            case 'dateRange': {
                const [from = '', to = ''] = raw.split(RANGE_SEPARATOR);
                values[definition.key] = { from, to };

                break;
            }
            default:
                values[definition.key] = raw;
        }
    }

    return values;
}

/**
 * Each filter's query parameter for a visit: the serialized value, or `null` to drop it when
 * the filter is unset or at its default, so the default list keeps a clean URL.
 */
export function filterValuesToParams(
    definitions: FilterDefinition[],
    values: FilterValues,
): Record<string, string | null> {
    const params: Record<string, string | null> = {};

    for (const definition of definitions) {
        const value = values[definition.key];
        const param = filterParam(definition);

        if (definition.type === 'custom' && definition.toParams) {
            Object.assign(params, definition.toParams(value));

            continue;
        }

        if (!isFilterActive(definition, value) || value === undefined) {
            params[param] = null;
        } else if (Array.isArray(value)) {
            params[param] = value.join(LIST_SEPARATOR);
        } else if (typeof value === 'boolean') {
            params[param] =
                definition.type === 'boolean'
                    ? (definition.queryValue ?? '1')
                    : '1';
        } else if (typeof value === 'object') {
            params[param] = `${value.from}${RANGE_SEPARATOR}${value.to}`;
        } else {
            params[param] = value;
        }
    }

    return params;
}

/** Every filter back at its default: what "Clear all" applies. */
export function defaultFilterValues(
    definitions: FilterDefinition[],
): FilterValues {
    return parseFilterValues(definitions, new URLSearchParams());
}

/** A wire date (`YYYY-MM-DD` or `YYYY-MM-DDTHH:mm`) in the UI language; local time, as picked. */
export function formatWireDate(wire: string, language: string): string {
    const isDateOnly = wire.length === 10;
    const date = new Date(isDateOnly ? `${wire}T00:00` : wire);

    if (Number.isNaN(date.getTime())) {
        return wire;
    }

    return new Intl.DateTimeFormat(
        language,
        isDateOnly
            ? { dateStyle: 'medium' }
            : { dateStyle: 'medium', timeStyle: 'short' },
    ).format(date);
}

/**
 * The label of each picked option, so a chip can name the values of a loaded filter after
 * its field is closed. Keyed by filter key and value.
 */
export type OptionLabels = Map<string, string>;

/** The key of one picked option's label in `OptionLabels`. */
export function optionLabelKey(filterKey: string, value: string): string {
    return `${filterKey}\u0000${value}`;
}

/** The label of a value: from the definition's options, a remembered pick, or the value itself. */
export function optionLabel(
    definition: FilterDefinition,
    value: string,
    labels: OptionLabels,
): string {
    const options = 'options' in definition ? (definition.options ?? []) : [];

    return (
        options.find((option) => option.value === value)?.label ??
        labels.get(optionLabelKey(definition.key, value)) ??
        value
    );
}

/** What the bar's overflow needs to know, in CSS pixels, measured on the bar itself. */
export type FilterBarOverflowInput = {
    barWidth: number;
    /** The narrowest the search may get before it moves into the Filters menu too. */
    searchMinWidth: number;
    filtersWidth: number;
    /** Whether the Filters button shows even with nothing moved (the product has filters). */
    hasFilters: boolean;
    /** The row's controls between the search and Filters, left to right. */
    controlWidths: number[];
    gap: number;
    /** How many controls sit in the menu now. */
    currentCount: number;
    /** Spare pixels a moved control needs before it comes back (hysteresis). */
    returnSlack: number;
};

/**
 * How many of the bar's controls move into the Filters menu (the "priority+" overflow of
 * docs/list-page.md). The controls move right to left, the one next to Filters first, and the
 * search last (`controlWidths.length + 1`). A moved control comes back only with
 * `returnSlack` to spare, so a bar resting on an edge never flips back and forth.
 */
export function filterBarOverflowCount({
    barWidth,
    searchMinWidth,
    filtersWidth,
    hasFilters,
    controlWidths,
    gap,
    currentCount,
    returnSlack,
}: FilterBarOverflowInput): number {
    const searchCount = controlWidths.length + 1;

    for (let count = 0; count < searchCount; count++) {
        const rowWidths = [
            searchMinWidth,
            ...controlWidths.slice(0, controlWidths.length - count),
        ];

        if (count > 0 || hasFilters) {
            rowWidths.push(filtersWidth);
        }

        const requiredWidth =
            rowWidths.reduce((sum, width) => sum + width, 0) +
            gap * (rowWidths.length - 1);
        const slack = count < currentCount ? returnSlack : 0;

        if (requiredWidth + slack <= barWidth) {
            return count;
        }
    }

    return searchCount;
}
