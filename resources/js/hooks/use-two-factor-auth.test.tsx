import { act, renderHook } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vite-plus/test';
import { useTwoFactorAuth } from './use-two-factor-auth';

const { identityFetch } = vi.hoisted(() => ({ identityFetch: vi.fn() }));

vi.mock('@/lib/identity-confirmation', () => ({ identityFetch }));
vi.mock('@/routes/two-factor', () => ({
    qrCode: { url: () => '/user/two-factor-qr-code' },
    recoveryCodes: { url: () => '/user/two-factor-recovery-codes' },
    secretKey: { url: () => '/user/two-factor-secret-key' },
}));

const challenge = () =>
    new Response(
        JSON.stringify({
            code: 'identity_confirmation_required',
            context: 'abc',
        }),
        { status: 423 },
    );

describe('useTwoFactorAuth recovery codes', () => {
    afterEach(() => {
        identityFetch.mockReset();
        vi.unstubAllGlobals();
    });

    it('opens no confirmation dialog when the codes are only prefetched', async () => {
        vi.stubGlobal('fetch', vi.fn().mockResolvedValue(challenge()));
        const { result } = renderHook(() => useTwoFactorAuth());

        await act(() => result.current.fetchRecoveryCodes(false));

        // A later click on "turn off" must not race a dialog nobody asked for.
        expect(identityFetch).not.toHaveBeenCalled();
        expect(result.current.errors).toEqual([]);
    });

    it('confirms when the person asks for the codes', async () => {
        identityFetch.mockResolvedValue(
            new Response(JSON.stringify(['code-one']), { status: 200 }),
        );
        const { result } = renderHook(() => useTwoFactorAuth());

        await act(() => result.current.fetchRecoveryCodes());

        expect(identityFetch).toHaveBeenCalledOnce();
        expect(result.current.recoveryCodesList).toEqual(['code-one']);
    });
});
