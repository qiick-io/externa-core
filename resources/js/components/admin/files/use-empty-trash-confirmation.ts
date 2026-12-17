import { usePage } from '@inertiajs/react';
import { useCallback, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { queueEmptyFilesTrash } from '@/lib/files-api';
import { fetchFreshFilesTrashTotal } from '@/lib/reload-files-trash-total';
import { toast } from '@/lib/toast';

type UseEmptyTrashConfirmationOptions = {
    /** Called with the queued job id after Empty trash is accepted. */
    onQueued: (jobId: string) => void;
};

/**
 * Owns the Empty trash confirmation: revalidates `trashTotal` when the dialog
 * opens via a raw Inertia partial fetch so a merged stale page prop cannot
 * unlock confirmation (M3). Cancel stays available while the count refresh
 * runs or fails, with Retry to re-run the fetch.
 */
export function useEmptyTrashConfirmation({
    onQueued,
}: UseEmptyTrashConfirmationOptions) {
    const { t } = useTranslation();
    const page = usePage();
    const [isOpen, setIsOpen] = useState(false);
    const [isRefreshingCount, setIsRefreshingCount] = useState(false);
    const [confirmedTrashTotal, setConfirmedTrashTotal] = useState<
        number | null
    >(null);
    const [error, setError] = useState<string | null>(null);
    const [isQueueing, setIsQueueing] = useState(false);
    const refreshGenerationRef = useRef(0);

    const closeDialog = useCallback((): void => {
        refreshGenerationRef.current += 1;
        setIsOpen(false);
        setIsRefreshingCount(false);
        setConfirmedTrashTotal(null);
        setError(null);
    }, []);

    const refreshTrashTotal = useCallback((): void => {
        const refreshGeneration = refreshGenerationRef.current + 1;
        refreshGenerationRef.current = refreshGeneration;
        setError(null);
        setConfirmedTrashTotal(null);
        setIsRefreshingCount(true);

        void (async (): Promise<void> => {
            try {
                const trashTotal = await fetchFreshFilesTrashTotal({
                    component: page.component,
                    url: page.url,
                    version: page.version,
                });

                if (refreshGeneration !== refreshGenerationRef.current) {
                    return;
                }

                if (trashTotal === null) {
                    setConfirmedTrashTotal(null);
                    setError(t('files.toasts.actionFailed'));

                    return;
                }

                setConfirmedTrashTotal(trashTotal);
            } catch {
                if (refreshGeneration !== refreshGenerationRef.current) {
                    return;
                }

                setConfirmedTrashTotal(null);
                setError(t('files.toasts.actionFailed'));
            } finally {
                if (refreshGeneration === refreshGenerationRef.current) {
                    setIsRefreshingCount(false);
                }
            }
        })();
    }, [page.component, page.url, page.version, t]);

    const setOpen = useCallback(
        (open: boolean): void => {
            if (!open) {
                if (isQueueing) {
                    return;
                }

                closeDialog();

                return;
            }

            setIsOpen(true);
            refreshTrashTotal();
        },
        [closeDialog, isQueueing, refreshTrashTotal],
    );

    const isCountReady =
        !isRefreshingCount &&
        confirmedTrashTotal !== null &&
        Number.isInteger(confirmedTrashTotal) &&
        confirmedTrashTotal >= 0;

    const canRetryCountRefresh =
        isOpen &&
        !isQueueing &&
        !isRefreshingCount &&
        !isCountReady &&
        typeof error === 'string' &&
        error.length > 0;

    const queueEmptyTrash = useCallback(async (): Promise<void> => {
        if (!isCountReady || confirmedTrashTotal === null) {
            return;
        }

        setError(null);
        setIsQueueing(true);

        try {
            const jobId = await queueEmptyFilesTrash();

            onQueued(jobId);
            closeDialog();
            toast.info(t('files.toasts.trashEmptying'));
        } catch (caughtError) {
            setError(
                caughtError instanceof Error
                    ? caughtError.message
                    : t('files.toasts.trashEmptyFailed'),
            );
        } finally {
            setIsQueueing(false);
        }
    }, [closeDialog, confirmedTrashTotal, isCountReady, onQueued, t]);

    return {
        isOpen,
        setOpen,
        confirmedTrashTotal,
        isCountReady,
        isRefreshingCount,
        canRetryCountRefresh,
        error,
        isQueueing,
        closeDialog,
        refreshTrashTotal,
        queueEmptyTrash,
    };
}
