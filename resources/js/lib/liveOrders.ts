import { router } from '@inertiajs/react';
import { useEffect, useRef } from 'react';

/** The Reverb event the server sends when an order comes in or changes (see App\Events\OrderUpdated). */
const ORDER_EVENT = 'order.updated';

/**
 * Refreshes the given props the moment any order changes, so one from Shopify or a colleague shows up at once. The page
 * must have a live prop for the event, which is what subscribes it. A burst of changes is one refresh.
 */
export function useLiveOrders(only: string[], reset?: string[]) {
    const props = useRef({ only, reset });
    props.current = { only, reset };

    useEffect(() => {
        let timer: number | undefined;

        const stop = router.on('live', (event) => {
            if (event.detail.event !== ORDER_EVENT) {
                return;
            }

            event.preventDefault();
            window.clearTimeout(timer);
            timer = window.setTimeout(() => router.reload(props.current), 400);
        });

        return () => {
            stop();
            window.clearTimeout(timer);
        };
    }, []);
}
