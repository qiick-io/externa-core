import { router } from '@inertiajs/react';
import { Passkeys, UserCancelledError } from '@laravel/passkeys';
import { usePasskeyRegister } from '@laravel/passkeys/react';
import { useState } from 'react';
import { ManagePasskeys as ManagePasskeysSection } from '@/components/auth/manage-passkeys';
import type { ManagePasskeysItem } from '@/components/auth/manage-passkeys';
import { formatDateTime } from '@/lib/format';
import { identityProofHeaders } from '@/lib/identity-confirmation';
import {
    destroy as destroyPasskey,
    registrationOptions,
} from '@/routes/passkey';

type PasskeyItem = {
    id: number;
    name: string;
    created_at: string | null;
    last_used_at: string | null;
};

export type Props = {
    canManagePasskeys?: boolean;
    passkeys?: PasskeyItem[];
    /** Extra Inertia props to reload after register (e.g. twoFactorEnforcedForUser). */
    reloadOnly?: string[];
};

/**
 * Wires Fortify passkey registration and deletion into `@qiick/manage-passkeys`.
 */
export default function ManagePasskeys({
    canManagePasskeys = false,
    passkeys = [],
    reloadOnly = ['passkeys', 'twoFactorEnforcedForUser'],
}: Props) {
    const [deletingPasskeyId, setDeletingPasskeyId] = useState<number | null>(
        null,
    );

    const {
        register: registerPasskey,
        isLoading: registeringPasskey,
        error: registerPasskeyError,
        errorInstance: registerPasskeyErrorInstance,
        isSupported: passkeysSupported,
    } = usePasskeyRegister({
        onSuccess: () => {
            router.reload({ only: reloadOnly });
        },
    });

    const registerErrorMessage =
        registerPasskeyErrorInstance instanceof UserCancelledError
            ? null
            : registerPasskeyError;

    if (!canManagePasskeys) {
        return null;
    }

    const unsupportedReason =
        typeof window !== 'undefined' && !window.isSecureContext
            ? 'https'
            : 'browser';

    return (
        <ManagePasskeysSection
            passkeys={passkeys.map((passkey): ManagePasskeysItem => ({
                id: passkey.id,
                name: passkey.name,
                createdAtDiff: passkey.created_at
                    ? formatDateTime(passkey.created_at)
                    : undefined,
                lastUsedAtDiff: passkey.last_used_at
                    ? formatDateTime(passkey.last_used_at)
                    : undefined,
            }))}
            isSupported={passkeysSupported}
            isRegistering={registeringPasskey}
            registerErrorMessage={registerErrorMessage}
            deletingPasskeyId={deletingPasskeyId}
            unsupportedReason={unsupportedReason}
            onRegister={(name) => {
                void (async () => {
                    // With a factor enrolled, the shared confirmation covers the options of this one ceremony.
                    const headers = await identityProofHeaders(
                        registrationOptions.url(),
                        {
                            headers: {
                                Accept: 'application/json',
                                'X-Requested-With': 'XMLHttpRequest',
                            },
                        },
                    ).catch(() => null);

                    if (!headers) {
                        return;
                    }

                    Passkeys.configure({ fetch: { headers } });

                    try {
                        await registerPasskey(name);
                    } finally {
                        // The client merges headers: blank the proof so no later ceremony sends it.
                        Passkeys.configure({
                            fetch: {
                                headers: Object.fromEntries(
                                    Object.keys(headers).map((key) => [
                                        key,
                                        '',
                                    ]),
                                ),
                            },
                        });
                    }
                })();
            }}
            onDelete={(passkeyId) => {
                setDeletingPasskeyId(passkeyId);
                router.delete(destroyPasskey.url(passkeyId), {
                    preserveScroll: true,
                    onFinish: () => {
                        setDeletingPasskeyId(null);
                    },
                });
            }}
        />
    );
}
