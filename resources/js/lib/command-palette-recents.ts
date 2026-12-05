/**
 * The command palette's recent pages (app-ui optional pattern `command-palette`) live in
 * localStorage under one key per signed-in user, keyed by the public user id (never the email),
 * so one account never sees another's recent pages on a shared browser.
 */
const RECENT_STORAGE_PREFIX = 'externa.palette.recent';

/** The storage key of a user's recent pages. */
export function commandPaletteRecentStorageKey(publicUserId: string): string {
    return `${RECENT_STORAGE_PREFIX}.${publicUserId}`;
}

/**
 * Removes every user's recent pages except `keptStorageKey`: all of them on sign-out, the other
 * users' (and the unscoped key of earlier versions) when someone signs in.
 */
export function clearCommandPaletteRecents(keptStorageKey?: string): void {
    try {
        Object.keys(localStorage)
            .filter(
                (storageKey) =>
                    (storageKey === RECENT_STORAGE_PREFIX ||
                        storageKey.startsWith(`${RECENT_STORAGE_PREFIX}.`)) &&
                    storageKey !== keptStorageKey,
            )
            .forEach((storageKey) => localStorage.removeItem(storageKey));
    } catch {
        // Blocked storage holds no recent pages to clear.
    }
}
