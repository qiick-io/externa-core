import { act, renderHook } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vite-plus/test';
import { useTwoFactorAuth } from './use-two-factor-auth';

const { visit } = vi.hoisted(() => ({ visit: vi.fn() }));

vi.mock('@inertiajs/react', () => ({ router: { visit } }));
vi.mock('@/routes/two-factor', () => ({
    qrCode: { url: () => '/user/two-factor-qr-code' },
    recoveryCodes: { url: () => '/user/two-factor-recovery-codes' },
    secretKey: { url: () => '/user/two-factor-secret-key' },
}));

const challenge = () =>
    new Response(
        JSON.stringify({
            redirect: '/settings/security/confirm-two-factor?challenge=abc',
        }),
        { status: 423 },
    );

describe('useTwoFactorAuth recovery codes', () => {
    afterEach(() => {
        visit.mockReset();
        vi.unstubAllGlobals();
    });

    it('leaves the page alone when the codes are only prefetched', async () => {
        vi.stubGlobal('fetch', vi.fn().mockResolvedValue(challenge()));
        const { result } = renderHook(() => useTwoFactorAuth());

        await act(() => result.current.fetchRecoveryCodes(false));

        // A later click on "turn off" must not race a navigation nobody asked for.
        expect(visit).not.toHaveBeenCalled();
        expect(result.current.errors).toEqual([]);
    });

    it('opens the confirmation when the person asks for the codes', async () => {
        vi.stubGlobal('fetch', vi.fn().mockResolvedValue(challenge()));
        const { result } = renderHook(() => useTwoFactorAuth());

        await act(() => result.current.fetchRecoveryCodes());

        expect(visit).toHaveBeenCalledWith(
            '/settings/security/confirm-two-factor?challenge=abc',
        );
    });
});
