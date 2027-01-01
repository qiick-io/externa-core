/**
 * Revalidate private history on the server before it can restore a revoked session.
 * Based on https://github.com/qiick-io/app-ui/pull/533.
 */
export function installPrivateInertiaHistoryGuard(clearHistory: () => void) {
    const navigation = window.performance.getEntriesByType('navigation')[0] as
        | PerformanceNavigationTiming
        | undefined;

    if (navigation?.type === 'back_forward') {
        clearHistory();
    }

    function reloadFromServer(event: Event) {
        event.stopImmediatePropagation();
        document.documentElement.hidden = true;
        clearHistory();
        window.location.reload();
    }

    window.addEventListener(
        'popstate',
        (event) => {
            const page = event.state?.page as
                | ArrayBuffer
                | { props?: { auth?: { user?: unknown } } }
                | undefined;

            // Earlier releases can leave unencrypted authenticated entries in the same tab.
            if (page instanceof ArrayBuffer || page?.props?.auth?.user) {
                reloadFromServer(event);
            }
        },
        true,
    );
    window.addEventListener('pagehide', (event) => {
        if (event.persisted) {
            document.documentElement.hidden = true;
        }
    });
    window.addEventListener(
        'pageshow',
        (event) => {
            if (event.persisted) {
                reloadFromServer(event);
            }
        },
        true,
    );
}
