import { Form, Head, router } from '@inertiajs/react';
import { UserCancelledError } from '@laravel/passkeys';
import { usePasskeyVerify } from '@laravel/passkeys/react';
import { KeyRound } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import PasswordInput from '@/components/password-input';
import { Button } from '@/components/ui/button';
import {
    Field,
    FieldError,
    FieldGroup,
    FieldLabel,
    FieldSeparator,
} from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import AuthLayout from '@/layouts/auth-layout';
import { confirm, confirmOptions } from '@/routes/passkey';
import { store } from '@/routes/password/confirm';
import { store as storeWithCode } from '@/routes/two-factor-confirmation';

type Props = {
    canManagePasskeys?: boolean;
    hasPasskeys?: boolean;
    /** Managing the authenticator also needs a current code (or a passkey). */
    requiresCode?: boolean;
    /** No authenticator app: only a passkey confirms the change. */
    isPasskeyOnly?: boolean;
    /** The one change this confirmation is for, shown to the person. */
    challenge?: string;
    operation?: string;
    passkeyName?: string | null;
};

/**
 * Confirm password before sensitive actions, with optional passkey confirmation.
 *
 * Passkey confirm is click-only (`autofill: false`) — same lesson as login: shared
 * package isLoading must not hang the page on mount. Password form stays usable
 * while a passkey ceremony is in progress.
 */
export default function ConfirmPassword({
    canManagePasskeys = false,
    hasPasskeys = false,
    requiresCode = false,
    isPasskeyOnly = false,
    challenge,
    operation,
    passkeyName,
}: Props) {
    const { t } = useTranslation();

    const {
        verify,
        isLoading: verifyingPasskey,
        error: passkeyError,
        errorInstance: passkeyErrorInstance,
        isSupported: passkeysSupported,
    } = usePasskeyVerify({
        // ponytail: no autofill on confirm — package isLoading would block the CTA
        // until a hung ceremony resolves; upgrade path: Passkeys.autofill() separately.
        autofill: false,
        routes: {
            options: confirmOptions.url(),
            submit: confirm.url(
                challenge ? { query: { challenge } } : undefined,
            ),
        },
        onSuccess: (response) => {
            if (response.redirect) {
                router.visit(response.redirect);
            } else {
                router.visit('/');
            }
        },
    });

    const showPasskeyConfirm =
        canManagePasskeys && hasPasskeys && passkeysSupported;

    const passkeyErrorMessage =
        passkeyErrorInstance instanceof UserCancelledError
            ? t('auth.confirmPassword.passkeyCancelled')
            : passkeyError;

    return (
        <AuthLayout
            title={t('auth.confirmPassword.title')}
            description={t(
                isPasskeyOnly
                    ? 'auth.confirmPassword.passkeyOnlyDescription'
                    : requiresCode
                      ? 'auth.confirmPassword.codeDescription'
                      : 'auth.confirmPassword.description',
            )}
        >
            <Head title={t('auth.confirmPassword.head')} />

            {operation && (
                <p
                    className="mb-6 text-sm font-medium"
                    data-test="factor-operation"
                >
                    {t(`auth.confirmPassword.operations.${operation}`, {
                        name: passkeyName ?? '',
                    })}
                </p>
            )}

            {!isPasskeyOnly && (
                <Form
                    {...(requiresCode ? storeWithCode.form() : store.form())}
                    resetOnSuccess={['password', 'code']}
                    noValidate
                >
                    {({ processing, errors }) => (
                        <FieldGroup className="gap-6">
                            {challenge && (
                                <input
                                    type="hidden"
                                    name="challenge"
                                    value={challenge}
                                />
                            )}
                            <Field
                                data-invalid={
                                    errors.password ? true : undefined
                                }
                            >
                                <FieldLabel htmlFor="password">
                                    {t('common.password')}
                                </FieldLabel>
                                <PasswordInput
                                    id="password"
                                    name="password"
                                    placeholder={t('common.password')}
                                    autoComplete="current-password"
                                    // oxlint-disable-next-line jsx-a11y/no-autofocus -- focus primary field when surface opens
                                    autoFocus
                                    aria-invalid={
                                        errors.password ? true : undefined
                                    }
                                    aria-describedby={
                                        errors.password
                                            ? 'password-error'
                                            : undefined
                                    }
                                />
                                <FieldError id="password-error">
                                    {errors.password}
                                </FieldError>
                            </Field>

                            {requiresCode && (
                                <Field
                                    data-invalid={
                                        errors.code ? true : undefined
                                    }
                                >
                                    <FieldLabel htmlFor="code">
                                        {t('auth.twoFactorChallenge.authTitle')}
                                    </FieldLabel>
                                    <Input
                                        id="code"
                                        name="code"
                                        inputMode="numeric"
                                        autoComplete="one-time-code"
                                        required
                                        aria-invalid={
                                            errors.code ? true : undefined
                                        }
                                        aria-describedby={
                                            errors.code
                                                ? 'code-error'
                                                : undefined
                                        }
                                    />
                                    <FieldError id="code-error">
                                        {errors.code}
                                    </FieldError>
                                </Field>
                            )}

                            <div className="flex items-center">
                                <Button
                                    className="w-full"
                                    disabled={processing}
                                    data-test="confirm-password-button"
                                >
                                    {processing && <Spinner />}
                                    {t('auth.confirmPassword.submit')}
                                </Button>
                            </div>
                        </FieldGroup>
                    )}
                </Form>
            )}

            {showPasskeyConfirm && (
                <div className="mt-6 flex flex-col gap-3">
                    {!isPasskeyOnly && (
                        <FieldSeparator className="my-0">
                            {t('auth.confirmPassword.orConfirmWithPasskey')}
                        </FieldSeparator>
                    )}
                    <Button
                        type="button"
                        variant="outline"
                        className="w-full"
                        disabled={verifyingPasskey}
                        data-test="passkey-confirm-button"
                        aria-busy={verifyingPasskey}
                        onClick={() => void verify()}
                    >
                        {verifyingPasskey ? <Spinner /> : <KeyRound />}
                        {t('auth.confirmPassword.passkey')}
                    </Button>
                    <FieldError id="passkey-confirm-error">
                        {passkeyErrorMessage}
                    </FieldError>
                </div>
            )}
        </AuthLayout>
    );
}
