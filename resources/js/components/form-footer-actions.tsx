import type { ReactNode } from "react";
import { useState, useSyncExternalStore } from "react";
import { useTranslation } from "react-i18next";
import { ConfirmDestructiveDialog } from "@/components/confirm-destructive-dialog";
import { Button } from "@/components/ui/button";
import { Spinner } from "@/components/ui/spinner";
import { cn } from "@/lib/utils";

export type FormFooterProcessingSlot =
    "primary" | "cancel" | "auxiliary" | "destructive";

/** Secondary footer action (Test connection, Preview, Send test email). */
export type FormFooterAuxiliaryAction = {
    label: string;
    onClick: () => void;
    icon?: ReactNode;
    "data-test"?: string;
};

/**
 * Destructive control at the start of the footer. Click always opens
 * `ConfirmDestructiveDialog`; `onClick` runs only after confirm.
 */
export type FormFooterDestructiveAction = {
    label: string;
    onClick: () => void;
    confirmTitle: string;
    confirmDescription: ReactNode;
    confirmLabel?: string;
    "data-test"?: string;
};

export type FormFooterActionsProps = {
    /**
     * Exactly one primary action: verb + object ("Save credential", "Create
     * API key"). Rightmost on desktop; top of the stack on phones.
     */
    primaryLabel: string;
    /** Optional leading icon inside the primary button (settings Save). */
    primaryIcon?: ReactNode;
    /** `type="submit"` when the footer sits outside a form that uses `form`. */
    primaryType?: "button" | "submit";
    primaryForm?: string;
    onPrimaryClick?: () => void;
    /** Outline Cancel immediately left of the primary; omit on Save-only bars. */
    cancelLabel?: string;
    onCancel?: () => void;
    /** Secondary action at the start of the footer (`variant="secondary"`). */
    auxiliaryAction?: FormFooterAuxiliaryAction;
    /** Destructive action at the start (`variant="destructive"`). */
    destructiveAction?: FormFooterDestructiveAction;
    /**
     * Status text (settings "Saved"). When the prop is passed (including
     * `null`), an empty polite live region stays mounted so announcements
     * update an existing node.
     */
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
    "data-test"?: string;
    /**
     * Exact `data-test` / `data-testid` on the primary when an existing
     * browser test still expects a legacy id such as `api-key-create-submit`.
     */
    primaryDataTest?: string;
};

const DESKTOP_FOOTER_MEDIA = "(min-width: 640px)";

/**
 * Desktop (`sm+`) vs phone layout. Phone and desktop need different DOM
 * orders so Tab order matches the visible stack (WCAG 2.4.3); CSS `order`
 * alone cannot do that.
 */
function useIsDesktopFooterLayout(): boolean {
    return useSyncExternalStore(
        (onStoreChange) => {
            const mediaQuery = window.matchMedia(DESKTOP_FOOTER_MEDIA);
            mediaQuery.addEventListener("change", onStoreChange);

            return () => {
                mediaQuery.removeEventListener("change", onStoreChange);
            };
        },
        () => window.matchMedia(DESKTOP_FOOTER_MEDIA).matches,
        () => true,
    );
}

/**
 * Shared footer actions for drawers, dialogs, pages and settings forms
 * (`docs/forms.md` Footer actions). One primary (default, rightmost), Cancel
 * outline beside it, optional secondary auxiliary and destructive at the
 * start. Visible order and Tab order match per viewport. While processing
 * every control is disabled and the active slot shows a spinner. Destructive
 * clicks always confirm first.
 */
export function FormFooterActions({
    primaryLabel,
    primaryIcon,
    primaryType = "submit",
    primaryForm,
    onPrimaryClick,
    cancelLabel,
    onCancel,
    auxiliaryAction,
    destructiveAction,
    status,
    isProcessing = false,
    isPrimaryDisabled = false,
    processingSlot = "primary",
    className,
    "data-test": dataTest,
    primaryDataTest,
}: FormFooterActionsProps) {
    const { t } = useTranslation();
    const isDesktopLayout = useIsDesktopFooterLayout();
    const [isDestructiveConfirmOpen, setIsDestructiveConfirmOpen] =
        useState(false);
    const resolvedCancelLabel = cancelLabel ?? t("common.cancel");
    const hasStartActions =
        Boolean(destructiveAction) || Boolean(auxiliaryAction);
    const hasCancel = typeof onCancel === "function";
    const hasStatusRegion = status !== undefined;
    const primaryTestId =
        primaryDataTest ?? (dataTest ? `${dataTest}-primary` : undefined);
    const cancelTestId = dataTest ? `${dataTest}-cancel` : undefined;
    const auxiliaryTestId =
        auxiliaryAction?.["data-test"] ??
        (dataTest ? `${dataTest}-auxiliary` : undefined);
    const destructiveTestId = destructiveAction?.["data-test"];

    const primaryButton = (
        <Button
            type={primaryType}
            form={primaryForm}
            variant="default"
            className="w-full sm:w-auto"
            disabled={isProcessing || isPrimaryDisabled}
            aria-busy={
                isProcessing && processingSlot === "primary" ? true : undefined
            }
            onClick={onPrimaryClick}
            data-test={primaryTestId}
            data-testid={primaryTestId}
        >
            {isProcessing && processingSlot === "primary" ? (
                <Spinner aria-hidden="true" />
            ) : (
                primaryIcon
            )}
            {primaryLabel}
        </Button>
    );

    const cancelButton = hasCancel ? (
        <Button
            type="button"
            variant="outline"
            className="w-full sm:w-auto"
            disabled={isProcessing}
            aria-busy={
                isProcessing && processingSlot === "cancel" ? true : undefined
            }
            onClick={onCancel}
            data-test={cancelTestId}
            data-testid={cancelTestId}
        >
            {isProcessing && processingSlot === "cancel" ? (
                <Spinner aria-hidden="true" />
            ) : null}
            {resolvedCancelLabel}
        </Button>
    ) : null;

    const destructiveButton = destructiveAction ? (
        <Button
            type="button"
            variant="destructive"
            className="w-full sm:w-auto"
            disabled={isProcessing}
            aria-busy={
                isProcessing && processingSlot === "destructive"
                    ? true
                    : undefined
            }
            onClick={() => setIsDestructiveConfirmOpen(true)}
            data-test={destructiveTestId}
            data-testid={destructiveTestId}
        >
            {isProcessing && processingSlot === "destructive" ? (
                <Spinner aria-hidden="true" />
            ) : null}
            {destructiveAction.label}
        </Button>
    ) : null;

    const auxiliaryButton = auxiliaryAction ? (
        <Button
            type="button"
            variant="secondary"
            className="w-full sm:w-auto"
            disabled={isProcessing}
            aria-busy={
                isProcessing && processingSlot === "auxiliary"
                    ? true
                    : undefined
            }
            onClick={auxiliaryAction.onClick}
            data-test={auxiliaryTestId}
            data-testid={auxiliaryTestId}
        >
            {isProcessing && processingSlot === "auxiliary" ? (
                <Spinner aria-hidden="true" />
            ) : (
                auxiliaryAction.icon
            )}
            {auxiliaryAction.label}
        </Button>
    ) : null;

    const startActions = hasStartActions ? (
        <div className="flex w-full flex-col gap-2 sm:w-auto sm:flex-row sm:items-center">
            {destructiveButton}
            {auxiliaryButton}
        </div>
    ) : null;

    const statusRegion = hasStatusRegion ? (
        <div
            className="flex w-full items-center justify-center sm:w-auto sm:justify-end"
            role="status"
            aria-live="polite"
        >
            {status}
        </div>
    ) : null;

    return (
        <div
            className={cn(
                "flex w-full flex-col gap-2 sm:flex-row sm:items-center sm:justify-between",
                className,
            )}
            data-test={dataTest}
            data-testid={dataTest}
            role="group"
            aria-busy={isProcessing || undefined}
        >
            {isDesktopLayout ? (
                <>
                    {startActions ?? (
                        <div className="hidden sm:block sm:flex-1" />
                    )}
                    <div className="flex w-full flex-col gap-2 sm:w-auto sm:flex-row sm:items-center sm:justify-end sm:gap-2">
                        {statusRegion}
                        {cancelButton}
                        {primaryButton}
                    </div>
                </>
            ) : (
                <>
                    {primaryButton}
                    {startActions}
                    {statusRegion}
                    {cancelButton}
                </>
            )}

            {destructiveAction ? (
                <ConfirmDestructiveDialog
                    open={isDestructiveConfirmOpen}
                    onOpenChange={setIsDestructiveConfirmOpen}
                    title={destructiveAction.confirmTitle}
                    description={destructiveAction.confirmDescription}
                    confirmLabel={
                        destructiveAction.confirmLabel ??
                        destructiveAction.label
                    }
                    confirming={
                        isProcessing && processingSlot === "destructive"
                    }
                    onConfirm={() => {
                        setIsDestructiveConfirmOpen(false);
                        destructiveAction.onClick();
                    }}
                />
            ) : null}
        </div>
    );
}
