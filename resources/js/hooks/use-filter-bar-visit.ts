import { router } from '@inertiajs/react';
import { useCallback, useLayoutEffect, useRef } from 'react';

type FilterBarVisitOptions = {
    /** The props the list needs, for an Inertia partial reload (`['users']`). */
    only?: string[];
    /** After the server answered: clear the row selection, and so on. */
    onSuccess?: () => void;
};

/**
 * Applies filter bar changes as an Inertia visit to the same page with the new query: the
 * given parameters are set (or dropped when `null` or `''`), the page parameter is reset and
 * the other parameters stay. The visit replaces the history entry and keeps scroll and state,
 * so the address is the shareable state of the list.
 *
 * The address only changes once Inertia responds, so a second change while one is in flight
 * starts from the pending query: the debounced search can never bring back a filter that was
 * just cleared.
 *
 * @returns `visit(params)`, stable across renders.
 */
export function useFilterBarVisit({
    only,
    onSuccess,
}: FilterBarVisitOptions = {}): (
    params: Record<string, string | null>,
) => void {
    const pendingVisit = useRef<URL | null>(null);
    const latestOptions = useRef({ only, onSuccess });

    useLayoutEffect(() => {
        latestOptions.current = { only, onSuccess };
    }, [only, onSuccess]);

    return useCallback((params: Record<string, string | null>) => {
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

        pendingVisit.current = url;
        router.get(
            url.pathname + url.search,
            {},
            {
                only: latestOptions.current.only,
                preserveScroll: true,
                preserveState: true,
                replace: true,
                onSuccess: () => latestOptions.current.onSuccess?.(),
                onFinish: () => {
                    if (pendingVisit.current === url) {
                        pendingVisit.current = null;
                    }
                },
            },
        );
    }, []);
}
