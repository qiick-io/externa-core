/**
 * Picks the first string validation message from an Inertia onError bag.
 */
export function firstInertiaError(
    errors: Record<string, string | undefined>,
    fallback: string,
): string {
    for (const message of Object.values(errors)) {
        if (typeof message === 'string' && message.length > 0) {
            return message;
        }
    }

    return fallback;
}
