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
    it('reads a finite trashTotal prop', () => {
        expect(
            trashTotalFromPage({
                props: { trashTotal: 3 },
            } as never),
        ).toBe(3);
    });

    it('falls back to zero when the prop is missing', () => {
        expect(trashTotalFromPage({ props: {} } as never)).toBe(0);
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
