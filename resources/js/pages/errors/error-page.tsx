import { Head, usePage } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import { ErrorPage as SharedErrorPage } from '@/components/error-page';
import { PageLayout } from '@/components/layout/page-layout';
import AppLayout from '@/layouts/app-layout';
import AuthLayout from '@/layouts/auth-layout';
import { dashboard, login } from '@/routes';

type ErrorStatus = 403 | 404 | 500 | 503;

/**
 * The qiick error page (app-ui `docs/error-pages.md`): shared content inside the app shell for
 * signed-in users and the auth layout for guests. Statuses 403 / 404 / 500 / 503 share this entry.
 */
export default function ErrorPage({
    status,
    isSignedIn: isSignedInProp,
    homeUrl,
    requestId,
}: {
    status: ErrorStatus;
    isSignedIn?: boolean;
    /** Optional recovery path for authenticated 404s (HomePathService). */
    homeUrl?: string;
    requestId?: string;
}) {
    const { t } = useTranslation();
    const page = usePage<{ auth?: { user?: unknown } }>();
    const isSignedIn = isSignedInProp ?? Boolean(page.props.auth?.user);
    const title = t(`errors.${status}.title`);
    const description = t(`errors.${status}.description`);
    const recoveryHref = isSignedIn
        ? (homeUrl ?? dashboard.url())
        : login.url();
    const content = (
        <div data-test="error-page">
            <SharedErrorPage
                status={status}
                recoveryHref={recoveryHref}
                isSignedIn={isSignedIn}
                requestId={requestId}
            />
        </div>
    );

    if (!isSignedIn) {
        return (
            <AuthLayout title={title} description={description}>
                <Head title={title} />
                {content}
            </AuthLayout>
        );
    }

    return (
        <AppLayout breadcrumbs={[{ title, href: recoveryHref }]} hasOwnHeading>
            <Head title={title} />
            <PageLayout>{content}</PageLayout>
        </AppLayout>
    );
}
