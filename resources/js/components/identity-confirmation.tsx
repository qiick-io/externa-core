import { useEffect, useMemo, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { StepUpDialog } from '@/components/step-up-dialog';
import {
    identityTransport,
    listenForIdentityConfirmation,
} from '@/lib/identity-confirmation';
import type { IdentityPrompt } from '@/lib/identity-confirmation';
import { edit as editSecurity } from '@/routes/security';

/** Presents server challenges in a single shared dialog without replacing the draft. */
export function IdentityConfirmation() {
    const { t } = useTranslation();
    const [prompt, setPrompt] = useState<IdentityPrompt | null>(null);
    const [promptSequence, setPromptSequence] = useState(0);
    const context = prompt?.challenge.context;
    const transport = useMemo(
        () => identityTransport(context ?? 'recent'),
        [context],
    );

    const active = useRef<IdentityPrompt | null>(null);
    useEffect(
        () =>
            listenForIdentityConfirmation((next) => {
                active.current?.finish();
                active.current = next;
                setPromptSequence((sequence) => sequence + 1);
                setPrompt(next);
            }),
        [],
    );

    useEffect(() => {
        const signal = prompt?.signal;
        const close = () => {
            if (active.current === prompt) {
                active.current = null;
                setPrompt(null);
            }
        };

        if (signal?.aborted) {
            close();
        }

        signal?.addEventListener('abort', close, { once: true });

        return () => signal?.removeEventListener('abort', close);
    }, [prompt]);

    const reason = prompt?.challenge.purpose;
    function describeAction() {
        switch (reason) {
            case 'profile.destroy':
                return t('stepUp.deleteAccountDescription');
            case 'profile.update':
                return t('stepUp.changeEmailDescription');
            case 'user-password.update':
                return t('stepUp.changePasswordDescription');
            case 'passkey.destroy':
                return t('stepUp.removePasskeyDescription');
            case 'passport.authorizations.approve':
                return t('stepUp.connectAppDescription');
            case 'sessions.destroy':
            case 'sessions.destroy-others':
            case 'users.revoke-browser-sessions':
            case 'users.revoke-all-browser-sessions':
                return t('stepUp.revokeSessionsDescription');
            default:
                return t('stepUp.continueDescription');
        }
    }

    return (
        <StepUpDialog
            key={promptSequence}
            open={prompt !== null}
            transport={transport}
            expired={prompt?.expired}
            description={describeAction()}
            typedName={prompt?.challenge.typed_name ?? undefined}
            returnFocusTargetSelector={
                reason === 'passport.authorizations.approve'
                    ? '[data-test="mcp-oauth-consent"] button[type="submit"]'
                    : undefined
            }
            recoveryHref={editSecurity.url()}
            onCancel={() => {
                prompt?.finish();
                setPrompt(null);
                active.current = null;
            }}
            onConfirmed={(confirmation) => {
                prompt?.finish(confirmation);
                active.current = null;
                setPrompt(null);
            }}
        />
    );
}
