import { Form, Head } from '@inertiajs/react';
import { ShieldAlert, ShieldCheck } from 'lucide-react';
import { useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import SecurityController from '@/actions/App/Http/Controllers/Settings/SecurityController';
import Heading from '@/components/heading';
import type { Props as ManagePasskeysProps } from '@/components/manage-passkeys';
import ManagePasskeys from '@/components/manage-passkeys';
import { PasswordInput } from '@/components/password-input';
import TwoFactorRecoveryCodes from '@/components/two-factor-recovery-codes';
import TwoFactorSetupModal from '@/components/two-factor-setup-modal';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import {
    Field,
    FieldError,
    FieldGroup,
    FieldLabel,
} from '@/components/ui/field';
import { Separator } from '@/components/ui/separator';
import { useTwoFactorAuth } from '@/hooks/use-two-factor-auth';
import AppLayout from '@/layouts/app-layout';
import SettingsLayout from '@/layouts/settings/layout';
import { edit } from '@/routes/security';
import { disable, enable } from '@/routes/two-factor';
import { edit as editProfile } from '@/routes/profile';
import type { BreadcrumbItem } from '@/types';

type Props = {
    ssoLinkUrl?: string | null;
    canManageTwoFactor?: boolean;
    requiresConfirmation?: boolean;
    twoFactorEnabled?: boolean;
    isTwoFactorRequired?: boolean;
    twoFactorEnforcedForUser?: boolean;
} & ManagePasskeysProps;

/**
 * Password, two-factor, and passkey security settings.
 */
export default function Security({
    ssoLinkUrl,
    canManageTwoFactor = false,
    canManagePasskeys = false,
    requiresConfirmation = false,
    twoFactorEnabled = false,
    twoFactorEnforcedForUser = false,
    passkeys = [],
}: Props) {
    const { t } = useTranslation();
    const passwordInput = useRef<HTMLInputElement>(null);
    const currentPasswordInput = useRef<HTMLInputElement>(null);

    const {
        qrCodeSvg,
        hasSetupData,
        manualSetupKey,
        clearSetupData,
        fetchSetupData,
        recoveryCodesList,
        fetchRecoveryCodes,
        errors,
    } = useTwoFactorAuth();
    const [showSetupModal, setShowSetupModal] = useState<boolean>(false);

    const breadcrumbs: BreadcrumbItem[] = [
        { title: t('settings.layout.title'), href: editProfile() },
        {
            title: t('settings.security.breadcrumb'),
            href: edit(),
        },
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={t('settings.security.head')} />

            <h1 className="sr-only">{t('settings.security.head')}</h1>

            <SettingsLayout>
                <div className="space-y-12">
                    {twoFactorEnforcedForUser && (
                        <Alert data-test="two-factor-required-banner">
                            <ShieldAlert />
                            <AlertTitle>
                                {t('settings.security.requiredBannerTitle')}
                            </AlertTitle>
                            <AlertDescription>
                                {t(
                                    'settings.security.requiredBannerDescription',
                                )}
                            </AlertDescription>
                        </Alert>
                    )}

                    <div className="space-y-6">
                        <Heading
                            variant="small"
                            title={t('settings.security.passwordTitle')}
                            description={t(
                                'settings.security.passwordDescription',
                            )}
                        />

                        <Form
                            {...SecurityController.update.form()}
                            options={{
                                preserveScroll: true,
                            }}
                            resetOnError={[
                                'password',
                                'password_confirmation',
                                'current_password',
                            ]}
                            resetOnSuccess
                            onError={(formErrors) => {
                                if (formErrors.password) {
                                    passwordInput.current?.focus();
                                }

                                if (formErrors.current_password) {
                                    currentPasswordInput.current?.focus();
                                }
                            }}
                            className="space-y-6"
                            noValidate
                        >
                            {({
                                errors: formErrors,
                                processing,
                                recentlySuccessful,
                            }) => (
                                <>
                                    <FieldGroup className="gap-6">
                                        <Field
                                            data-invalid={
                                                formErrors.current_password
                                                    ? true
                                                    : undefined
                                            }
                                        >
                                            <FieldLabel htmlFor="current_password">
                                                {t(
                                                    'settings.security.currentPassword',
                                                )}
                                            </FieldLabel>

                                            <PasswordInput
                                                id="current_password"
                                                ref={currentPasswordInput}
                                                name="current_password"
                                                className="mt-1"
                                                autoComplete="current-password"
                                                placeholder={t(
                                                    'settings.security.currentPassword',
                                                )}
                                                aria-invalid={
                                                    formErrors.current_password
                                                        ? true
                                                        : undefined
                                                }
                                                aria-describedby={
                                                    formErrors.current_password
                                                        ? 'current-password-error'
                                                        : undefined
                                                }
                                            />

                                            <FieldError id="current-password-error">
                                                {formErrors.current_password}
                                            </FieldError>
                                        </Field>

                                        <Field
                                            data-invalid={
                                                formErrors.password
                                                    ? true
                                                    : undefined
                                            }
                                        >
                                            <FieldLabel htmlFor="password">
                                                {t(
                                                    'settings.security.newPassword',
                                                )}
                                            </FieldLabel>

                                            <PasswordInput
                                                id="password"
                                                ref={passwordInput}
                                                name="password"
                                                className="mt-1"
                                                isNewPassword
                                                placeholder={t(
                                                    'settings.security.newPassword',
                                                )}
                                                aria-invalid={
                                                    formErrors.password
                                                        ? true
                                                        : undefined
                                                }
                                                aria-describedby={
                                                    formErrors.password
                                                        ? 'password-error'
                                                        : undefined
                                                }
                                            />

                                            <FieldError id="password-error">
                                                {formErrors.password}
                                            </FieldError>
                                        </Field>

                                        <Field
                                            data-invalid={
                                                formErrors.password_confirmation
                                                    ? true
                                                    : undefined
                                            }
                                        >
                                            <FieldLabel htmlFor="password_confirmation">
                                                {t('common.confirmPassword')}
                                            </FieldLabel>

                                            <PasswordInput
                                                id="password_confirmation"
                                                name="password_confirmation"
                                                className="mt-1"
                                                autoComplete="new-password"
                                                placeholder={t(
                                                    'common.confirmPassword',
                                                )}
                                                aria-invalid={
                                                    formErrors.password_confirmation
                                                        ? true
                                                        : undefined
                                                }
                                                aria-describedby={
                                                    formErrors.password_confirmation
                                                        ? 'password-confirmation-error'
                                                        : undefined
                                                }
                                            />

                                            <FieldError id="password-confirmation-error">
                                                {
                                                    formErrors.password_confirmation
                                                }
                                            </FieldError>
                                        </Field>
                                    </FieldGroup>

                                    <div className="flex items-center gap-4">
                                        <Button
                                            disabled={processing}
                                            data-test="update-password-button"
                                        >
                                            {t(
                                                'settings.security.savePassword',
                                            )}
                                        </Button>

                                        {recentlySuccessful ? (
                                            <p className="animate-in text-sm text-muted-foreground duration-200 ease-in-out fade-in">
                                                {t('common.saved')}
                                            </p>
                                        ) : null}
                                    </div>
                                </>
                            )}
                        </Form>
                    </div>

                    {canManageTwoFactor && (
                        <>
                            <Separator />

                            <div className="space-y-6">
                                <Heading
                                    variant="small"
                                    title={t(
                                        'settings.security.twoFactorTitle',
                                    )}
                                    description={t(
                                        'settings.security.twoFactorDescription',
                                    )}
                                />
                                {twoFactorEnabled ? (
                                    <div className="flex flex-col items-start justify-start space-y-4">
                                        <p className="text-sm text-muted-foreground">
                                            {t('settings.security.enabledHint')}
                                        </p>

                                        <div className="relative inline">
                                            <Form {...disable.form()}>
                                                {({ processing }) => (
                                                    <Button
                                                        variant="destructive"
                                                        type="submit"
                                                        disabled={processing}
                                                    >
                                                        {t(
                                                            'settings.security.disable2fa',
                                                        )}
                                                    </Button>
                                                )}
                                            </Form>
                                        </div>

                                        <TwoFactorRecoveryCodes
                                            recoveryCodesList={
                                                recoveryCodesList
                                            }
                                            fetchRecoveryCodes={
                                                fetchRecoveryCodes
                                            }
                                            errors={errors}
                                        />
                                    </div>
                                ) : (
                                    <div className="flex flex-col items-start justify-start space-y-4">
                                        <p className="text-sm text-muted-foreground">
                                            {t(
                                                'settings.security.disabledHint',
                                            )}
                                        </p>

                                        <div>
                                            {hasSetupData ? (
                                                <Button
                                                    onClick={() =>
                                                        setShowSetupModal(true)
                                                    }
                                                >
                                                    <ShieldCheck />
                                                    {t(
                                                        'settings.security.continueSetup',
                                                    )}
                                                </Button>
                                            ) : (
                                                <Form
                                                    {...enable.form()}
                                                    onSuccess={() =>
                                                        setShowSetupModal(true)
                                                    }
                                                >
                                                    {({ processing }) => (
                                                        <Button
                                                            type="submit"
                                                            disabled={
                                                                processing
                                                            }
                                                        >
                                                            {t(
                                                                'settings.security.enable2fa',
                                                            )}
                                                        </Button>
                                                    )}
                                                </Form>
                                            )}
                                        </div>
                                    </div>
                                )}

                                <TwoFactorSetupModal
                                    isOpen={showSetupModal}
                                    onClose={() => setShowSetupModal(false)}
                                    requiresConfirmation={requiresConfirmation}
                                    twoFactorEnabled={twoFactorEnabled}
                                    qrCodeSvg={qrCodeSvg}
                                    manualSetupKey={manualSetupKey}
                                    clearSetupData={clearSetupData}
                                    fetchSetupData={fetchSetupData}
                                    errors={errors}
                                />
                            </div>
                        </>
                    )}

                    {canManagePasskeys ? (
                        <>
                            <Separator />
                            <ManagePasskeys
                                canManagePasskeys={canManagePasskeys}
                                passkeys={passkeys}
                            />
                        </>
                    ) : null}
                </div>
                {ssoLinkUrl && (
                    <Form action={ssoLinkUrl} method="post">
                        <Button variant="outline">
                            {t('auth.ssoLink.confirm')}
                        </Button>
                    </Form>
                )}
            </SettingsLayout>
        </AppLayout>
    );
}
