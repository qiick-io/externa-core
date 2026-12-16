import { router } from '@inertiajs/react';

/**
 * Revalidates the unfiltered onlyTrashed count used by Empty trash.
 *
 * In-place list refreshes hit the JSON files endpoint and never touch the
 * Inertia `trashTotal` prop, so force-delete / soft-delete must reload it
 * before the Empty trash dialog reads the count (EXT989-M3).
 */
export function reloadFilesTrashTotal(): void {
    // reload() already preserves scroll and state.
    router.reload({ only: ['trashTotal'] });
}
