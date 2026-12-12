import { Form, Head } from '@inertiajs/react';
import { CircleCheck } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import TextLink from '@/components/text-link';
import { Alert, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import {
    Field,
    FieldError,
    FieldGroup,
    FieldLabel,
} from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import AuthLayout from '@/layouts/auth-layout';
import { login } from '@/routes';
import { email } from '@/routes/password';
import { examplePlaceholder } from '@/lib/example-placeholder';

/**
 * Request a password reset link.
 */
export default function ForgotPassword({ status }: { status?: string }) {
    const { t } = useTranslation();

    return (
        <AuthLayout
            title={t('auth.forgotPassword.title')}
            description={t('auth.forgotPassword.description')}
        >
            <Head title={t('auth.forgotPassword.head')} />

            {status && (
                <Alert variant="success" role="status" className="mb-4">
                    <CircleCheck />
                    <AlertTitle className="line-clamp-none">
                        {status}
                    </AlertTitle>
                </Alert>
            )}

            <div className="space-y-6">
                <Form {...email.form()} noValidate>
                    {({ processing, errors }) => (
                        <FieldGroup>
                            <Field
                                data-invalid={errors.email ? true : undefined}
                            >
                                <FieldLabel htmlFor="email">
                                    {t('common.emailAddress')}
                                </FieldLabel>
                                <Input
                                    id="email"
                                    type="email"
                                    name="email"
                                    autoComplete="off"
                                    // oxlint-disable-next-line jsx-a11y/no-autofocus -- focus primary field when surface opens
                                    autoFocus
                                    placeholder={examplePlaceholder(
                                        'email@example.com',
                                    )}
                                    aria-invalid={
                                        errors.email ? true : undefined
                                    }
                                    aria-describedby={
                                        errors.email ? 'email-error' : undefined
                                    }
                                />
                                <FieldError id="email-error">
                                    {errors.email}
                                </FieldError>
                            </Field>

                            <div className="my-6 flex items-center justify-start">
                                <Button
                                    className="w-full"
                                    disabled={processing}
                                    data-test="email-password-reset-link-button"
                                >
                                    {processing && <Spinner />}
                                    {t('auth.forgotPassword.submit')}
                                </Button>
                            </div>
                        </FieldGroup>
                    )}
                </Form>

                <div className="space-x-1 text-center text-sm text-muted-foreground">
                    <span>{t('auth.forgotPassword.orReturn')}</span>
                    <TextLink href={login()}>
                        {t('auth.forgotPassword.logIn')}
                    </TextLink>
                </div>
            </div>
        </AuthLayout>
    );
}
