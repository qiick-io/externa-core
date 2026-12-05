import { Head, Link, usePage } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import AuthLayout from '@/layouts/auth-layout';
import { dashboard, login } from '@/routes';

/** Directs visitors to the app once the first-owner wizard has closed. */
export default function SetupClosed() {
    const { t } = useTranslation();
    const { auth } = usePage().props;
    const title = t('auth.setup.closedTitle');
    const isSignedIn = auth.user !== null;

    return (
        <AuthLayout
            title={title}
            description={t('auth.setup.closedDescription')}
        >
            <Head title={title} />
            <Button asChild>
                <Link href={isSignedIn ? dashboard() : login()}>
                    {isSignedIn
                        ? t('auth.setup.goToDashboard')
                        : t('auth.setup.signIn')}
                </Link>
            </Button>
        </AuthLayout>
    );
}
