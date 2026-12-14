// Adapted from https://github.com/qiick-io/instituta-core/pull/480.
import { Form, Head, useHttp } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { PasswordInput } from '@/components/password-input';
import { Button } from '@/components/ui/button';
import {
    Field,
    FieldDescription,
    FieldError,
    FieldGroup,
    FieldLabel,
} from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import AuthLayout from '@/layouts/auth-layout';
import { store, validate } from '@/routes/setup';
import { useFocusFirstInvalid } from '@/hooks/use-focus-first-invalid';

/** First-run account form using the Excubia auth setup pattern and a fragment-only link. */
export default function Setup({
    defaultOrganisationName,
    passwordRules,
}: {
    defaultOrganisationName: string;
    passwordRules: string;
}) {
    const { t } = useTranslation();
    const { cancel, processing, submit, transform } = useHttp<{
        setup_token: string;
    }>();
    const [setupToken, setSetupToken] = useState<string | null>(null);
    const [hasRejectedLink, setHasRejectedLink] = useState(false);

    useEffect(() => {
        let isMounted = true;

        function verifyFragment() {
            const fragment = window.location.hash;
            const token = new URLSearchParams(fragment.slice(1)).get('token');
            cancel();

            if (!token) {
                setSetupToken(null);

                return;
            }

            const isCurrentLink = () =>
                isMounted && window.location.hash === fragment;

            transform(() => ({ setup_token: token }));
            void submit(validate(), {
                onStart: () => {
                    setSetupToken(null);
                    setHasRejectedLink(false);
                },
                onHttpException: (response) => {
                    if (isCurrentLink() && response.status === 403) {
                        setHasRejectedLink(true);
                    }
                },
                onSuccess: () => {
                    if (isCurrentLink()) {
                        setSetupToken(token);
                    }
                },
                onFinish: () => {
                    if (isCurrentLink()) {
                        window.history.replaceState(
                            window.history.state,
                            '',
                            window.location.pathname + window.location.search,
                        );
                    }
                },
            }).catch(() => {
                // Rejected or unreachable links leave the operator instructions visible.
            });
        }

        verifyFragment();
        window.addEventListener('hashchange', verifyFragment);

        return () => {
            isMounted = false;
            window.removeEventListener('hashchange', verifyFragment);
            cancel();
        };
    }, [cancel, submit, transform]);

    return (
        <AuthLayout
            title={t('auth.setup.title')}
            description={setupToken ? t('auth.setup.description') : ''}
        >
            <Head title={t('auth.setup.title')} />
            {setupToken ? (
                <FirstOwnerForm
                    setupToken={setupToken}
                    defaultOrganisationName={defaultOrganisationName}
                    passwordRules={passwordRules}
                />
            ) : (
                <div
                    className="space-y-2 text-sm text-muted-foreground"
                    role="status"
                >
                    {hasRejectedLink && <p>{t('auth.setup.invalidLink')}</p>}
                    <p>
                        {processing
                            ? t('auth.setup.checkingLink')
                            : t('auth.setup.getLink')}
                    </p>
                </div>
            )}
        </AuthLayout>
    );
}

/** Uses the same field and password controls as the other auth pages. */
function FirstOwnerForm({
    setupToken,
    defaultOrganisationName,
    passwordRules,
}: {
    setupToken: string;
    defaultOrganisationName: string;
    passwordRules: string;
}) {
    const { t } = useTranslation();

    return (
        <Form
            {...store.form()}
            transform={(formData) => ({ ...formData, setup_token: setupToken })}
            resetOnSuccess={['password', 'password_confirmation']}
            noValidate
        >
            {({ errors, processing }) => (
                <>
                    <FocusValidationErrors
                        errors={errors}
                        isProcessing={processing}
                    />
                    <FieldGroup className="gap-6">
                        <p className="text-sm text-muted-foreground">
                            {t('auth.setup.requiredHint')}
                        </p>
                        <SetupField
                            name="organisation_name"
                            label={t('auth.setup.organisationName')}
                            autoComplete="organization"
                            defaultValue={defaultOrganisationName}
                            description={t('auth.setup.organisationNameHint')}
                            error={errors.organisation_name}
                        />
                        <SetupField
                            name="first_name"
                            label={t('common.firstName')}
                            autoComplete="given-name"
                            error={errors.first_name}
                            isRequired
                        />
                        <SetupField
                            name="last_name"
                            label={t('common.lastName')}
                            autoComplete="family-name"
                            error={errors.last_name}
                        />
                        <SetupField
                            name="email"
                            label={t('common.emailAddress')}
                            type="email"
                            autoComplete="username"
                            error={errors.email}
                            isRequired
                        />
                        <SetupField
                            name="password"
                            label={t('common.password')}
                            type="password"
                            autoComplete="new-password"
                            isNewPassword
                            passwordRules={passwordRules}
                            error={errors.password}
                            isRequired
                        />
                        <SetupField
                            name="password_confirmation"
                            label={t('common.confirmPassword')}
                            type="password"
                            autoComplete="new-password"
                            error={errors.password_confirmation}
                            isRequired
                        />
                        <Button
                            type="submit"
                            className="w-full"
                            disabled={processing}
                            data-test="create-first-owner"
                        >
                            {processing && <Spinner />}
                            {t('auth.setup.submit')}
                        </Button>
                    </FieldGroup>
                </>
            )}
        </Form>
    );
}

/** Associates each control with its validation error and appropriate autofill purpose. */
function SetupField({
    name,
    label,
    type,
    autoComplete,
    passwordRules,
    error,
    defaultValue,
    description,
    isRequired,
    isNewPassword,
}: {
    name: string;
    label: string;
    type?: 'email' | 'password';
    autoComplete: string;
    passwordRules?: string;
    error?: string;
    defaultValue?: string;
    description?: string;
    isRequired?: boolean;
    /** The password the owner chooses: the shared strength meter and guidance. */
    isNewPassword?: boolean;
}) {
    const isEmail = type === 'email';
    const describedBy = [
        description ? `${name}-description` : undefined,
        error ? `${name}-error` : undefined,
    ]
        .filter(Boolean)
        .join(' ');
    const inputProps = {
        id: name,
        name,
        autoComplete,
        required: isRequired,
        'aria-invalid': error ? true : undefined,
        'aria-describedby': describedBy || undefined,
    };

    return (
        <Field data-invalid={error ? true : undefined}>
            <FieldLabel htmlFor={name}>
                {label}
                {isRequired && ' *'}
            </FieldLabel>
            {type === 'password' ? (
                <PasswordInput
                    {...inputProps}
                    {...{ passwordrules: passwordRules }}
                    isNewPassword={isNewPassword}
                />
            ) : (
                <Input
                    {...inputProps}
                    type={isEmail ? 'email' : 'text'}
                    defaultValue={defaultValue}
                    autoCapitalize={isEmail ? 'none' : undefined}
                    spellCheck={isEmail ? false : undefined}
                />
            )}
            {description && (
                <FieldDescription id={`${name}-description`}>
                    {description}
                </FieldDescription>
            )}
            <FieldError id={`${name}-error`}>{error}</FieldError>
        </Field>
    );
}

function FocusValidationErrors({
    errors,
    isProcessing = false,
}: {
    errors: Record<string, unknown>;
    isProcessing?: boolean;
}) {
    const { t } = useTranslation();
    useFocusFirstInvalid(errors, {
        summary: t('a11y.fixHighlightedFields'),
        isProcessing,
    });

    return null;
}
