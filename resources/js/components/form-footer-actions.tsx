import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { cn } from '@/lib/utils';

export type FormFooterProcessingSlot =
    'primary' | 'cancel' | 'auxiliary' | 'destructive';

export type FormFooterActionsProps = {
    /**
     * Exactly one primary action: verb + object ("Create API key", "Save
     * credential"). Rightmost on desktop; top of the stack on phones.
     */
    primaryLabel: string;
    /** Optional leading icon inside the primary button (settings Save). */
    primaryIcon?: ReactNode;
    /** `type="submit"` when the footer sits outside a form that uses `form`. */
    primaryType?: 'button' | 'submit';
    primaryForm?: string;
    onPrimaryClick?: () => void;
    /** Outline Cancel immediately left of the primary; omit on Save-only bars. */
    cancelLabel?: string;
    onCancel?: () => void;
    /**
     * Secondary actions at the start of the footer (Test connection, Preview,
     * Send test email), left of Cancel/primary.
     */
    auxiliary?: ReactNode;
    /**
     * Destructive control at the start. Outside a confirmation dialog it must
     * open `ConfirmDestructiveDialog`; never put a destructive as the primary
     * of a create/edit footer.
     */
    destructive?: ReactNode;
    /** Status text (settings "Saved") to the left of Cancel/primary. */
    status?: ReactNode;
    isProcessing?: boolean;
    /** Extra disable for the primary (for example no grantable scopes yet). */
    isPrimaryDisabled?: boolean;
    /** Which control shows the spinner while `isProcessing` is true. */
    processingSlot?: FormFooterProcessingSlot;
    className?: string;
    /**
     * Prefix for `data-test` / `data-testid` on the group (`…`), Cancel
     * (`…-cancel`) and primary (`…-primary`). Prefer this over
     * `primaryDataTest` for new screens.
     */
    'data-test'?: string;
    /**
     * Exact `data-test` / `data-testid` on the primary when an existing
     * browser test still expects a legacy id such as `api-key-create-submit`.
     */
    primaryDataTest?: string;
};

/**
 * Shared footer actions for drawers, dialogs, pages and settings forms
 * (`docs/forms.md` Footer actions). One primary (default, rightmost), Cancel
 * outline beside it, auxiliary secondary at the start, destructive at the
 * start with confirmation elsewhere. On phones the stack is full width with
 * the primary on top and Cancel last; while processing every control is
 * disabled and the active slot shows a spinner.
 */
export function FormFooterActions({
    primaryLabel,
    primaryIcon,
    primaryType = 'submit',
    primaryForm,
    onPrimaryClick,
    cancelLabel,
    onCancel,
    auxiliary,
    destructive,
    status,
    isProcessing = false,
    isPrimaryDisabled = false,
    processingSlot = 'primary',
    className,
    'data-test': dataTest,
    primaryDataTest,
}: FormFooterActionsProps) {
    const { t } = useTranslation();
    const resolvedCancelLabel = cancelLabel ?? t('common.cancel');
    const hasStartActions = Boolean(destructive) || Boolean(auxiliary);
    const hasCancel = typeof onCancel === 'function';
    const primaryTestId =
        primaryDataTest ?? (dataTest ? `${dataTest}-primary` : undefined);
    const cancelTestId = dataTest ? `${dataTest}-cancel` : undefined;

    return (
        <div
            className={cn(
                'flex w-full flex-col gap-2 sm:flex-row sm:items-center sm:justify-between',
                className,
            )}
            data-test={dataTest}
            data-testid={dataTest}
            role="group"
            aria-busy={isProcessing || undefined}
        >
            {hasStartActions ? (
                <div className="order-2 flex w-full flex-col gap-2 sm:order-1 sm:w-auto sm:flex-row sm:items-center">
                    {destructive}
                    {auxiliary}
                </div>
            ) : (
                <div className="order-2 hidden sm:order-1 sm:block sm:flex-1" />
            )}

            <div className="order-1 flex w-full flex-col gap-2 sm:order-2 sm:w-auto sm:flex-row-reverse sm:items-center sm:justify-end">
                <Button
                    type={primaryType}
                    form={primaryForm}
                    variant="default"
                    className="w-full sm:w-auto"
                    disabled={isProcessing || isPrimaryDisabled}
                    aria-busy={
                        isProcessing && processingSlot === 'primary'
                            ? true
                            : undefined
                    }
                    onClick={onPrimaryClick}
                    data-test={primaryTestId}
                    data-testid={primaryTestId}
                >
                    {isProcessing && processingSlot === 'primary' ? (
                        <Spinner />
                    ) : (
                        primaryIcon
                    )}
                    {primaryLabel}
                </Button>

                {hasCancel ? (
                    <Button
                        type="button"
                        variant="outline"
                        className="w-full sm:w-auto"
                        disabled={isProcessing}
                        aria-busy={
                            isProcessing && processingSlot === 'cancel'
                                ? true
                                : undefined
                        }
                        onClick={onCancel}
                        data-test={cancelTestId}
                        data-testid={cancelTestId}
                    >
                        {isProcessing && processingSlot === 'cancel' ? (
                            <Spinner />
                        ) : null}
                        {resolvedCancelLabel}
                    </Button>
                ) : null}

                {status ? (
                    <div className="flex w-full items-center justify-center sm:w-auto sm:justify-end">
                        {status}
                    </div>
                ) : null}
            </div>
        </div>
    );
}
