import { router } from '@inertiajs/react';
import { useCallback, useLayoutEffect, useRef } from 'react';

type FilterBarVisitOptions = {
    /** The props the list needs, for an Inertia partial reload (`['users']`). */
    only?: string[];
    /** After the server answered: clear the row selection, and so on. */
    onSuccess?: () => void;
};

type FilterBarVisit = (
    params: Record<string, string | null>,
    signal?: AbortSignal,
) => void;

/**
 * Applies filter bar changes as an Inertia visit to the same page with the new query: the
 * given parameters are set (or dropped when `null` or `''`), the page parameter is reset and
 * the other parameters stay. The visit replaces the history entry and keeps scroll and state,
 * so the address is the shareable state of the list.
 *
 * The address only changes once Inertia responds, so a second change while one is in flight
 * starts from the pending query: the debounced search can never bring back a filter that was
 * just cleared. Pass the `AbortSignal` from `useDebouncedSearch` so typing again cancels the
 * in-flight visit through Inertia's cancel token.
 *
 * @returns `visit(params, signal?)`, stable across renders.
 */
export function useFilterBarVisit({
    only,
    onSuccess,
}: FilterBarVisitOptions = {}): FilterBarVisit {
    const pendingVisit = useRef<URL | null>(null);
    const latestOptions = useRef({ only, onSuccess });
    const activeCancel = useRef<(() => void) | null>(null);

    useLayoutEffect(() => {
        latestOptions.current = { only, onSuccess };
    }, [only, onSuccess]);

    return useCallback((params, signal) => {
        const url = new URL(
            pendingVisit.current?.href ?? window.location.href,
            window.location.origin,
        );
        url.searchParams.delete('page');

        for (const [param, value] of Object.entries(params)) {
            if (value === null || value === '') {
                url.searchParams.delete(param);
            } else {
                url.searchParams.set(param, value);
            }
        }

        if (url.href === (pendingVisit.current ?? window.location).href) {
            return;
        }

        // A pre-aborted signal must not cancel the live visit or start a new one.
        if (signal?.aborted) {
            return;
        }

        activeCancel.current?.();
        activeCancel.current = null;

        pendingVisit.current = url;

        const abortVisit = () => {
            activeCancel.current?.();
        };

        if (signal) {
            signal.addEventListener('abort', abortVisit, { once: true });
        }

        router.get(
            url.pathname + url.search,
            {},
            {
                only: latestOptions.current.only,
                preserveScroll: true,
                preserveState: true,
                replace: true,
                onCancelToken: (cancelToken) => {
                    activeCancel.current = () => {
                        cancelToken.cancel();
                    };

                    if (signal?.aborted) {
                        cancelToken.cancel();
                    }
                },
                onSuccess: () => latestOptions.current.onSuccess?.(),
                onFinish: () => {
                    if (signal) {
                        signal.removeEventListener('abort', abortVisit);
                    }

                    if (pendingVisit.current === url) {
                        pendingVisit.current = null;
                    }

                    activeCancel.current = null;
                },
            },
        );
    }, []);
}
