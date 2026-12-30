import { Link } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';

/** Closed setup redirects the user's attention to sign-in inside the product auth layout. */
export function SetupClosed({ signInHref }: { signInHref: string }) {
    const { t } = useTranslation();
    const title = t('setupClosed.title');

    return (
        <div className="space-y-4 text-center">
            <h1 className="text-xl font-semibold">{title}</h1>
            <Button asChild>
                <Link href={signInHref}>{t('setupClosed.signIn')}</Link>
            </Button>
        </div>
    );
}
