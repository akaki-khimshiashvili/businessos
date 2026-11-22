import { router, usePage } from '@inertiajs/react';
import { useEffect } from 'react';
import { showToast } from '@/Components/ui/Toaster';
import type { NotificationBroadcast } from '@/types/global';

/** The event a live notification arrives as, for pages that want to refresh themselves (the inbox list). */
export const NOTIFICATION_EVENT = 'bos:notification';

function isNotificationBroadcast(payload: unknown): payload is NotificationBroadcast {
    return typeof payload === 'object' && payload !== null && 'item' in payload && 'shopId' in payload;
}

/**
 * The bell refreshes itself (it is a live prop). On top of that, a new notification for the shop
 * on screen shows a toast and is passed on to the current page.
 */
export function useLiveNotifications() {
    const shopId = usePage().props.shop?.id;

    useEffect(() => {
        return router.on('live', (event) => {
            const payload = event.detail.payload;

            if (!isNotificationBroadcast(payload) || payload.shopId !== shopId) {
                return;
            }

            showToast({ message: payload.item.title, detail: payload.item.body, href: route('notifications.open', payload.item.id) });
            window.dispatchEvent(new CustomEvent<NotificationBroadcast>(NOTIFICATION_EVENT, { detail: payload }));
        });
    }, [shopId]);
}
