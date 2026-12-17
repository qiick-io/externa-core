import { cleanup, render } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vite-plus/test';
import { FlashToasts } from './flash-toasts';

const announceFlashDelivery = vi.fn();
const flashHandlers: Array<(event: Event) => void> = [];

vi.mock('@/lib/flash-delivery', () => ({
    announceFlashDelivery: (...args: unknown[]) =>
        announceFlashDelivery(...args),
}));

vi.mock('@inertiajs/react', () => ({
    router: {
        on: (eventName: string, handler: (event: Event) => void) => {
            if (eventName === 'flash') {
                flashHandlers.push(handler);
            }

            return () => {
                const index = flashHandlers.indexOf(handler);

                if (index >= 0) {
                    flashHandlers.splice(index, 1);
                }
            };
        },
    },
}));

afterEach(() => {
    cleanup();
    announceFlashDelivery.mockClear();
    flashHandlers.length = 0;
});

describe('FlashToasts', () => {
    it('forwards each flash event delivery without remount or history replay (FB1)', () => {
        const { unmount } = render(<FlashToasts />);

        expect(flashHandlers).toHaveLength(1);

        const deliveryA = { flash: { success: 'Saved' } };
        const deliveryB = { flash: { success: 'Saved' } };

        flashHandlers[0](
            new CustomEvent('flash', {
                detail: deliveryA,
            }),
        );
        flashHandlers[0](
            new CustomEvent('flash', {
                detail: deliveryB,
            }),
        );

        expect(announceFlashDelivery).toHaveBeenCalledTimes(2);
        expect(announceFlashDelivery).toHaveBeenNthCalledWith(1, deliveryA);
        expect(announceFlashDelivery).toHaveBeenNthCalledWith(2, deliveryB);

        unmount();
        render(<FlashToasts />);

        // Remount must not replay A or B; only a new flash event announces.
        expect(announceFlashDelivery).toHaveBeenCalledTimes(2);

        flashHandlers[0](
            new CustomEvent('flash', {
                detail: deliveryA,
            }),
        );

        expect(announceFlashDelivery).toHaveBeenCalledTimes(3);
        expect(announceFlashDelivery).toHaveBeenLastCalledWith(deliveryA);
    });
});
