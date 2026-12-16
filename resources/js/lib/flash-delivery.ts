import { toast } from '@/lib/toast';

type ToastChannel = typeof toast;

export type FlashToast = {
    type: 'success' | 'info' | 'warning' | 'error';
    message: string;
};

/**
 * Reads toast and legacy success/error/warning payloads from one Inertia flash
 * delivery so each producer can announce without copy-based dedupe.
 */
export function flashAnnouncementsFromEventDetail(
    detail: unknown,
): FlashToast[] {
    if (detail === null || typeof detail !== 'object') {
        return [];
    }

    const flash = (detail as { flash?: unknown }).flash;

    if (flash === null || typeof flash !== 'object') {
        return [];
    }

    const announcements: FlashToast[] = [];
    const flashToast = (flash as { toast?: unknown }).toast;

    if (flashToast !== null && typeof flashToast === 'object') {
        const type = (flashToast as { type?: unknown }).type;
        const message = (flashToast as { message?: unknown }).message;

        if (
            (type === 'success' ||
                type === 'info' ||
                type === 'warning' ||
                type === 'error') &&
            typeof message === 'string' &&
            message.length > 0
        ) {
            announcements.push({ type, message });
        }
    }

    const success = (flash as { success?: unknown }).success;
    const error = (flash as { error?: unknown }).error;
    const warning = (flash as { warning?: unknown }).warning;

    if (typeof success === 'string' && success.length > 0) {
        announcements.push({ type: 'success', message: success });
    }

    if (typeof error === 'string' && error.length > 0) {
        announcements.push({ type: 'error', message: error });
    }

    if (typeof warning === 'string' && warning.length > 0) {
        announcements.push({ type: 'warning', message: warning });
    }

    return announcements;
}

/**
 * Announces one flash delivery through `@/lib/toast`.
 *
 * Each call is one delivery: identical copy on a later call still announces.
 * Returns what was announced so tests can assert without mounting React.
 */
export function announceFlashDelivery(
    detail: unknown,
    toastChannel: ToastChannel = toast,
): FlashToast[] {
    const announcements = flashAnnouncementsFromEventDetail(detail);

    for (const announcement of announcements) {
        toastChannel[announcement.type](announcement.message);
    }

    return announcements;
}
