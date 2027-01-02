import { describe, expect, it, vi } from 'vite-plus/test';
import { installNonInertiaErrorToast } from './non-inertia-error';

function dispatch(headers: Record<string, unknown>) {
    let handler: Parameters<
        Parameters<typeof installNonInertiaErrorToast>[0]['on']
    >[1] = () => {};
    const showError = vi.fn();
    installNonInertiaErrorToast(
        { on: (_type, callback) => (handler = callback) },
        showError,
    );
    const preventDefault = vi.fn();
    handler({ detail: { response: { headers } }, preventDefault });

    return { showError, preventDefault };
}

describe('installNonInertiaErrorToast', () => {
    it('replaces the modal of a non-Inertia error response with the toast', () => {
        const { showError, preventDefault } = dispatch({
            'content-type': 'text/html',
        });

        expect(preventDefault).toHaveBeenCalledOnce();
        expect(showError).toHaveBeenCalledOnce();
    });

    it('leaves an Inertia error page to Inertia, whatever the header case', () => {
        const { showError, preventDefault } = dispatch({ 'X-Inertia': 'true' });

        expect(preventDefault).not.toHaveBeenCalled();
        expect(showError).not.toHaveBeenCalled();
    });
});
