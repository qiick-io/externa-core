import type { ReactNode } from "react";
import { useTranslation } from "react-i18next";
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
 * Destructive control at the start of the footer. The click handler must open
 * `ConfirmDestructiveDialog` (except when this footer is that dialog).
 */
export type FormFooterDestructiveAction = {
    label: string;
    onClick: () => void;
    "data-test"?: string;
};

export type FormFooterActionsProps = {
    /**
     * Exactly one primary action: verb + object ("Create API key", "Save
     * credential"). Rightmost on desktop; top of the stack on phones.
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
    "data-test"?: string;
    /**
     * Exact `data-test` / `data-testid` on the primary when an existing
     * browser test still expects a legacy id such as `api-key-create-submit`.
     */
    primaryDataTest?: string;
};

/**
 * Shared footer actions for drawers, dialogs, pages and settings forms
 * (`docs/forms.md` Footer actions). One primary (default, rightmost), Cancel
 * outline beside it, optional secondary auxiliary and destructive at the
 * start. Visible order and Tab order match: start actions, Cancel, primary on
 * desktop; primary, start actions, Cancel on phones. While processing every
 * control is disabled and the active slot shows a spinner.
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
    const resolvedCancelLabel = cancelLabel ?? t("common.cancel");
    const hasStartActions =
        Boolean(destructiveAction) || Boolean(auxiliaryAction);
    const hasCancel = typeof onCancel === "function";
    const primaryTestId =
        primaryDataTest ?? (dataTest ? `${dataTest}-primary` : undefined);
    const cancelTestId = dataTest ? `${dataTest}-cancel` : undefined;
    const auxiliaryTestId =
        auxiliaryAction?.["data-test"] ??
        (dataTest ? `${dataTest}-auxiliary` : undefined);
    const destructiveTestId = destructiveAction?.["data-test"];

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
            {hasStartActions ? (
                <div className="order-2 flex w-full flex-col gap-2 sm:order-1 sm:w-auto sm:flex-row sm:items-center">
                    {destructiveAction ? (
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
                            onClick={destructiveAction.onClick}
                            data-test={destructiveTestId}
                            data-testid={destructiveTestId}
                        >
                            {isProcessing &&
                            processingSlot === "destructive" ? (
                                <Spinner aria-hidden="true" />
                            ) : null}
                            {destructiveAction.label}
                        </Button>
                    ) : null}
                    {auxiliaryAction ? (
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
                    ) : null}
                </div>
            ) : (
                <div className="order-2 hidden sm:order-1 sm:block sm:flex-1" />
            )}

            {/*
              `contents` on phones lifts Cancel/primary into the outer column so
              order-1 primary / order-3 Cancel wrap the start actions (order-2).
              On `sm+` this is a normal end cluster: status, Cancel, primary.
            */}
            <div className="contents sm:order-2 sm:flex sm:w-auto sm:flex-row sm:items-center sm:justify-end sm:gap-2">
                {status ? (
                    <div
                        className="order-3 flex w-full items-center justify-center sm:order-1 sm:w-auto sm:justify-end"
                        role="status"
                        aria-live="polite"
                    >
                        {status}
                    </div>
                ) : null}

                {hasCancel ? (
                    <Button
                        type="button"
                        variant="outline"
                        className="order-4 w-full sm:order-2 sm:w-auto"
                        disabled={isProcessing}
                        aria-busy={
                            isProcessing && processingSlot === "cancel"
                                ? true
                                : undefined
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
                ) : null}

                <Button
                    type={primaryType}
                    form={primaryForm}
                    variant="default"
                    className="order-1 w-full sm:order-3 sm:w-auto"
                    disabled={isProcessing || isPrimaryDisabled}
                    aria-busy={
                        isProcessing && processingSlot === "primary"
                            ? true
                            : undefined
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
            </div>
        </div>
    );
}
