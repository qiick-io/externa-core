import { announce } from '@/lib/live-announcer';

export type FocusFirstInvalidOptions = {
    /**
     * Limit the search to a form or drawer body. Prefer {@link getRoot} so the
     * node is read when focus runs (after paint / after a step-up dialog closes).
     */
    root?: ParentNode | null;
    /** Resolved when focus runs, not when scheduling. Wins over `root`. */
    getRoot?: () => ParentNode | null | undefined;
    /**
     * Short translated summary announced assertively once (for example
     * `t('a11y.fixHighlightedFields')`). Omit to announce only `description`.
     */
    summary?: string;
    /**
     * Concrete error text (first field message or a form-level fallback).
     * Appended to the announcement so the failure is described in text.
     */
    description?: string;
    /**
     * Open the tab, accordion or collapsible that owns the control before
     * scrolling. Required when invalid controls live in unmounted panels.
     */
    onBeforeFocus?: (control: HTMLElement) => void;
    /**
     * When no focusable invalid control is in the tree, focus this element
     * instead (a persistent validation summary with links to the fields).
     */
    fallbackSelector?: string;
    /**
     * Delay the single focus attempt until this returns true (for example
     * until `[role="alertdialog"]` is gone after step-up).
     */
    waitUntil?: () => boolean;
    /** Abort a pending schedule (drawer closed, navigation, new submit). */
    signal?: AbortSignal;
    /** Called once after the focus attempt finishes (hit or miss). */
    onComplete?: (focused: HTMLElement | null) => void;
};

/** Form controls — not FieldHelp buttons or generic chrome. */
const PRIMARY_CONTROL_SELECTOR = [
    'input:not([type="hidden"]):not([type="button"]):not([type="submit"]):not([type="reset"]):not([disabled])',
    'textarea:not([disabled])',
    'select:not([disabled])',
    '[role="combobox"]',
    '[role="listbox"]',
    '[role="checkbox"]',
    '[role="radio"]',
    '[role="switch"]',
    '[role="slider"]',
].join(', ');

const WAIT_POLL_MS = 50;
const WAIT_POLL_MAX_MS = 2000;

/**
 * Whether the element (and its ancestors) can receive focus and is not hidden
 * behind closed disclosure, `hidden`, or `aria-hidden`.
 */
function canReceiveFocus(element: HTMLElement): boolean {
    if (
        element.matches(':disabled') ||
        element.getAttribute('aria-disabled') === 'true' ||
        element.hasAttribute('hidden') ||
        element.getAttribute('aria-hidden') === 'true'
    ) {
        return false;
    }

    let ancestor: HTMLElement | null = element;

    while (ancestor) {
        if (
            ancestor.hasAttribute('hidden') ||
            ancestor.getAttribute('aria-hidden') === 'true'
        ) {
            return false;
        }

        if (
            ancestor instanceof HTMLDetailsElement &&
            !ancestor.open &&
            ancestor !== element
        ) {
            return false;
        }

        if (typeof window.getComputedStyle === 'function') {
            const style = window.getComputedStyle(ancestor);

            if (style.display === 'none' || style.visibility === 'hidden') {
                return false;
            }
        }

        ancestor = ancestor.parentElement;
    }

    return true;
}

function isTruthyInvalidFlag(value: string | null): boolean {
    return value === '' || value === 'true';
}

function primaryControlIn(field: HTMLElement): HTMLElement | null {
    for (const candidate of field.querySelectorAll<HTMLElement>(
        PRIMARY_CONTROL_SELECTOR,
    )) {
        if (canReceiveFocus(candidate)) {
            return candidate;
        }
    }

    return null;
}

function resolveControl(candidate: HTMLElement): HTMLElement | null {
    if (candidate.matches(PRIMARY_CONTROL_SELECTOR)) {
        return canReceiveFocus(candidate) ? candidate : null;
    }

    return primaryControlIn(candidate);
}

/**
 * First invalid primary control in document order. Prefers `aria-invalid="true"`
 * and `data-invalid="true"` (never `data-invalid="false"`). Skips help buttons,
 * hidden ancestors and closed `<details>`.
 */
export function findFirstInvalidField(
    root: ParentNode = document,
): HTMLElement | null {
    const markers = root.querySelectorAll<HTMLElement>(
        '[aria-invalid="true"], [data-invalid]',
    );

    for (const marker of markers) {
        const isAriaInvalid = marker.getAttribute('aria-invalid') === 'true';
        const dataInvalid = marker.getAttribute('data-invalid');
        const isDataInvalid =
            marker.hasAttribute('data-invalid') &&
            isTruthyInvalidFlag(dataInvalid);

        if (!isAriaInvalid && !isDataInvalid) {
            continue;
        }

        const control = resolveControl(marker);

        if (control) {
            return control;
        }
    }

    return null;
}

function prefersReducedMotion(): boolean {
    if (typeof window.matchMedia !== 'function') {
        return false;
    }

    return window.matchMedia('(prefers-reduced-motion: reduce)').matches;
}

/**
 * Scroll with an explicit behavior so nested `scroll-behavior: smooth` containers
 * do not animate when the user prefers reduced motion (html-only CSS is not enough).
 */
function scrollControlIntoView(target: HTMLElement): void {
    const behavior = prefersReducedMotion() ? 'instant' : 'smooth';

    target.scrollIntoView({
        block: 'center',
        inline: 'nearest',
        behavior,
    });
}

function announcementText(options: FocusFirstInvalidOptions): string {
    const summary = options.summary?.trim() ?? '';
    const description = options.description?.trim() ?? '';

    if (summary !== '' && description !== '' && summary !== description) {
        return `${summary}. ${description}`;
    }

    return summary || description;
}

/**
 * Scrolls the first invalid field into view, moves focus to it, and announces a
 * short summary once (WCAG 3.3.1). Returns the focused element, or null when
 * focus did not move.
 */
export function focusFirstInvalidField(
    options: FocusFirstInvalidOptions = {},
): HTMLElement | null {
    if (typeof document === 'undefined') {
        return null;
    }

    const root = options.getRoot?.() ?? options.root ?? document;
    let target = findFirstInvalidField(root);

    if (!target && options.fallbackSelector) {
        const fallback = document.querySelector<HTMLElement>(
            options.fallbackSelector,
        );

        if (fallback && canReceiveFocus(fallback)) {
            target = fallback;
        }
    }

    if (!target) {
        return null;
    }

    options.onBeforeFocus?.(target);
    scrollControlIntoView(target);

    const spoken = announcementText(options);

    if (spoken !== '') {
        announce(spoken, { politeness: 'assertive' });
    }

    target.focus({ preventScroll: true });

    if (document.activeElement !== target) {
        return null;
    }

    return target;
}

export type ScheduleFocusFirstInvalidHandle = {
    cancel: () => void;
};

/**
 * Runs {@link focusFirstInvalidField} once after the next paints (and after
 * optional `waitUntil`), so Inertia `onError` and a closing step-up dialog have
 * committed `aria-invalid`. Cancels cleanly when the form becomes inactive.
 */
export function scheduleFocusFirstInvalidField(
    options: FocusFirstInvalidOptions = {},
): ScheduleFocusFirstInvalidHandle {
    if (typeof window === 'undefined') {
        return { cancel: () => undefined };
    }

    let isCancelled = false;
    let outerFrame = 0;
    let innerFrame = 0;
    let pollTimeout = 0;
    let waitedMs = 0;

    const cancel = () => {
        isCancelled = true;
        window.cancelAnimationFrame(outerFrame);
        window.cancelAnimationFrame(innerFrame);
        window.clearTimeout(pollTimeout);
    };

    const runOnce = () => {
        if (isCancelled || options.signal?.aborted) {
            return;
        }

        if (options.waitUntil && !options.waitUntil()) {
            if (waitedMs >= WAIT_POLL_MAX_MS) {
                options.onComplete?.(focusFirstInvalidField(options));

                return;
            }

            waitedMs += WAIT_POLL_MS;
            pollTimeout = window.setTimeout(runOnce, WAIT_POLL_MS);

            return;
        }

        options.onComplete?.(focusFirstInvalidField(options));
    };

    outerFrame = window.requestAnimationFrame(() => {
        innerFrame = window.requestAnimationFrame(runOnce);
    });

    options.signal?.addEventListener('abort', cancel, { once: true });

    return { cancel };
}
