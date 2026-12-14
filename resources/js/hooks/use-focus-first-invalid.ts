import type { RefObject } from 'react';
import {
    createElement,
    useCallback,
    useEffect,
    useMemo,
    useRef,
    useState,
} from 'react';
import { scheduleFocusFirstInvalidField } from '@/lib/focus-first-invalid';

type UseFocusFirstInvalidOptions = {
    /** A form or drawer body, read when the focus attempt runs. */
    rootRef?: RefObject<HTMLElement | null>;
    /** A translated instruction spoken alongside the focused field error. */
    summary?: string;
    /** A specific description for callers without an associated field error. */
    description?: string;
    /** The validation summary within the form when its invalid field is unavailable. */
    fallbackSelector?: string;
    /** Wait until the step-up dialog has released focus before moving it. */
    waitUntil?: () => boolean;
    /** A new request re-arms focus even if the server responds with the same errors. */
    isProcessing?: boolean;
    /** Disable and cancel pending focus once the form closes. */
    isEnabled?: boolean;
};

/**
 * Focuses and announces once per failed submit, after the controls have rendered.
 *
 * @public For forms that keep their own root ref.
 */
export function useFocusFirstInvalid(
    errors: Record<string, unknown> | undefined,
    {
        rootRef,
        summary,
        description,
        fallbackSelector,
        waitUntil,
        isProcessing = false,
        isEnabled = true,
    }: UseFocusFirstInvalidOptions = {},
): void {
    const hasHandledErrors = useRef(false);

    useEffect(() => {
        if (isProcessing) {
            hasHandledErrors.current = false;

            return;
        }

        if (!isEnabled) {
            return;
        }

        const messages = Object.fromEntries(
            Object.entries(errors ?? {}).filter(
                (entry): entry is [string, string] =>
                    typeof entry[1] === 'string' && entry[1].trim() !== '',
            ),
        );
        const descriptions = Object.values(messages);

        if (descriptions.length === 0) {
            hasHandledErrors.current = false;

            return;
        }

        if (hasHandledErrors.current) {
            return;
        }

        const handle = scheduleFocusFirstInvalidField({
            getRoot: rootRef ? () => rootRef.current : undefined,
            errors: messages,
            summary,
            description:
                description ??
                (descriptions.length === 1 ? descriptions[0] : undefined),
            fallbackSelector,
            waitUntil,
            onComplete: () => {
                hasHandledErrors.current = true;
            },
        });

        return handle.cancel;
    }, [
        errors,
        isEnabled,
        isProcessing,
        rootRef,
        summary,
        description,
        fallbackSelector,
        waitUntil,
    ]);
}

/**
 * Scopes validation feedback to the enclosing form in a render-prop form.
 *
 * @public For forms that expose validation state through a render callback.
 */
export function FormValidationFocus({
    errors,
    ...options
}: Omit<UseFocusFirstInvalidOptions, 'rootRef'> & {
    errors: Record<string, unknown>;
}) {
    const [form, setForm] = useState<HTMLFormElement | null>(null);
    const rootRef = useMemo(() => ({ current: form }), [form]);
    const setMarker = useCallback((marker: HTMLSpanElement | null) => {
        setForm(marker?.closest('form') ?? null);
    }, []);

    useFocusFirstInvalid(errors, { ...options, rootRef });

    return createElement('span', {
        hidden: true,
        ref: setMarker,
    });
}
