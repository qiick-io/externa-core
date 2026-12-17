import { describe, expect, it, vi } from 'vite-plus/test';
import {
    destructiveConfirmVisitOptions,
    flashErrorMessage,
} from './destructive-confirm-visit-options';

describe('flashErrorMessage', () => {
    it('reads a legacy error flash string', () => {
        expect(
            flashErrorMessage({
                error: 'Your session expired. Please try again.',
            }),
        ).toBe('Your session expired. Please try again.');
    });

    it('reads a structured error toast', () => {
        expect(
            flashErrorMessage({
                toast: {
                    type: 'error',
                    message: 'Something went wrong. Please try again.',
                },
            }),
        ).toBe('Something went wrong. Please try again.');
    });

    it('ignores success flash', () => {
        expect(flashErrorMessage({ success: 'Deleted.' })).toBeNull();
    });
});

describe('destructiveConfirmVisitOptions', () => {
    it('keeps the pending target when onFlash reports an error then onSuccess runs', () => {
        const setConfirmError = vi.fn();
        const onCleared = vi.fn();
        const options = destructiveConfirmVisitOptions({
            setConfirmError,
            fallbackMessage: 'Action failed.',
            onCleared,
            onFinishConfirming: vi.fn(),
        });

        options.onFlash?.({
            error: 'Your session expired. Please try again.',
        });
        options.onSuccess?.({
            flash: {
                error: 'Your session expired. Please try again.',
            },
        } as never);

        expect(setConfirmError).toHaveBeenCalledWith(
            'Your session expired. Please try again.',
        );
        expect(onCleared).not.toHaveBeenCalled();
    });

    it('clears the pending target on a real success', () => {
        const setConfirmError = vi.fn();
        const onCleared = vi.fn();
        const options = destructiveConfirmVisitOptions({
            setConfirmError,
            fallbackMessage: 'Action failed.',
            onCleared,
            onFinishConfirming: vi.fn(),
        });

        options.onFlash?.({ success: 'Deleted.' });
        options.onSuccess?.({ flash: { success: 'Deleted.' } } as never);

        expect(onCleared).toHaveBeenCalledTimes(1);
        expect(setConfirmError).toHaveBeenCalledWith(null);
    });

    it('returns false from HTTP and network handlers so Inertia keeps the page', () => {
        const setConfirmError = vi.fn();
        const options = destructiveConfirmVisitOptions({
            setConfirmError,
            fallbackMessage: 'Action failed.',
            onCleared: vi.fn(),
            onFinishConfirming: vi.fn(),
        });

        expect(options.onHttpException?.({} as never)).toBe(false);
        expect(options.onNetworkError?.(new Error('offline'))).toBe(false);
        expect(setConfirmError).toHaveBeenCalledWith('Action failed.');
    });

    it('surfaces the first validation error', () => {
        const setConfirmError = vi.fn();
        const options = destructiveConfirmVisitOptions({
            setConfirmError,
            fallbackMessage: 'Action failed.',
            onCleared: vi.fn(),
            onFinishConfirming: vi.fn(),
        });

        options.onError?.({ confirmation: 'Type the name to confirm.' });

        expect(setConfirmError).toHaveBeenCalledWith(
            'Type the name to confirm.',
        );
    });
});
