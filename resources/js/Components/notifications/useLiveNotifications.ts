import { router, usePage } from '@inertiajs/react';
import { useEffect } from 'react';
import { lookOf } from '@/Components/notifications/look';
import { showToast } from '@/Components/ui/Toaster';
import type { NotificationBroadcast } from '@/types/global';

/** The event a live notification arrives as, for pages that want to refresh themselves (the inbox list). */
export const NOTIFICATION_EVENT = 'bos:notification';

export function isNotificationBroadcast(payload: unknown): payload is NotificationBroadcast {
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

            const { item } = payload;
            const look = lookOf(item);

            showToast({
                message: item.title,
                detail: item.body,
                icon: look.icon,
                tone: look.tone,
                group: item.group ?? undefined,
                // A test alert is not kept, so there is nothing to open.
                href: item.kind === 'test' ? undefined : route('notifications.open', item.id),
            });
            window.dispatchEvent(new CustomEvent<NotificationBroadcast>(NOTIFICATION_EVENT, { detail: payload }));
        });
    }, [shopId]);
}
