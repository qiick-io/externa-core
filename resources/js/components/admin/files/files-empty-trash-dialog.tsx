import { useTranslation } from 'react-i18next';
import type { useEmptyTrashConfirmation } from '@/components/admin/files/use-empty-trash-confirmation';
import { ConfirmDestructiveDialog } from '@/components/confirm-destructive-dialog';

type EmptyTrashConfirmation = ReturnType<typeof useEmptyTrashConfirmation>;

type FilesEmptyTrashDialogProps = {
    confirmation: EmptyTrashConfirmation;
    /** Inertia prop used only while the open-time reload is still in flight. */
    fallbackTrashTotal: number;
};

/**
 * Empty trash typed confirmation. Title and phrase wait for the fresh
 * unfiltered count from {@link useEmptyTrashConfirmation}.
 */
export function FilesEmptyTrashDialog({
    confirmation,
    fallbackTrashTotal,
}: FilesEmptyTrashDialogProps) {
    const { t } = useTranslation();
    const confirmedCount = confirmation.confirmedTrashTotal;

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
                    : t('files.toolbar.emptyTrashDescription', {
                          count: fallbackTrashTotal,
                      })
            }
            confirmLabel={t('files.toolbar.emptyTrash')}
            typedConfirmation={
                confirmedCount !== null
                    ? t('files.toolbar.emptyTrashPhrase', {
                          count: confirmedCount,
                      })
                    : undefined
            }
            confirming={confirmation.isQueueing || !confirmation.isCountReady}
            error={confirmation.error}
            onConfirm={() => {
                void confirmation.queueEmptyTrash();
            }}
        />
    );
}
