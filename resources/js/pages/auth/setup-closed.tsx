import { Head } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import { SetupClosed } from '@/components/auth/setup-closed';
import AuthLayout from '@/layouts/auth-layout';
import { login } from '@/routes';

/**
 * Closed setup screen: registry SetupClosed inside the auth chrome.
 * An empty description hides the layout heading so SetupClosed owns the title.
 */
export default function SetupClosedPage() {
    const { t } = useTranslation();
    const title = t('setupClosed.title');

    return (
        <AuthLayout title={title} description="">
            <Head title={title} />
            <SetupClosed signInHref={login.url()} />
        </AuthLayout>
    );
}
