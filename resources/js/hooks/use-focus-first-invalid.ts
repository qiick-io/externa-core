import type { RefObject } from 'react';
import { useEffect, useRef } from 'react';
import { scheduleFocusFirstInvalidField } from '@/lib/focus-first-invalid';
import type { FocusFirstInvalidOptions } from '@/lib/focus-first-invalid';

type UseFocusFirstInvalidOptions = {
    /** Limit the search to a form or drawer body (read when focus runs). */
    rootRef?: RefObject<HTMLElement | null>;
    /** Translated summary for the assertive announcement. */
    summary?: string;
    /**
     * First concrete error message (or a form-level fallback) included in the
     * announcement so the failure is described in text.
     */
    description?: string;
    /** Open the tab / section that owns the control before scrolling. */
    onBeforeFocus?: FocusFirstInvalidOptions['onBeforeFocus'];
    /** Focus target when no invalid control is mounted (validation summary). */
    fallbackSelector?: string;
    /** Wait until true before the single focus attempt (step-up dialog gone). */
    waitUntil?: () => boolean;
    /**
     * True while the form request is in flight. Clearing this after a reject
     * re-arms focus even when the error messages are unchanged.
     */
    isProcessing?: boolean;
    /** When false, cancel any pending focus and do nothing. Defaults to true. */
    isEnabled?: boolean;
};

function errorEntries(
    errors: Record<string, unknown>,
): Array<[string, string]> {
    return Object.keys(errors)
        .filter((key) => {
            const value = errors[key];

            return value !== undefined && value !== null && value !== '';
        })
        .sort()
        .map((key) => [key, String(errors[key])]);
}

/**
 * After server (or client) validation errors appear, scrolls to the first
 * invalid field, focuses it and announces a short summary once (WCAG 3.3.1).
 * One attempt per rejected submission; pass `waitUntil` when a step-up dialog
 * must close first. Prefer this over calling focus from Inertia `onError` alone.
 */
export function useFocusFirstInvalid(
    errors: Record<string, unknown> | undefined,
    options: UseFocusFirstInvalidOptions = {},
): void {
    const {
        rootRef,
        summary,
        description,
        onBeforeFocus,
        fallbackSelector,
        waitUntil,
        isProcessing = false,
        isEnabled = true,
    } = options;
    const handledAttemptRef = useRef<string | null>(null);
    const pendingAttemptRef = useRef<string | null>(null);
    const wasProcessingRef = useRef(false);

    useEffect(() => {
        if (isProcessing) {
            wasProcessingRef.current = true;
            handledAttemptRef.current = null;
            pendingAttemptRef.current = null;

            return;
        }

        if (!isEnabled || errors === undefined) {
            return;
        }

        const entries = errorEntries(errors);

        if (entries.length === 0) {
            handledAttemptRef.current = null;
            pendingAttemptRef.current = null;

            return;
        }

        const signature = entries
            .map(([key, value]) => `${key}:${value}`)
            .join('|');
        const attemptKey = wasProcessingRef.current
            ? `after-submit:${signature}`
            : `mount:${signature}`;

        if (
            handledAttemptRef.current === attemptKey ||
            pendingAttemptRef.current === attemptKey
        ) {
            return;
        }

        const controller = new AbortController();
        const settlement = { isComplete: false };
        const firstDescription =
            description?.trim() || entries[0]?.[1] || undefined;

        pendingAttemptRef.current = attemptKey;

        const handle = scheduleFocusFirstInvalidField({
            getRoot: () => rootRef?.current ?? undefined,
            summary,
            description: firstDescription,
            onBeforeFocus,
            fallbackSelector,
            waitUntil,
            signal: controller.signal,
            onComplete: () => {
                settlement.isComplete = true;
                pendingAttemptRef.current = null;
                handledAttemptRef.current = attemptKey;
                wasProcessingRef.current = false;
            },
        });

        return () => {
            controller.abort();
            handle.cancel();

            if (
                !settlement.isComplete &&
                pendingAttemptRef.current === attemptKey
            ) {
                pendingAttemptRef.current = null;
            }
        };
    }, [
        errors,
        isEnabled,
        isProcessing,
        rootRef,
        summary,
        description,
        onBeforeFocus,
        fallbackSelector,
        waitUntil,
    ]);
}
