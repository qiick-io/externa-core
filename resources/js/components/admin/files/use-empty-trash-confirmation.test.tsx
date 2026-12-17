import { act, renderHook, waitFor } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { useEmptyTrashConfirmation } from './use-empty-trash-confirmation';

const mocks = vi.hoisted(() => ({
    reload: vi.fn(),
    queueEmptyFilesTrash: vi.fn(),
    toastInfo: vi.fn(),
    onQueued: vi.fn(),
}));

vi.mock('react-i18next', () => ({
    useTranslation: () => ({ t: (key: string) => key }),
}));

vi.mock('@inertiajs/react', () => ({
    router: { reload: mocks.reload },
}));

vi.mock('@/lib/files-api', () => ({
    queueEmptyFilesTrash: mocks.queueEmptyFilesTrash,
}));

vi.mock('@/lib/toast', () => ({
    toast: { info: mocks.toastInfo },
}));

describe('useEmptyTrashConfirmation', () => {
    beforeEach(() => {
        mocks.reload.mockReset();
        mocks.queueEmptyFilesTrash.mockReset();
        mocks.toastInfo.mockReset();
        mocks.onQueued.mockReset();
    });

    it('revalidates trashTotal on open and keeps confirm disabled until the count arrives', async () => {
        const { result } = renderHook(() =>
            useEmptyTrashConfirmation({ onQueued: mocks.onQueued }),
        );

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
        const { result } = renderHook(() =>
            useEmptyTrashConfirmation({ onQueued: mocks.onQueued }),
        );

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

    it('queues Empty trash only after the fresh count is ready', async () => {
        mocks.queueEmptyFilesTrash.mockResolvedValue('job-1');
        const { result } = renderHook(() =>
            useEmptyTrashConfirmation({ onQueued: mocks.onQueued }),
        );

        act(() => {
            result.current.setOpen(true);
        });

        const reloadOptions = mocks.reload.mock.calls[0]?.[0] as {
            onSuccess?: (page: { props: { trashTotal: number } }) => void;
            onFinish?: () => void;
        };

        act(() => {
            reloadOptions.onSuccess?.({ props: { trashTotal: 2 } });
            reloadOptions.onFinish?.();
        });

        await waitFor(() => {
            expect(result.current.isCountReady).toBe(true);
        });

        await act(async () => {
            await result.current.queueEmptyTrash();
        });

        expect(mocks.queueEmptyFilesTrash).toHaveBeenCalledTimes(1);
        expect(mocks.onQueued).toHaveBeenCalledWith('job-1');
        expect(mocks.toastInfo).toHaveBeenCalledWith(
            'files.toasts.trashEmptying',
        );
        expect(result.current.isOpen).toBe(false);
    });
});
