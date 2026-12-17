import { useTranslation } from 'react-i18next';
import type { useEmptyTrashConfirmation } from '@/components/admin/files/use-empty-trash-confirmation';
import { ConfirmDestructiveDialog } from '@/components/confirm-destructive-dialog';

type EmptyTrashConfirmation = ReturnType<typeof useEmptyTrashConfirmation>;

type FilesEmptyTrashDialogProps = {
    confirmation: EmptyTrashConfirmation;
};

/**
 * Empty trash typed confirmation. Title and phrase wait for the fresh
 * unfiltered count from {@link useEmptyTrashConfirmation}; Cancel stays
 * available while the count reloads or fails, with Retry after failure.
 */
export function FilesEmptyTrashDialog({
    confirmation,
}: FilesEmptyTrashDialogProps) {
    const { t } = useTranslation();
    const confirmedCount = confirmation.confirmedTrashTotal;
    const isRetryingCount = confirmation.canRetryCountRefresh;

    return (
        <ConfirmDestructiveDialog
            open={confirmation.isOpen}
            onOpenChange={confirmation.setOpen}
            title={
                confirmedCount !== null
                    ? t('files.toolbar.emptyTrashTitle', {
                          count: confirmedCount,
                      })
                    : t('files.toolbar.emptyTrash')
            }
            description={
                confirmedCount !== null
                    ? t('files.toolbar.emptyTrashDescription', {
                          count: confirmedCount,
                      })
                    : isRetryingCount
                      ? t('files.toolbar.emptyTrashCountUnavailable')
                      : t('common.loading')
            }
            confirmLabel={t('files.toolbar.emptyTrash')}
            typedConfirmation={
                confirmedCount !== null
                    ? t('files.toolbar.emptyTrashPhrase', {
                          count: confirmedCount,
                      })
                    : undefined
            }
            confirming={confirmation.isQueueing}
            confirmDisabled={!confirmation.isCountReady}
            error={confirmation.error}
            onRetry={
                isRetryingCount
                    ? () => {
                          confirmation.refreshTrashTotal();
                      }
                    : undefined
            }
            retryLabel={t('common.retry')}
            onConfirm={() => {
                void confirmation.queueEmptyTrash();
            }}
        />
    );
}
