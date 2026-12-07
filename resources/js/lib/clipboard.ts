/**
 * Copies text using the Clipboard API, falling back to a temporary textarea.
 * `navigator.clipboard` often fails when focus leaves the document (e.g. Radix tooltips)
 * or outside a secure context.
 *
 * Inside a focus trap (a modal dialog) pass `sourceField`, the field that already shows the
 * text: the fallback selects and copies from it, because a textarea appended to the body
 * cannot take focus there and the copy would pick up whatever the trap selects instead.
 *
 * @param text - Plain text to copy
 * @param sourceField - Optional field holding `text`, used by the execCommand fallback
 * @returns Whether the copy succeeded
 */
export async function copyTextToClipboard(
    text: string,
    sourceField?: HTMLInputElement | HTMLTextAreaElement | null,
): Promise<boolean> {
    try {
        if (navigator.clipboard?.writeText) {
            await navigator.clipboard.writeText(text);

            return true;
        }
    } catch {
        /* Clipboard API unavailable — try execCommand fallback */
    }

    if (sourceField && sourceField.value === text) {
        try {
            sourceField.focus();
            sourceField.select();

            return document.execCommand('copy');
        } catch {
            return false;
        }
    }

    try {
        const textarea = document.createElement('textarea');
        textarea.value = text;
        textarea.setAttribute('readonly', '');
        textarea.style.position = 'fixed';
        textarea.style.top = '0';
        textarea.style.left = '0';
        textarea.style.opacity = '0';
        document.body.appendChild(textarea);
        textarea.focus();
        textarea.select();
        textarea.setSelectionRange(0, textarea.value.length);
        const hasCopied = document.execCommand('copy');
        document.body.removeChild(textarea);

        return hasCopied;
    } catch {
        return false;
    }
}

/**
 * Read plain text from the clipboard (Clipboard API only).
 *
 * @returns Clipboard text, or null when unavailable / denied
 */
export async function readTextFromClipboard(): Promise<string | null> {
    try {
        if (navigator.clipboard?.readText) {
            return await navigator.clipboard.readText();
        }
    } catch {
        /* denied or unavailable */
    }

    return null;
}

type CopyTextWithFeedbackOptions = {
    text: string;
    sourceField?: HTMLInputElement | HTMLTextAreaElement | null;
    /** Called on success; use `toast.success('Copied')` or a transient control label, not both. */
    onSuccess: () => void;
    /** Called on failure; keep the text selected and announce the failure. */
    onFailure: () => void;
};

/**
 * Copy helper for product UI: one success surface (toast **or** transient label) and an
 * explicit failure path. Never claim success when the copy failed.
 *
 * @param options - Text, optional source field, and success / failure handlers
 * @returns Whether the copy succeeded
 */
export async function copyTextWithFeedback(
    options: CopyTextWithFeedbackOptions,
): Promise<boolean> {
    const hasCopied = await copyTextToClipboard(
        options.text,
        options.sourceField,
    );

    if (hasCopied) {
        options.onSuccess();
    } else {
        options.onFailure();
    }

    return hasCopied;
}
