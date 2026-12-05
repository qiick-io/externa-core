import { router } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import {
    AlertDialog,
    AlertDialogAction,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogFooter,
    AlertDialogHeader,
    AlertDialogTitle,
} from '@/components/ui/alert-dialog';
import { useReturnFocus } from '@/hooks/use-return-focus';

type UnsavedChangesGuardProps = {
    isDirty: boolean;
    onDiscard: () => void;
    children?: (confirmLeave: (leave: () => void) => void) => ReactNode;
};

/** Protects one active form from route navigation, reload, and explicit Cancel while dirty. */
export function UnsavedChangesGuard({
    isDirty,
    onDiscard,
    children,
}: UnsavedChangesGuardProps) {
    const { t } = useTranslation();
    const [isOpen, setIsOpen] = useState(false);
    const leaveAction = useRef<(() => void) | null>(null);
    const isReplayingVisit = useRef(false);
    const returnFocus = useReturnFocus();

    useEffect(() => {
        if (!isDirty) {
            return;
        }

        const removeBefore = router.on('before', (event) => {
            const { visit } = event.detail;

            // Keep the draft during saves, speculative fetches and deferred updates.
            if (
                isReplayingVisit.current ||
                visit.method !== 'get' ||
                visit.prefetch ||
                visit.async
            ) {
                return;
            }

            event.preventDefault();
            leaveAction.current ??= () =>
                router.visit(visit.url, {
                    ...visit,
                    errorBag: visit.errorBag ?? undefined,
                });
            setIsOpen(true);
        });

        const beforeUnload = (event: BeforeUnloadEvent) => {
            event.preventDefault();
        };
        window.addEventListener('beforeunload', beforeUnload);

        return () => {
            removeBefore();
            window.removeEventListener('beforeunload', beforeUnload);
        };
    }, [isDirty]);

    const keepEditing = () => {
        leaveAction.current = null;
        setIsOpen(false);
    };

    const confirmLeave = (leave: () => void) => {
        if (!isDirty) {
            leave();

            return;
        }

        leaveAction.current ??= leave;
        setIsOpen(true);
    };

    const discard = () => {
        const leave = leaveAction.current;
        keepEditing();
        isReplayingVisit.current = true;

        try {
            onDiscard();
            leave?.();
        } finally {
            isReplayingVisit.current = false;
        }
    };

    return (
        <>
            {children?.(confirmLeave)}
            <AlertDialog
                open={isOpen && isDirty}
                onOpenChange={(isNextOpen) => {
                    if (!isNextOpen) {
                        keepEditing();
                    }
                }}
            >
                <AlertDialogContent
                    onOpenAutoFocus={returnFocus.onOpenAutoFocus}
                    onCloseAutoFocus={returnFocus.onCloseAutoFocus}
                >
                    <AlertDialogHeader>
                        <AlertDialogTitle>
                            {t('unsavedChanges.title')}
                        </AlertDialogTitle>
                        <AlertDialogDescription>
                            {t('unsavedChanges.description')}
                        </AlertDialogDescription>
                    </AlertDialogHeader>
                    <AlertDialogFooter>
                        <AlertDialogAction
                            variant="outline"
                            onClick={(event) => {
                                event.preventDefault();
                                discard();
                            }}
                        >
                            {t('unsavedChanges.discard')}
                        </AlertDialogAction>
                        <AlertDialogCancel
                            variant="default"
                            onClick={keepEditing}
                        >
                            {t('unsavedChanges.keepEditing')}
                        </AlertDialogCancel>
                    </AlertDialogFooter>
                </AlertDialogContent>
            </AlertDialog>
        </>
    );
}
