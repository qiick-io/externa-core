import { Form, Head, usePage } from '@inertiajs/react';
import { CircleCheck } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import TextLink from '@/components/text-link';
import { Alert, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import AuthLayout from '@/layouts/auth-layout';
import { logout } from '@/routes';
import { send } from '@/routes/verification';

/**
 * Resend a verification email or confirm a signed mailbox link.
 */
export default function VerifyEmail({
    isConfirmingAddress = false,
    status,
}: {
    isConfirmingAddress?: boolean;
    status?: string;
}) {
    const { t } = useTranslation();
    const { url } = usePage();
    const verificationForm = isConfirmingAddress
        ? { action: url, method: 'post' as const }
        : send.form();

    return (
        <AuthLayout
            title={t('auth.verifyEmail.title')}
            description={t(
                isConfirmingAddress
                    ? 'auth.verifyEmail.confirmDescription'
                    : 'auth.verifyEmail.description',
            )}
        >
            <Head title={t('auth.verifyEmail.head')} />

            {status === 'verification-link-sent' && (
                <Alert variant="success" role="status" className="mb-4">
                    <CircleCheck />
                    <AlertTitle className="line-clamp-none">
                        {t('auth.verifyEmail.linkSent')}
                    </AlertTitle>
                </Alert>
            )}

            <Form {...verificationForm} className="space-y-6 text-center">
                {({ processing }) => (
                    <>
                        <Button disabled={processing} variant="secondary">
                            {processing && <Spinner />}
                            {t(
                                isConfirmingAddress
                                    ? 'auth.verifyEmail.confirm'
                                    : 'auth.verifyEmail.resend',
                            )}
                        </Button>

                        {!isConfirmingAddress && (
                            <TextLink
                                href={logout()}
                                className="mx-auto block text-sm"
                            >
                                {t('auth.verifyEmail.logOut')}
                            </TextLink>
                        )}
                    </>
                )}
            </Form>
        </AuthLayout>
    );
}
