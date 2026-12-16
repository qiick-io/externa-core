import { act, renderHook, waitFor } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { useEmptyTrashConfirmation } from './use-empty-trash-confirmation';

const mocks = vi.hoisted(() => ({
    reload: vi.fn(),
}));

vi.mock('react-i18next', () => ({
    useTranslation: () => ({ t: (key: string) => key }),
}));

vi.mock('@inertiajs/react', () => ({
    router: { reload: mocks.reload },
}));

describe('useEmptyTrashConfirmation', () => {
    beforeEach(() => {
        mocks.reload.mockReset();
    });

    it('revalidates trashTotal on open and keeps confirm disabled until the count arrives', async () => {
        const { result } = renderHook(() => useEmptyTrashConfirmation());

        act(() => {
            result.current.setOpen(true);
        });

        expect(result.current.isOpen).toBe(true);
        expect(result.current.isCountReady).toBe(false);
        expect(result.current.confirmedTrashTotal).toBeNull();
        expect(mocks.reload).toHaveBeenCalledWith(
            expect.objectContaining({ only: ['trashTotal'] }),
        );

        const reloadOptions = mocks.reload.mock.calls[0]?.[0] as {
            onSuccess?: (page: { props: { trashTotal: number } }) => void;
            onFinish?: () => void;
        };

        act(() => {
            reloadOptions.onSuccess?.({ props: { trashTotal: 1 } });
            reloadOptions.onFinish?.();
        });

        await waitFor(() => {
            expect(result.current.isCountReady).toBe(true);
        });
        expect(result.current.confirmedTrashTotal).toBe(1);
    });

    it('ignores a stale refresh after the dialog closes and reopens', async () => {
        const { result } = renderHook(() => useEmptyTrashConfirmation());

        act(() => {
            result.current.setOpen(true);
        });

        const firstReload = mocks.reload.mock.calls[0]?.[0] as {
            onSuccess?: (page: { props: { trashTotal: number } }) => void;
            onFinish?: () => void;
        };

        act(() => {
            result.current.setOpen(false);
            result.current.setOpen(true);
        });

        const secondReload = mocks.reload.mock.calls[1]?.[0] as {
            onSuccess?: (page: { props: { trashTotal: number } }) => void;
            onFinish?: () => void;
        };

        act(() => {
            firstReload.onSuccess?.({ props: { trashTotal: 9 } });
            firstReload.onFinish?.();
        });

        expect(result.current.confirmedTrashTotal).toBeNull();
        expect(result.current.isCountReady).toBe(false);

        act(() => {
            secondReload.onSuccess?.({ props: { trashTotal: 1 } });
            secondReload.onFinish?.();
        });

        await waitFor(() => {
            expect(result.current.confirmedTrashTotal).toBe(1);
        });
        expect(result.current.isCountReady).toBe(true);
    });
});
