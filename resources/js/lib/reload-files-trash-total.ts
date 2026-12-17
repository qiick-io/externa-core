import type { Page, ReloadOptions } from '@inertiajs/core';
import { router } from '@inertiajs/react';

type TrashTotalReloadOptions = Pick<
    ReloadOptions,
    'onSuccess' | 'onFinish' | 'onError' | 'onHttpException' | 'onNetworkError'
>;

/**
 * Reads the unfiltered onlyTrashed count from an Inertia page payload.
 */
export function trashTotalFromPage(page: Page): number {
    const value = (page.props as { trashTotal?: unknown }).trashTotal;

    return typeof value === 'number' && Number.isFinite(value) ? value : 0;
}

/**
 * Revalidates the unfiltered onlyTrashed count used by Empty trash.
 *
 * In-place list refreshes hit the JSON files endpoint and never touch the
 * Inertia `trashTotal` prop, so Empty trash must reload it when the dialog
 * opens (and after mutations that change the trash) before confirmation can
 * use the count (EXT989-M3).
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
