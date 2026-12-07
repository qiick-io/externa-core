import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';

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

/** Keep the live region mounted while each selection gets a fresh preview request. */
export function ApiKeyEffectiveAccessPreview({ url }: { url: string }) {
    return (
        <div role="status">
            <ApiKeyEffectiveAccessRequest key={url} url={url} />
        </div>
    );
}

/** A changed selection drops the previous result and cancels its request. */
function ApiKeyEffectiveAccessRequest({ url }: { url: string }) {
    const { t } = useTranslation();
    const [summary, setSummary] = useState<ApiKeyEffectiveAccessData | null>();

    useEffect(() => {
        const controller = new AbortController();

        async function loadSummary() {
            try {
                const response = await fetch(url, {
                    cache: 'no-store',
                    headers: { Accept: 'application/json' },
                    mode: 'same-origin',
                    signal: controller.signal,
                });

                if (!response.ok) {
                    throw new Error();
                }

                const result: Partial<ApiKeyEffectiveAccessData> | null =
                    await response.json();

                if (controller.signal.aborted) {
                    return;
                }

                setSummary(
                    result &&
                        typeof result.can === 'string' &&
                        typeof result.cannot === 'string'
                        ? { can: result.can, cannot: result.cannot }
                        : null,
                );
            } catch {
                if (!controller.signal.aborted) {
                    setSummary(null);
                }
            }
        }

        void loadSummary();

        return () => controller.abort();
    }, [url]);

    if (summary) {
        return <ApiKeyEffectiveAccess summary={summary} />;
    }

    return (
        <p
            className="text-sm text-muted-foreground"
            aria-hidden={summary === undefined ? true : undefined}
        >
            {summary === null
                ? t('apiKeys.effectiveAccess.unavailable')
                : t('apiKeys.effectiveAccess.loading')}
        </p>
    );
}
