import { useCallback, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import {
    reloadFilesTrashTotal,
    trashTotalFromPage,
} from '@/lib/reload-files-trash-total';

/**
 * Owns the Empty trash confirmation: revalidates `trashTotal` when the dialog
 * opens and keeps confirm disabled until that fresh count arrives, so Restore
 * or an in-flight post-delete reload cannot leave a stale typed phrase (M3).
 */
export function useEmptyTrashConfirmation() {
    const { t } = useTranslation();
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

    const setOpen = useCallback(
        (open: boolean): void => {
            if (!open) {
                if (isQueueing) {
                    return;
                }

                closeDialog();

                return;
            }

            const refreshGeneration = refreshGenerationRef.current + 1;
            refreshGenerationRef.current = refreshGeneration;
            setIsOpen(true);
            setError(null);
            setConfirmedTrashTotal(null);
            setIsRefreshingCount(true);

            reloadFilesTrashTotal({
                onSuccess: (page) => {
                    if (refreshGeneration !== refreshGenerationRef.current) {
                        return;
                    }

                    setConfirmedTrashTotal(trashTotalFromPage(page));
                },
                onFinish: () => {
                    if (refreshGeneration !== refreshGenerationRef.current) {
                        return;
                    }

                    setIsRefreshingCount(false);
                },
                onHttpException: () => {
                    if (refreshGeneration !== refreshGenerationRef.current) {
                        return false;
                    }

                    setError(t('files.toasts.actionFailed'));

                    return false;
                },
                onNetworkError: () => {
                    if (refreshGeneration !== refreshGenerationRef.current) {
                        return false;
                    }

                    setError(t('files.toasts.actionFailed'));

                    return false;
                },
            });
        },
        [closeDialog, isQueueing, t],
    );

    const isCountReady =
        !isRefreshingCount &&
        confirmedTrashTotal !== null &&
        Number.isFinite(confirmedTrashTotal);

    return {
        isOpen,
        setOpen,
        confirmedTrashTotal,
        isCountReady,
        isRefreshingCount,
        error,
        setError,
        isQueueing,
        setIsQueueing,
        closeDialog,
    };
}
