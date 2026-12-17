import { describe, expect, it, vi } from 'vite-plus/test';
import { announceFlashDelivery } from './flash-delivery';

describe('announceFlashDelivery', () => {
    it('announces identical copy from two separate deliveries (FB1)', () => {
        const toastChannel = {
            success: vi.fn(),
            error: vi.fn(),
            warning: vi.fn(),
            info: vi.fn(),
        };

        announceFlashDelivery(
            { flash: { success: 'Saved' } },
            toastChannel as never,
        );
        announceFlashDelivery(
            { flash: { success: 'Saved' } },
            toastChannel as never,
        );

        expect(toastChannel.success).toHaveBeenCalledTimes(2);
        expect(toastChannel.success).toHaveBeenNthCalledWith(1, 'Saved');
        expect(toastChannel.success).toHaveBeenNthCalledWith(2, 'Saved');
    });

    it('ignores API-key flash keys that are not toast channels', () => {
        const toastChannel = {
            success: vi.fn(),
            error: vi.fn(),
            warning: vi.fn(),
            info: vi.fn(),
        };

        const announced = announceFlashDelivery(
            {
                flash: {
                    plain_text_api_key: 'secret',
                    api_key_issuance: { name: 'Key', reason: 'created' },
                    success: 'API key created.',
                },
            },
            toastChannel as never,
        );

        expect(announced).toEqual([
            { type: 'success', message: 'API key created.' },
        ]);
        expect(toastChannel.success).toHaveBeenCalledWith('API key created.');
    });

    it('does not replay success after an acknowledge merge clears toast channels (FB1)', () => {
        const toastChannel = {
            success: vi.fn(),
            error: vi.fn(),
            warning: vi.fn(),
            info: vi.fn(),
        };

        const issuedFlash = {
            plain_text_api_key: 'secret',
            api_key_issuance: { name: 'Key', reason: 'created' },
            success: 'API key created.',
        };

        announceFlashDelivery({ flash: issuedFlash }, toastChannel as never);

        const acknowledgeMerge = {
            ...issuedFlash,
            plain_text_api_key: null,
            api_key_issuance: null,
            success: null,
            error: null,
            warning: null,
            info: null,
            toast: null,
        };

        const replayed = announceFlashDelivery(
            { flash: acknowledgeMerge },
            toastChannel as never,
        );

        expect(toastChannel.success).toHaveBeenCalledTimes(1);
        expect(replayed).toEqual([]);
    });
});
