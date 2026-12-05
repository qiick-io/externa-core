import ErrorPage from '@/pages/errors/error-page';

/**
 * Compatibility entry: authenticated 404s now use the unified `errors/error-page`.
 * Kept so older Inertia caches and tests that still name this path resolve.
 */
export default function NotFound({
    status = 404,
    homeUrl,
}: {
    status?: 403 | 404 | 500 | 503;
    homeUrl?: string;
}) {
    return (
        <ErrorPage
            status={status === 404 ? 404 : status}
            homeUrl={homeUrl}
            isSignedIn
        />
    );
}
