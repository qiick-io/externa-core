import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import {
    reloadFilesTrashTotal,
    trashTotalFromPage,
} from './reload-files-trash-total';

const mocks = vi.hoisted(() => ({
    reload: vi.fn(),
}));

vi.mock('@inertiajs/react', () => ({
    router: { reload: mocks.reload },
}));

describe('trashTotalFromPage', () => {
    it('reads a non-negative integer trashTotal prop', () => {
        expect(
            trashTotalFromPage({
                props: { trashTotal: 3 },
            } as never),
        ).toBe(3);
        expect(
            trashTotalFromPage({
                props: { trashTotal: 0 },
            } as never),
        ).toBe(0);
    });

    it('returns null when the prop is missing or invalid', () => {
        expect(trashTotalFromPage({ props: {} } as never)).toBeNull();
        expect(
            trashTotalFromPage({
                props: { trashTotal: 1.5 },
            } as never),
        ).toBeNull();
        expect(
            trashTotalFromPage({
                props: { trashTotal: -1 },
            } as never),
        ).toBeNull();
        expect(
            trashTotalFromPage({
                props: { trashTotal: '3' },
            } as never),
        ).toBeNull();
    });
});

describe('reloadFilesTrashTotal', () => {
    beforeEach(() => {
        mocks.reload.mockReset();
    });

    it('reloads only the unfiltered trashTotal Inertia prop', () => {
        const onSuccess = vi.fn();

        reloadFilesTrashTotal({ onSuccess });

        expect(mocks.reload).toHaveBeenCalledWith({
            only: ['trashTotal'],
            onSuccess,
        });
    });
});
