import { Head, router } from '@inertiajs/react';
import { useEffect } from 'react';
import { useTranslation } from 'react-i18next';
import AuthLayout from '@/layouts/auth-layout';
import { continueMethod as continueLogout } from '@/routes/oidc/logout';

/** Drop the previous history key on this origin before following the provider redirect. */
export default function OidcLogout() {
    const { t } = useTranslation();
    const title = t('auth.oidcLogout.title');

    useEffect(() => {
        router.clearHistory();
        window.location.replace(continueLogout.url());
    }, []);

    return (
        <AuthLayout
            title={title}
            description={t('auth.oidcLogout.description')}
        >
            <Head title={title} />
        </AuthLayout>
    );
}
