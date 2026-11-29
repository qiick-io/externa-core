import { cleanup, fireEvent, render, screen } from '@testing-library/react';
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
import { filterValuesToParams, parseFilterValues } from '@/lib/filter-bar';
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

describe('FilterBar', () => {
    beforeAll(async () => {
        await i18n.use(initReactI18next).init({
            lng: 'en',
            resources: { en: { translation: en } },
            interpolation: { escapeValue: false },
        });
    });

    beforeEach(() => {
        // cmdk sizes its list with an observer and scrolls items, both missing in jsdom.
        vi.stubGlobal(
            'ResizeObserver',
            class {
                observe(): void {}
                unobserve(): void {}
                disconnect(): void {}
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

    it('keeps the search first and moves time range and views into Filters on a narrow bar', () => {
        const views = [
            { id: 'unresolved', label: 'Unresolved', href: '/?', count: 9 },
        ];
        const timeRange = {
            presets: [{ value: '24h', label: 'Last 24 hours' }],
            value: '24h',
            customRange: { from: '', to: '' },
            onPresetChange: vi.fn(),
            onCustomRangeChange: vi.fn(),
        };
        const bar = (
            <FilterBar
                views={views}
                activeViewId="unresolved"
                search=""
                onSearchChange={vi.fn()}
                searchPlaceholder="Search exceptions"
                filters={DEFINITIONS}
                values={{ status: 'open' }}
                timeRange={timeRange}
            />
        );
        const { unmount } = render(bar);
        const wideRow = screen.getByRole('searchbox').closest('div')
            ?.parentElement as HTMLElement;
        const wideControls = [...wideRow.children].map(
            (child) =>
                child.querySelector('input')?.getAttribute('aria-label') ??
                child.getAttribute('aria-label') ??
                child.textContent,
        );

        expect(wideControls[0]).toBe('Search exceptions');
        expect(
            screen.getByRole('button', { name: 'Unresolved 9, Saved views' }),
        ).toBeTruthy();
        expect(
            screen.getByRole('button', { name: /Time range$/ }),
        ).toBeTruthy();

        unmount();
        const clientWidth = vi
            .spyOn(HTMLElement.prototype, 'clientWidth', 'get')
            .mockReturnValue(400);
        render(bar);

        expect(
            screen.queryByRole('button', { name: /Saved views$/ }),
        ).toBeNull();
        expect(
            screen.queryByRole('button', { name: /Time range$/ }),
        ).toBeNull();

        fireEvent.click(screen.getByRole('button', { name: /^Filters/ }));

        expect(
            screen.getByRole('option', { name: /Saved views/ }),
        ).toBeTruthy();
        expect(screen.getByRole('option', { name: /Time range/ })).toBeTruthy();

        clientWidth.mockRestore();
    });
});
