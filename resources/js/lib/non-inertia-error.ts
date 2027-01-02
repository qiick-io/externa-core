type HttpExceptionEvent = {
    detail: { response: { headers: Record<string, unknown> } };
    preventDefault(): void;
};

type InertiaRouter = {
    on(
        type: 'httpException',
        callback: (event: HttpExceptionEvent) => void,
    ): unknown;
};

/** True for a response Inertia cannot render as a page, such as a proxy error or a plain-text 503. */
export function isNonInertiaResponse(
    headers: Record<string, unknown>,
): boolean {
    return !Object.keys(headers).some(
        (name) => name.toLowerCase() === 'x-inertia',
    );
}

/**
 * Inertia shows a non-Inertia error response in a modal that fills the window with a raw page.
 * Call `showError` (a toast with a reload) instead. Install it outside development only, so the
 * framework's debug page still shows there.
 */
export function installNonInertiaErrorToast(
    router: InertiaRouter,
    showError: () => void,
): void {
    router.on('httpException', (event) => {
        if (!isNonInertiaResponse(event.detail.response.headers)) {
            return;
        }

        event.preventDefault();
        showError();
    });
}
