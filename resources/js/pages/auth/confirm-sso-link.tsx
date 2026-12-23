import { Form, Head } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import TextLink from '@/components/text-link';
import { Button } from '@/components/ui/button';
import AuthLayout from '@/layouts/auth-layout';

type Props = {
    email: string;
    confirmation: string;
    confirmationUrl: string;
    cancelUrl: string;
};

/** Approve the provider identity returned for the proven account address. */
export default function ConfirmSsoLink({
    email,
    confirmation,
    confirmationUrl,
    cancelUrl,
}: Props) {
    const { t } = useTranslation();

    return (
        <AuthLayout
            title={t('auth.ssoLink.title')}
            description={t('auth.ssoLink.description', { email })}
        >
            <Head title={t('auth.ssoLink.title')} />
            <Form action={confirmationUrl} method="post" className="space-y-4">
                {({ processing }) => (
                    <>
                        <input
                            type="hidden"
                            name="confirmation"
                            value={confirmation}
                        />
                        <Button disabled={processing} className="w-full">
                            {t('auth.ssoLink.confirm')}
                        </Button>
                        <TextLink
                            href={cancelUrl}
                            className="block text-center text-sm"
                        >
                            {t('auth.ssoLink.cancel')}
                        </TextLink>
                    </>
                )}
            </Form>
        </AuthLayout>
    );
}
