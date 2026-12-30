import { describe, expect, it } from 'vite-plus/test';
import type { ItemRow } from '@/types';
import {
    itemForceDeleteConfirmationTarget,
    itemLabel,
} from './items-index-helpers';

function row(overrides: Partial<ItemRow> = {}): ItemRow {
    return {
        id: 42,
        data: {},
        displays: {},
        ...overrides,
    } as ItemRow;
}

describe('itemForceDeleteConfirmationTarget', () => {
    it('uses a single-line title when it can be typed exactly (M2)', () => {
        const item = row({ displays: { title: 'Plain title' } });

        expect(itemLabel(item)).toBe('Plain title');
        expect(itemForceDeleteConfirmationTarget(item, 42)).toBe('Plain title');
    });

    it('falls back to #id when the title contains line breaks', () => {
        const item = row({ displays: { title: 'Line one\nLine two' } });

        expect(itemForceDeleteConfirmationTarget(item, 42)).toBe('#42');
    });
});
