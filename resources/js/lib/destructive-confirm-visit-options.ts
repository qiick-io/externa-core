import type { Errors, VisitOptions } from '@inertiajs/core';
import { firstInertiaError } from '@/lib/first-inertia-error';

type DestructiveConfirmVisitOptionsInput = {
    /** Sets the dialog's inline error; null clears it after a real success. */
    setConfirmError: (message: string | null) => void;
    /** Copy when validation, flash, HTTP or network failures lack a message. */
    fallbackMessage: string;
    /** Clears the pending target after a successful confirm. */
    onCleared: () => void;
    /** Turns off the confirming spinner when the visit finishes. */
    onFinishConfirming: () => void;
};

/**
 * Reads the error toast string from an Inertia flash bag (legacy `error` or
 * structured `toast` with type error). Success and warning flashes are ignored.
 */
export function flashErrorMessage(flash: unknown): string | null {
    if (flash === null || typeof flash !== 'object') {
        return null;
    }

    const legacyError = (flash as { error?: unknown }).error;

    if (typeof legacyError === 'string' && legacyError.length > 0) {
        return legacyError;
    }

    const toastPayload = (flash as { toast?: unknown }).toast;

    if (toastPayload !== null && typeof toastPayload === 'object') {
        const type = (toastPayload as { type?: unknown }).type;
        const message = (toastPayload as { message?: unknown }).message;

        if (
            type === 'error' &&
            typeof message === 'string' &&
            message.length > 0
        ) {
            return message;
        }
    }

    return null;
}

/**
 * Visit options that keep a ConfirmDestructiveDialog open on failure.
 *
 * Validation uses `onError`. A 419 / production 500 write redirects back with
 * an error flash and no validation bag; Inertia treats that as `onSuccess`, so
 * `onFlash` records the failure and `onSuccess` skips clearing the pending
 * target. `onHttpException` / `onNetworkError` return false so Inertia does
 * not replace the page (Signaculum #443).
 */
export function destructiveConfirmVisitOptions({
    setConfirmError,
    fallbackMessage,
    onCleared,
    onFinishConfirming,
}: DestructiveConfirmVisitOptionsInput): Pick<
    VisitOptions,
    | 'preserveScroll'
    | 'onFinish'
    | 'onError'
    | 'onFlash'
    | 'onSuccess'
    | 'onHttpException'
    | 'onNetworkError'
> {
    let hasFailureFlash = false;

    const keepFailureInDialog = (): false => {
        setConfirmError(fallbackMessage);

        return false;
    };

    return {
        preserveScroll: true,
        onFinish: onFinishConfirming,
        onError: (errors: Errors) => {
            setConfirmError(firstInertiaError(errors, fallbackMessage));
        },
        onFlash: (flash) => {
            const message = flashErrorMessage(flash);

            if (message === null) {
                return;
            }

            hasFailureFlash = true;
            setConfirmError(message);
        },
        onSuccess: () => {
            if (hasFailureFlash) {
                return;
            }

            onCleared();
            setConfirmError(null);
        },
        onHttpException: keepFailureInDialog,
        onNetworkError: keepFailureInDialog,
    };
}
