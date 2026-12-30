import type { ReactNode } from 'react';
import { useEffect, useId, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Alert, AlertDescription } from '@/components/ui/alert';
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
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useReturnFocus } from '@/hooks/use-return-focus';

export type ConfirmDestructiveDialogProps = {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    title: string;
    description: ReactNode;
    confirmLabel?: string;
    cancelLabel?: string;
    confirming?: boolean;
    /**
     * Disables only the confirm action (and typed input) while Cancel stays
     * available — e.g. waiting on a prerequisite refresh before confirm.
     */
    confirmDisabled?: boolean;
    /** Server or client failure kept inside the open dialog for retry or cancel. */
    error?: string | null;
    /**
     * Optional non-destructive Retry control (outline). Shown when set; use for
     * reloading a prerequisite, not for repeating the destructive confirm.
     */
    onRetry?: () => void;
    retryLabel?: string;
    /** Selector for an invoking control that may be replaced while the dialog is open. */
    returnFocusTargetSelector?: string;
    onConfirm: () => void;
    /**
     * When set, the confirm action stays disabled until the user types this
     * exact string (used for irreversible force-delete).
     */
    typedConfirmation?: string;
};

/**
 * Shared Cancel / Delete confirmation for destructive admin actions.
 * Esc dismiss maps to Cancel (not confirm). Overlay click does not dismiss
 * (AlertDialog default). Failures stay announced in the dialog while open.
 * `confirming` disables Cancel and Confirm during the write; the controlled
 * caller must still ignore `onOpenChange(false)` while pending. `confirmDisabled`
 * only locks confirm while a prerequisite loads; `onRetry` is a separate outline
 * action.
 *
 * Temporary backport of qiick-io/app-ui ConfirmDestructiveDialog until Externa
 * pins the registry revision from that PR; see app-ui.overrides.json.
 */
export function ConfirmDestructiveDialog({
    open,
    onOpenChange,
    title,
    description,
    confirmLabel,
    cancelLabel,
    confirming = false,
    confirmDisabled: isConfirmDisabled = false,
    error = null,
    onRetry,
    retryLabel,
    returnFocusTargetSelector,
    onConfirm,
    typedConfirmation,
}: ConfirmDestructiveDialogProps) {
    const { t } = useTranslation();
    const inputId = useId();
    const returnFocus = useReturnFocus(returnFocusTargetSelector);
    const [typedValue, setTypedValue] = useState('');

    useEffect(() => {
        if (!open) {
            setTypedValue('');
        }
    }, [open]);

    const requiresTypedConfirmation =
        typeof typedConfirmation === 'string' && typedConfirmation.length > 0;
    const typedMatches =
        !requiresTypedConfirmation || typedValue === typedConfirmation;
    const isConfirmActionDisabled =
        confirming || isConfirmDisabled || !typedMatches;
    const isTypedInputDisabled = confirming || isConfirmDisabled;
    const hasError = typeof error === 'string' && error.length > 0;
    const hasRetry = typeof onRetry === 'function';

    return (
        <AlertDialog open={open} onOpenChange={onOpenChange}>
            <AlertDialogContent
                onOpenAutoFocus={returnFocus.onOpenAutoFocus}
                onCloseAutoFocus={returnFocus.onCloseAutoFocus}
            >
                <AlertDialogHeader>
                    <AlertDialogTitle>{title}</AlertDialogTitle>
                    <AlertDialogDescription
                        asChild={typeof description !== 'string'}
                    >
                        {typeof description === 'string' ? (
                            description
                        ) : (
                            <div>{description}</div>
                        )}
                    </AlertDialogDescription>
                </AlertDialogHeader>
                {requiresTypedConfirmation ? (
                    <div className="grid gap-2">
                        <Label htmlFor={inputId}>
                            {t('confirmDestructive.typeToConfirm', {
                                name: typedConfirmation,
                            })}
                        </Label>
                        <Input
                            id={inputId}
                            value={typedValue}
                            autoComplete="off"
                            data-test="confirm-destructive-typed"
                            disabled={isTypedInputDisabled}
                            onChange={(event) =>
                                setTypedValue(event.target.value)
                            }
                            onKeyDown={(event) => {
                                if (
                                    event.key === 'Enter' &&
                                    typedMatches &&
                                    !isConfirmActionDisabled
                                ) {
                                    event.preventDefault();
                                    onConfirm();
                                }
                            }}
                        />
                    </div>
                ) : null}
                {hasError ? (
                    <Alert
                        variant="destructive"
                        data-test="confirm-destructive-error"
                    >
                        <AlertDescription>{error}</AlertDescription>
                    </Alert>
                ) : null}
                <AlertDialogFooter className="gap-2 sm:justify-end">
                    <AlertDialogCancel disabled={confirming}>
                        {cancelLabel ?? t('common.cancel')}
                    </AlertDialogCancel>
                    {hasRetry ? (
                        <Button
                            type="button"
                            variant="outline"
                            disabled={confirming}
                            data-test="confirm-destructive-retry"
                            onClick={onRetry}
                        >
                            {retryLabel ?? t('common.retry')}
                        </Button>
                    ) : null}
                    <AlertDialogAction
                        variant="destructive"
                        disabled={isConfirmActionDisabled}
                        data-test="confirm-destructive"
                        onClick={(event) => {
                            event.preventDefault();

                            if (isConfirmActionDisabled) {
                                return;
                            }

                            onConfirm();
                        }}
                    >
                        {confirmLabel ?? t('common.delete')}
                    </AlertDialogAction>
                </AlertDialogFooter>
            </AlertDialogContent>
        </AlertDialog>
    );
}
