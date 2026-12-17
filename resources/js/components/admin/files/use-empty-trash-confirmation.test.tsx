import { act, renderHook, waitFor } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { useEmptyTrashConfirmation } from './use-empty-trash-confirmation';

const mocks = vi.hoisted(() => ({
    fetchFreshFilesTrashTotal: vi.fn(),
    queueEmptyFilesTrash: vi.fn(),
    toastInfo: vi.fn(),
    onQueued: vi.fn(),
}));

vi.mock('react-i18next', () => ({
    useTranslation: () => ({ t: (key: string) => key }),
}));

vi.mock('@inertiajs/react', () => ({
    usePage: () => ({
        component: 'admin/files/index',
        url: '/admin/files',
        version: 'v1',
    }),
}));

vi.mock('@/lib/files-api', () => ({
    queueEmptyFilesTrash: mocks.queueEmptyFilesTrash,
}));

vi.mock('@/lib/reload-files-trash-total', () => ({
    fetchFreshFilesTrashTotal: mocks.fetchFreshFilesTrashTotal,
}));

vi.mock('@/lib/toast', () => ({
    toast: { info: mocks.toastInfo },
}));

describe('useEmptyTrashConfirmation', () => {
    beforeEach(() => {
        mocks.fetchFreshFilesTrashTotal.mockReset();
        mocks.queueEmptyFilesTrash.mockReset();
        mocks.toastInfo.mockReset();
        mocks.onQueued.mockReset();
    });

    it('revalidates trashTotal on open and keeps confirm disabled until the count arrives', async () => {
        let resolveFetch: (value: number | null) => void = () => undefined;
        mocks.fetchFreshFilesTrashTotal.mockImplementation(
            () =>
                new Promise<number | null>((resolve) => {
                    resolveFetch = resolve;
                }),
        );

        const { result } = renderHook(() =>
            useEmptyTrashConfirmation({ onQueued: mocks.onQueued }),
        );

        act(() => {
            result.current.setOpen(true);
        });

        expect(result.current.isOpen).toBe(true);
        expect(result.current.isCountReady).toBe(false);
        expect(result.current.confirmedTrashTotal).toBeNull();
        expect(mocks.fetchFreshFilesTrashTotal).toHaveBeenCalledWith({
            component: 'admin/files/index',
            url: '/admin/files',
            version: 'v1',
        });

        await act(async () => {
            resolveFetch(1);
        });

        await waitFor(() => {
            expect(result.current.isCountReady).toBe(true);
        });
        expect(result.current.confirmedTrashTotal).toBe(1);
    });

    it('fails closed when the fresh partial response omits trashTotal despite a prior page count', async () => {
        mocks.fetchFreshFilesTrashTotal.mockResolvedValue(null);

        const { result } = renderHook(() =>
            useEmptyTrashConfirmation({ onQueued: mocks.onQueued }),
        );

        act(() => {
            result.current.setOpen(true);
        });

        await waitFor(() => {
            expect(result.current.isRefreshingCount).toBe(false);
        });

        expect(result.current.isCountReady).toBe(false);
        expect(result.current.confirmedTrashTotal).toBeNull();
        expect(result.current.canRetryCountRefresh).toBe(true);
        expect(result.current.error).toBe('files.toasts.actionFailed');

        await act(async () => {
            await result.current.queueEmptyTrash();
        });

        expect(mocks.queueEmptyFilesTrash).not.toHaveBeenCalled();
    });

    it('treats a refreshed zero count as ready', async () => {
        mocks.fetchFreshFilesTrashTotal.mockResolvedValue(0);

        const { result } = renderHook(() =>
            useEmptyTrashConfirmation({ onQueued: mocks.onQueued }),
        );

        act(() => {
            result.current.setOpen(true);
        });

        await waitFor(() => {
            expect(result.current.isCountReady).toBe(true);
        });
        expect(result.current.confirmedTrashTotal).toBe(0);
        expect(result.current.canRetryCountRefresh).toBe(false);
    });

    it('keeps Cancel available after a failed refresh and retries the fetch', async () => {
        mocks.fetchFreshFilesTrashTotal
            .mockRejectedValueOnce(new Error('network'))
            .mockResolvedValueOnce(4);

        const { result } = renderHook(() =>
            useEmptyTrashConfirmation({ onQueued: mocks.onQueued }),
        );

        act(() => {
            result.current.setOpen(true);
        });

        await waitFor(() => {
            expect(result.current.canRetryCountRefresh).toBe(true);
        });

        expect(result.current.isCountReady).toBe(false);
        expect(result.current.isQueueing).toBe(false);

        act(() => {
            result.current.refreshTrashTotal();
        });

        expect(mocks.fetchFreshFilesTrashTotal).toHaveBeenCalledTimes(2);

        await waitFor(() => {
            expect(result.current.isCountReady).toBe(true);
        });
        expect(result.current.confirmedTrashTotal).toBe(4);
        expect(result.current.error).toBeNull();
    });

    it('ignores a stale refresh after the dialog closes and reopens', async () => {
        let resolveFirst: (value: number | null) => void = () => undefined;
        let resolveSecond: (value: number | null) => void = () => undefined;
        let callCount = 0;

        mocks.fetchFreshFilesTrashTotal.mockImplementation(
            () =>
                new Promise<number | null>((resolve) => {
                    callCount += 1;

                    if (callCount === 1) {
                        resolveFirst = resolve;
                    } else {
                        resolveSecond = resolve;
                    }
                }),
        );

        const { result } = renderHook(() =>
            useEmptyTrashConfirmation({ onQueued: mocks.onQueued }),
        );

        act(() => {
            result.current.setOpen(true);
        });

        act(() => {
            result.current.setOpen(false);
            result.current.setOpen(true);
        });

        await act(async () => {
            resolveFirst(9);
        });

        expect(result.current.confirmedTrashTotal).toBeNull();
        expect(result.current.isCountReady).toBe(false);

        await act(async () => {
            resolveSecond(1);
        });

        await waitFor(() => {
            expect(result.current.confirmedTrashTotal).toBe(1);
        });
        expect(result.current.isCountReady).toBe(true);
    });

    it('queues Empty trash only after the fresh count is ready', async () => {
        mocks.fetchFreshFilesTrashTotal.mockResolvedValue(2);
        mocks.queueEmptyFilesTrash.mockResolvedValue('job-1');

        const { result } = renderHook(() =>
            useEmptyTrashConfirmation({ onQueued: mocks.onQueued }),
        );

        act(() => {
            result.current.setOpen(true);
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
