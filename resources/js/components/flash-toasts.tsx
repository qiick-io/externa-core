import { router } from '@inertiajs/react';
import { useEffect } from 'react';
import { announceFlashDelivery } from '@/lib/flash-delivery';

/**
 * Surfaces Inertia flash deliveries through `@/lib/toast`.
 *
 * Each `router.on('flash')` delivery announces once (structured `toast` and
 * legacy success/error/warning strings), so two operations with the same copy
 * both toast and a remount or history restore cannot replay a spent delivery
 * (docs/notifications.md FB1). API-key secret flash keys stay for the page.
 */
export function FlashToasts() {
    useEffect(() => {
        return router.on('flash', (event) => {
            announceFlashDelivery((event as CustomEvent).detail);
        });
    }, []);

    return null;
}
