import { describe, expect, it } from 'vite-plus/test';
import { resetFilterParams } from '@/lib/filter-bar-reset';
import type { FilterDefinition } from '@/lib/filter-bar';

describe('resetFilterParams', () => {
    it('drops every filter at its default and empties the search', () => {
        const definitions: FilterDefinition[] = [
            {
                key: 'status',
                label: 'Status',
                type: 'select',
                defaultValue: 'active',
                options: [{ value: 'active', label: 'Active' }],
            },
            { key: 'trashed', label: 'Trash', type: 'boolean' },
        ];

        expect(resetFilterParams(definitions)).toEqual({
            status: null,
            trashed: null,
            search: null,
        });
        expect(resetFilterParams(definitions, 'q')).toMatchObject({ q: null });
    });
});
