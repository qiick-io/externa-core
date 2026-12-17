import type { Page, ReloadOptions } from '@inertiajs/core';
import { router } from '@inertiajs/react';
import { jsonRequestHeaders } from '@/lib/csrf';

type TrashTotalReloadOptions = Pick<
    ReloadOptions,
    'onSuccess' | 'onFinish' | 'onError' | 'onHttpException' | 'onNetworkError'
>;

type PageIdentityForPartial = Pick<Page, 'component' | 'url' | 'version'>;

/**
 * Parses a non-negative integer count. Invalid values return null.
 */
export function parseTrashTotalCount(value: unknown): number | null {
    return typeof value === 'number' && Number.isInteger(value) && value >= 0
        ? value
        : null;
}

/**
 * Accepts trashTotal only when the key is present on this props object.
 * Inertia partial reloads merge omitted props from the current page before
 * onSuccess, so callers must pass the raw response props (EXT989-M3).
 */
export function trashTotalFromPartialResponseProps(
    props: Record<string, unknown>,
): number | null {
    if (!Object.prototype.hasOwnProperty.call(props, 'trashTotal')) {
        return null;
    }

    return parseTrashTotalCount(props.trashTotal);
}

/**
 * @deprecated Prefer {@link trashTotalFromPartialResponseProps} on the raw
 * partial response. Merged Inertia pages can still carry a stale trashTotal.
 */
export function trashTotalFromPage(page: Page): number | null {
    return trashTotalFromPartialResponseProps(
        page.props as Record<string, unknown>,
    );
}

/**
 * Fetches only `trashTotal` as a raw Inertia partial response and accepts the
 * count only when that response includes the key (fail closed on omit/merge).
 */
export async function fetchFreshFilesTrashTotal(
    page: PageIdentityForPartial,
): Promise<number | null> {
    const response = await fetch(page.url, {
        method: 'GET',
        credentials: 'same-origin',
        headers: {
            ...jsonRequestHeaders(),
            Accept: 'text/html, application/xhtml+xml',
            'X-Inertia': 'true',
            'X-Inertia-Version': String(page.version ?? ''),
            'X-Inertia-Partial-Component': page.component,
            'X-Inertia-Partial-Data': 'trashTotal',
        },
    });

    if (!response.ok) {
        throw new Error(`HTTP ${response.status}`);
    }

    const payload = (await response.json()) as {
        props?: Record<string, unknown>;
    };
    const props = payload.props ?? {};
    const trashTotal = trashTotalFromPartialResponseProps(props);

    if (trashTotal !== null) {
        router.replaceProp('trashTotal', trashTotal);
    }

    return trashTotal;
}

/**
 * Revalidates the unfiltered onlyTrashed count on the Inertia page (list
 * mutations). Empty trash confirmation uses {@link fetchFreshFilesTrashTotal}
 * so an omitted field cannot unlock a previously loaded count.
 */
export function reloadFilesTrashTotal(
    options: TrashTotalReloadOptions = {},
): void {
    // reload() already preserves scroll and state.
    router.reload({
        only: ['trashTotal'],
        ...options,
    });
}
