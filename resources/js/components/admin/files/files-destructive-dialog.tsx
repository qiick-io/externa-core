import { useTranslation } from 'react-i18next';
import type { FilesDestructiveAction } from '@/components/admin/files/use-files-destructive-action';
import { ConfirmDestructiveDialog } from '@/components/confirm-destructive-dialog';

/**
 * Confirmation for a pending delete or permanent delete in the file manager,
 * with the singular/plural copy and the "still referenced" warning.
 */
export function FilesDestructiveDialog({
    destructive,
}: {
    destructive: FilesDestructiveAction;
}) {
    const { t } = useTranslation();
    const {
        pendingDestructive,
        destructiveRefCount,
        isDestructiveRefLoading,
        isConfirmingDestructive,
        destructiveError,
    } = destructive;
    const destructiveCount = pendingDestructive?.targets.length ?? 0;
    const destructiveIsForce = pendingDestructive?.action === 'force_delete';
    const typedConfirmation = destructiveIsForce
        ? destructiveCount === 1
            ? (pendingDestructive?.targets[0]?.name ?? undefined)
            : t('confirmDestructive.bulkForcePhrase', {
                  count: destructiveCount,
              })
        : undefined;

    return (
        <ConfirmDestructiveDialog
            open={pendingDestructive !== null}
            onOpenChange={(open) => {
                if (!open && isConfirmingDestructive) {
                    return;
                }

                if (!open) {
                    destructive.cancelDestructive();
                }
            }}
            title={t(
                destructiveIsForce
                    ? 'files.delete.titleForce'
                    : 'files.delete.title',
                { count: destructiveCount },
            )}
            description={
                <>
                    {t(
                        destructiveIsForce
                            ? 'files.delete.descForce'
                            : 'files.delete.desc',
                        { count: destructiveCount },
                    )}
                    {isDestructiveRefLoading && (
                        <> {t('files.delete.scanningRefs')}</>
                    )}
                    {!isDestructiveRefLoading && destructiveRefCount > 0 && (
                        <>
                            {' '}
                            {t('files.delete.referencedBy', {
                                count: destructiveRefCount,
                            })}
                        </>
                    )}
                </>
            }
            confirmLabel={
                destructiveIsForce
                    ? destructiveRefCount > 0
                        ? t('files.delete.confirmPermanentAnyway')
                        : t('files.delete.confirmPermanent')
                    : destructiveRefCount > 0
                      ? t('files.delete.confirmAnyway')
                      : t('common.delete')
            }
            typedConfirmation={typedConfirmation}
            confirming={isConfirmingDestructive}
            error={destructiveError}
            onConfirm={() => {
                void destructive.executePendingDestructive();
            }}
        />
    );
}
