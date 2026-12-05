import { useRef } from 'react';

/**
 * Focus return for an overlay opened without a Radix trigger: a keyboard
 * shortcut, a server response or a plain button. Remembers what had focus when it opened and
 * returns there on close. A supplied selector takes priority when the invoking control can be
 * replaced. If neither can receive focus, it focuses the page's main landmark (WCAG 2.4.3).
 * Spread the handlers on the overlay content and compose with an existing `onOpenAutoFocus` by calling
 * `rememberOpener()` first.
 */
export function useReturnFocus(preferredTargetSelector?: string) {
    const openerRef = useRef<HTMLElement | null>(null);
    const preferredTargetSelectorRef = useRef<string | undefined>(undefined);

    const rememberOpener = (): void => {
        preferredTargetSelectorRef.current = preferredTargetSelector;
        const opener = document.activeElement;
        openerRef.current =
            opener instanceof HTMLElement && opener !== document.body
                ? opener
                : null;
    };

    return {
        rememberOpener,
        onOpenAutoFocus: rememberOpener,
        onCloseAutoFocus: (event: Event): void => {
            const opener = openerRef.current;
            openerRef.current = null;
            event.preventDefault();

            // The caller can clear its selection before the closing animation ends.
            const selector = preferredTargetSelectorRef.current;
            const preferredTarget = selector
                ? document.querySelector<HTMLElement>(selector)
                : null;
            preferredTargetSelectorRef.current = undefined;

            for (const target of [preferredTarget, opener]) {
                if (target?.isConnected && !target.matches(':disabled')) {
                    target.focus({ preventScroll: true });

                    if (document.activeElement === target) {
                        return;
                    }
                }
            }

            document
                .querySelector<HTMLElement>('#main-content')
                ?.focus({ preventScroll: true });
        },
    };
}
