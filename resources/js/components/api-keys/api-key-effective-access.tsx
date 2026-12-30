import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Spinner } from '@/components/ui/spinner';
import { useScrollRegion } from '@/hooks/use-scroll-region';
import { cn } from '@/lib/utils';

/** Plain-language sentences computed and localized by the product's authorization service. */
export type ApiKeyEffectiveAccessData = {
    can: string;
    cannot: string;
};

/** Show the server's description verbatim, both on a saved key and in the create drawer. */
export function ApiKeyEffectiveAccess({
    summary,
}: {
    summary: ApiKeyEffectiveAccessData;
}) {
    return (
        <div className="space-y-1 text-sm whitespace-normal">
            <p>{summary.can}</p>
            <p className="text-muted-foreground">{summary.cannot}</p>
        </div>
    );
}

/**
 * The live summary for the current selection, in a box of constant height so the form around
 * it never moves. The previous text stays, dimmed under a spinner, until the new one arrives.
 * Pass `url={null}` while there is nothing to preview, instead of unmounting the box.
 */
export function ApiKeyEffectiveAccessPreview({
    url,
    debounceMilliseconds = 0,
}: {
    url: string | null;
    /** Wait this long after the last change, so quick changes send one request. */
    debounceMilliseconds?: number;
}) {
    const { t } = useTranslation();
    const scrollRegionRef = useScrollRegion<HTMLDivElement>(
        t('a11y.scrollableContent'),
    );
    const [result, setResult] = useState<{
        url: string;
        /** `null` when the check failed. */
        summary: ApiKeyEffectiveAccessData | null;
    }>();
    const isLoading = url !== null && result?.url !== url;

    useEffect(() => {
        if (url === null) {
            return;
        }

        const controller = new AbortController();
        const timer = window.setTimeout(async () => {
            const summary = await fetchSummary(url, controller.signal);

            // A changed selection aborts its request, so a late answer never replaces a newer one.
            if (!controller.signal.aborted) {
                setResult({ url, summary });
            }
        }, debounceMilliseconds);

        return () => {
            window.clearTimeout(timer);
            controller.abort();
        };
    }, [debounceMilliseconds, url]);

    return (
        <div className="relative rounded-md border">
            <div
                ref={scrollRegionRef}
                className="h-32 overflow-y-auto rounded-md p-3 outline-hidden focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-inset"
            >
                <div
                    role="status"
                    aria-live="polite"
                    aria-busy={isLoading}
                    className={cn(isLoading && result && 'opacity-50')}
                >
                    {url !== null && result?.summary ? (
                        <ApiKeyEffectiveAccess summary={result.summary} />
                    ) : (
                        <p className="text-sm text-muted-foreground">
                            {url === null
                                ? t('apiKeys.scopes.none')
                                : result
                                  ? t('apiKeys.effectiveAccess.unavailable')
                                  : t('apiKeys.effectiveAccess.loading')}
                        </p>
                    )}
                </div>
            </div>
            {isLoading && (
                <div
                    aria-hidden="true"
                    className="pointer-events-none absolute inset-0 flex items-center justify-center"
                >
                    <Spinner />
                </div>
            )}
        </div>
    );
}

/** The server's summary, or `null` when it cannot be read. */
async function fetchSummary(
    url: string,
    signal: AbortSignal,
): Promise<ApiKeyEffectiveAccessData | null> {
    try {
        const response = await fetch(url, {
            cache: 'no-store',
            headers: { Accept: 'application/json' },
            mode: 'same-origin',
            signal,
        });

        if (!response.ok) {
            return null;
        }

        const result: Partial<ApiKeyEffectiveAccessData> | null =
            await response.json();

        return result &&
            typeof result.can === 'string' &&
            typeof result.cannot === 'string'
            ? { can: result.can, cannot: result.cannot }
            : null;
    } catch {
        return null;
    }
}
