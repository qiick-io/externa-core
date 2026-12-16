import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { reloadFilesTrashTotal } from './reload-files-trash-total';

const mocks = vi.hoisted(() => ({
    reload: vi.fn(),
}));

vi.mock('@inertiajs/react', () => ({
    router: { reload: mocks.reload },
}));

describe('reloadFilesTrashTotal', () => {
    beforeEach(() => {
        mocks.reload.mockReset();
    });

    it('reloads only the unfiltered trashTotal Inertia prop', () => {
        reloadFilesTrashTotal();

        expect(mocks.reload).toHaveBeenCalledWith({
            only: ['trashTotal'],
        });
    });
});
