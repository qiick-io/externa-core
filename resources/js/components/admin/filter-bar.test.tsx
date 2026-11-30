import {
    act,
    cleanup,
    fireEvent,
    render,
    screen,
} from '@testing-library/react';
import i18n from 'i18next';
import { useState } from 'react';
import { initReactI18next } from 'react-i18next';
import {
    afterEach,
    beforeAll,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { FilterBar } from '@/components/admin/filter-bar';
import { Button } from '@/components/ui/button';
import {
    filterBarOverflowCount,
    filterValuesToParams,
    parseFilterValues,
} from '@/lib/filter-bar';
import type { FilterDefinition, FilterValues } from '@/lib/filter-bar';
import en from '@/locales/en.json';

const DEFINITIONS: FilterDefinition[] = [
    {
        key: 'status',
        label: 'Status',
        type: 'select',
        defaultValue: 'open',
        options: [
            { value: 'open', label: 'Open' },
            { value: 'resolved', label: 'Resolved' },
            { value: 'all', label: 'All' },
        ],
    },
    {
        key: 'assignee',
        label: 'Assignee',
        type: 'user',
        options: [
            { value: '3', label: 'Ada Lovelace' },
            { value: '7', label: 'Grace Hopper' },
        ],
    },
    {
        key: 'mine',
        param: 'assigned',
        label: 'Assigned to me',
        type: 'boolean',
        queryValue: 'me',
    },
    { key: 'duration', label: 'Duration', type: 'numberRange' },
    { key: 'release', label: 'Release', type: 'text' },
];

describe('filter query', () => {
    it('reads defaults, lists, flags and ranges from the query', () => {
        const values = parseFilterValues(
            DEFINITIONS,
            new URLSearchParams('assignee=3,none&assigned=me&duration=100..'),
        );

        expect(values).toEqual({
            status: 'open',
            assignee: ['3', 'none'],
            mine: true,
            duration: { from: '100', to: '' },
        });
    });

    it('drops defaults and unset filters, and round-trips the rest', () => {
        const values: FilterValues = {
            status: 'open',
            assignee: ['7'],
            mine: true,
            duration: { from: '', to: '500' },
            release: 'v1.2',
        };
        const params = filterValuesToParams(DEFINITIONS, values);

        expect(params).toEqual({
            status: null,
            assignee: '7',
            assigned: 'me',
            duration: '..500',
            release: 'v1.2',
        });

        const query = new URLSearchParams(
            Object.entries(params).filter(
                (entry): entry is [string, string] => entry[1] !== null,
            ),
        );

        expect(parseFilterValues(DEFINITIONS, query)).toEqual({
            status: 'open',
            assignee: ['7'],
            mine: true,
            duration: { from: '', to: '500' },
            release: 'v1.2',
        });
    });
});

describe('filter bar overflow', () => {
    // search 160 + views 140 + time range 150 + view menu 110 + Filters 100 + 4 gaps = 692.
    const overflowAt = (barWidth: number, currentCount = 0): number =>
        filterBarOverflowCount({
            barWidth,
            searchMinWidth: 160,
            filtersWidth: 100,
            hasFilters: true,
            controlWidths: [140, 150, 110],
            gap: 8,
            currentCount,
            returnSlack: 24,
        });

    it('moves the control next to Filters first, then the next, then the search', () => {
        expect(overflowAt(1440)).toBe(0);
        expect(overflowAt(692)).toBe(0);
        expect(overflowAt(691)).toBe(1);
        expect(overflowAt(574)).toBe(1);
        expect(overflowAt(573)).toBe(2);
        expect(overflowAt(416)).toBe(2);
        expect(overflowAt(390)).toBe(3);
        expect(overflowAt(268)).toBe(3);
        expect(overflowAt(267)).toBe(4);
        expect(overflowAt(120)).toBe(4);
    });

    it('brings a moved control back only with room to spare', () => {
        expect(overflowAt(700, 1)).toBe(1);
        expect(overflowAt(715, 1)).toBe(1);
        expect(overflowAt(716, 1)).toBe(0);
        expect(overflowAt(300, 4)).toBe(3);
    });

    it('needs no room for Filters while nothing moved and there are no filters', () => {
        const count = filterBarOverflowCount({
            barWidth: 600,
            searchMinWidth: 160,
            filtersWidth: 100,
            hasFilters: false,
            controlWidths: [140, 150, 110],
            gap: 8,
            currentCount: 0,
            returnSlack: 24,
        });

        expect(count).toBe(0);
    });
});

/** Controlled host, like a page: the bar's changes become the values. */
function FilterBarHarness({ initial }: { initial: FilterValues }) {
    const [values, setValues] = useState(initial);

    return (
        <FilterBar
            search=""
            onSearchChange={vi.fn()}
            searchPlaceholder="Search exceptions"
            filters={DEFINITIONS}
            values={values}
            onValuesChange={setValues}
        />
    );
}

const resizeCallbacks = new Set<() => void>();

describe('FilterBar', () => {
    beforeAll(async () => {
        await i18n.use(initReactI18next).init({
            lng: 'en',
            resources: { en: { translation: en } },
            interpolation: { escapeValue: false },
        });
    });

    beforeEach(() => {
        // cmdk sizes its list with an observer and scrolls items, both missing in jsdom. The
        // stub keeps the callbacks so a test can resize the bar.
        resizeCallbacks.clear();
        vi.stubGlobal(
            'ResizeObserver',
            class {
                constructor(private readonly callback: () => void) {}
                observe(): void {
                    resizeCallbacks.add(this.callback);
                }
                unobserve(): void {}
                disconnect(): void {
                    resizeCallbacks.delete(this.callback);
                }
            },
        );
        Element.prototype.scrollIntoView = vi.fn();
        vi.stubGlobal('matchMedia', () => ({
            matches: false,
            addEventListener: vi.fn(),
            removeEventListener: vi.fn(),
        }));
    });

    afterEach(() => {
        cleanup();
        vi.unstubAllGlobals();
        vi.restoreAllMocks();
    });

    it('shows no chip line while every filter is at its default', () => {
        render(<FilterBarHarness initial={{ status: 'open' }} />);

        expect(
            screen.queryByRole('group', { name: 'Active filters' }),
        ).toBeNull();
    });

    it('removes one chip back to its default and clears all', () => {
        render(
            <FilterBarHarness
                initial={{ status: 'all', assignee: ['3'], mine: true }}
            />,
        );

        const chips = screen.getByRole('group', { name: 'Active filters' });

        expect(chips.textContent).toContain('Status:All');
        expect(chips.textContent).toContain('Assignee:Ada Lovelace');
        expect(screen.getByText('3 active filters')).toBeTruthy();

        fireEvent.click(
            screen.getByRole('button', {
                name: 'Remove filter Status: All',
            }),
        );

        expect(chips.textContent).not.toContain('Status');

        fireEvent.click(screen.getByRole('button', { name: 'Clear all' }));

        expect(
            screen.queryByRole('group', { name: 'Active filters' }),
        ).toBeNull();
    });

    it('shows each field with a chevron or a checkbox, and its value only when it filters', () => {
        render(<FilterBarHarness initial={{ status: 'open', mine: true }} />);

        fireEvent.click(screen.getByRole('button', { name: /^Filters/ }));

        const status = screen.getByRole('option', { name: /Status/ });
        const assignee = screen.getByRole('option', { name: /Assignee/ });
        const mine = screen.getByRole('option', { name: /Assigned to me/ });

        expect(status.textContent).toBe('StatusOpen (default)');
        expect(assignee.textContent).toBe('Assignee');
        expect(assignee.querySelector('.lucide-chevron-right')).not.toBeNull();
        expect(mine.getAttribute('aria-checked')).toBe('true');
        expect(mine.querySelector('.lucide-chevron-right')).toBeNull();
        expect(
            mine
                .querySelector('[data-slot="checkbox"]')
                ?.getAttribute('data-state'),
        ).toBe('checked');
    });

    it('clears every filter from the menu and returns focus to Filters', () => {
        render(<FilterBarHarness initial={{ status: 'open' }} />);

        fireEvent.click(screen.getByRole('button', { name: /^Filters/ }));

        expect(
            screen.getByRole('button', { name: 'Clear all filters' }),
        ).toHaveProperty('disabled', true);

        fireEvent.click(screen.getByRole('option', { name: /Assigned to me/ }));
        fireEvent.click(screen.getByRole('button', { name: /^Filters/ }));
        fireEvent.click(
            screen.getByRole('button', { name: 'Clear all filters' }),
        );

        expect(
            screen.queryByRole('group', { name: 'Active filters' }),
        ).toBeNull();
        expect(screen.getByRole('status').textContent).toBe(
            'All filters cleared',
        );
        expect(document.activeElement).toBe(
            screen.getByRole('button', { name: /^Filters/ }),
        );
    });

    it('clears filters, search and time range in one call when the page owns the visit', () => {
        const onClearAll = vi.fn();
        const onValuesChange = vi.fn();
        render(
            <FilterBar
                search="timeout"
                onSearchChange={vi.fn()}
                searchPlaceholder="Search exceptions"
                filters={DEFINITIONS}
                values={{ status: 'all' }}
                onValuesChange={onValuesChange}
                onClearAll={onClearAll}
            />,
        );

        fireEvent.click(screen.getByRole('button', { name: 'Clear all' }));

        expect(onClearAll).toHaveBeenCalledOnce();
        expect(onValuesChange).not.toHaveBeenCalled();
        expect(document.activeElement).toBe(
            screen.getByRole('button', { name: /^Filters/ }),
        );
    });

    it('picks a field, then a value, from the Filters menu', () => {
        render(<FilterBarHarness initial={{ status: 'open' }} />);

        fireEvent.click(screen.getByRole('button', { name: /^Filters/ }));
        fireEvent.click(screen.getByRole('option', { name: /Assignee/ }));
        fireEvent.click(screen.getByRole('option', { name: /Grace Hopper/ }));

        const chips = screen.getByRole('group', { name: 'Active filters' });

        expect(chips.textContent).toContain('Assignee:Grace Hopper');

        fireEvent.click(screen.getByRole('button', { name: 'Back to fields' }));

        expect(screen.getByRole('combobox', { name: 'Filter by…' })).toBe(
            document.activeElement,
        );
    });

    it('shows the active saved view with its count, and Custom once filters are edited', () => {
        const views = [
            { id: 'unresolved', label: 'Unresolved', href: '/?', count: 9 },
            {
                id: 'mine',
                label: 'Assigned to me',
                href: '/?assigned=me',
                count: 2,
            },
        ];
        const { rerender } = render(
            <FilterBar
                views={views}
                activeViewId="unresolved"
                search=""
                onSearchChange={vi.fn()}
                searchPlaceholder="Search exceptions"
            />,
        );

        expect(
            screen.getByRole('button', { name: 'Unresolved 9, Saved views' })
                .textContent,
        ).toBe('Unresolved9');

        rerender(
            <FilterBar
                views={views}
                search=""
                onSearchChange={vi.fn()}
                searchPlaceholder="Search exceptions"
            />,
        );

        expect(
            screen.getByRole('button', { name: 'Custom, Saved views' }),
        ).toBeTruthy();
    });

    describe('on a narrowing bar', () => {
        const WIDTHS: Record<string, number> = {
            views: 140,
            timeRange: 150,
            viewMenu: 110,
            filters: 100,
        };
        let barWidth = 1440;

        beforeEach(() => {
            barWidth = 1440;
            vi.spyOn(
                HTMLElement.prototype,
                'clientWidth',
                'get',
            ).mockImplementation(function (this: HTMLElement) {
                return this.dataset.slot === 'filter-bar' ? barWidth : 0;
            });
            vi.spyOn(
                HTMLElement.prototype,
                'offsetWidth',
                'get',
            ).mockImplementation(function (this: HTMLElement) {
                return WIDTHS[this.dataset.overflow ?? ''] ?? 0;
            });
        });

        const resize = (width: number): void => {
            barWidth = width;
            act(() => resizeCallbacks.forEach((callback) => callback()));
        };

        function NarrowingBar() {
            const [search, setSearch] = useState('');

            return (
                <FilterBar
                    views={[
                        {
                            id: 'unresolved',
                            label: 'Unresolved',
                            href: '/?',
                            count: 9,
                        },
                    ]}
                    activeViewId="unresolved"
                    search={search}
                    onSearchChange={setSearch}
                    searchPlaceholder="Search exceptions"
                    filters={DEFINITIONS}
                    values={{ status: 'open' }}
                    timeRange={{
                        presets: [
                            { value: '24h', label: 'Last 24 hours' },
                            { value: '7d', label: 'Last 7 days' },
                        ],
                        value: '7d',
                        defaultValue: '24h',
                        customRange: { from: '', to: '' },
                        onPresetChange: vi.fn(),
                        onCustomRangeChange: vi.fn(),
                    }}
                    viewMenu={<Button type="button" aria-label="Columns" />}
                    viewMenuActiveCount={1}
                />
            );
        }

        /** The row's controls, left to right, by accessible name. */
        const rowControls = (): string[] =>
            [
                ...document.querySelectorAll(
                    '[data-slot="filter-bar"] > div:first-child > *',
                ),
            ].map(
                (control) =>
                    control
                        .querySelector('input, button')
                        ?.getAttribute('aria-label') ??
                    control.textContent ??
                    '',
            );

        it('keeps search left and Filters last, moving controls in from the right', () => {
            render(<NarrowingBar />);

            expect(rowControls()).toEqual([
                'Search exceptions',
                'Unresolved 9, Saved views',
                'Last 7 days, Time range',
                'Columns',
                'Filters',
            ]);

            resize(600);

            expect(rowControls()).toEqual([
                'Search exceptions',
                'Unresolved 9, Saved views',
                'Last 7 days, Time range',
                'Filters11 active filter',
            ]);

            resize(500);

            expect(rowControls()).toEqual([
                'Search exceptions',
                'Unresolved 9, Saved views',
                'Filters22 active filters',
            ]);

            resize(300);

            expect(rowControls()).toEqual([
                'Search exceptions',
                'Filters22 active filters',
            ]);

            resize(240);

            expect(rowControls()).toEqual(['Filters22 active filters']);

            // Wide again, past the return slack: everything is back in its place.
            resize(720);

            expect(rowControls()).toHaveLength(5);
        });

        it('opens Filters on the moved search, focused, with the moved controls in the menu', () => {
            render(<NarrowingBar />);
            resize(240);

            fireEvent.click(screen.getByRole('button', { name: /^Filters/ }));

            expect(
                screen.getByRole('searchbox', { name: 'Search exceptions' }),
            ).toBe(document.activeElement);
            expect(
                screen.getByRole('option', { name: /Saved views/ }),
            ).toBeTruthy();
            expect(
                screen.getByRole('option', { name: /Time range/ }),
            ).toBeTruthy();
            expect(
                screen.getByRole('button', { name: 'Columns' }),
            ).toBeTruthy();

            fireEvent.change(screen.getByRole('searchbox'), {
                target: { value: 'timeout' },
            });

            expect(screen.getByText('3 active filters')).toBeTruthy();
        });

        it('keeps the focus on Filters when the focused control moves into it', () => {
            render(<NarrowingBar />);
            screen.getByRole('button', { name: 'Columns' }).focus();

            resize(600);

            expect(
                screen.queryByRole('button', { name: 'Columns' }),
            ).toBeNull();
            expect(document.activeElement).toBe(
                screen.getByRole('button', { name: /^Filters/ }),
            );
        });
    });
});
