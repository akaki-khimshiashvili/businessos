import { router } from '@inertiajs/react';
import { createContext, useContext, useEffect, useRef, useState } from 'react';

/** The Reverb event the server sends when a visit is booked, moved, cancelled or changed (see App\Events\AppointmentUpdated). */
const VISIT_EVENT = 'appointment.updated';

/**
 * Refreshes the page's props the moment any visit changes, so a booking from the website, a chat or another screen shows up at once.
 * The page must have a live prop for the event (the server's `liveVersion`), which is what subscribes it; this hook takes over
 * the refresh so only what the page needs is fetched. A burst of changes is one refresh.
 */
export function useLiveVisits(only?: string[]) {
    useEffect(() => {
        let timer: number | undefined;

        const stop = router.on('live', (event) => {
            if (event.detail.event !== VISIT_EVENT) {
                return;
            }

            event.preventDefault();
            window.clearTimeout(timer);
            timer = window.setTimeout(() => router.reload(only ? { only } : {}), 250);
        });

        return () => {
            stop();
            window.clearTimeout(timer);
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);
}

const Fresh = createContext<ReadonlySet<number>>(new Set());

export const FreshVisitsProvider = Fresh.Provider;

/** Whether a visit appeared a moment ago (to flash it). */
export function useIsFreshVisit(id: number): boolean {
    return useContext(Fresh).has(id);
}

/**
 * The ids of visits that appeared since the last render of the list, for a few seconds. The first render never counts: opening
 * the page is not news. Nor is looking elsewhere: `scope` names what the list covers (which days), and a new one starts over.
 */
export function useFreshVisitIds(visits: { id: number }[], scope = '', seconds = 4): ReadonlySet<number> {
    const known = useRef<Set<number> | null>(null);
    const covered = useRef(scope);
    const [fresh, setFresh] = useState<ReadonlySet<number>>(new Set());
    const key = visits.map((visit) => visit.id).join(',');

    useEffect(() => {
        const ids = new Set(visits.map((visit) => visit.id));

        if (covered.current !== scope) {
            covered.current = scope;
            known.current = null;
            setFresh(new Set());
        }

        if (known.current !== null) {
            const added = [...ids].filter((id) => !known.current!.has(id));

            if (added.length > 0) {
                setFresh(new Set(added));
                const timer = window.setTimeout(() => setFresh(new Set()), seconds * 1000);
                known.current = ids;

                return () => window.clearTimeout(timer);
            }
        }

        known.current = ids;
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [key, scope]);

    return fresh;
}

/** The ids of the visits that appeared a moment ago. */
export function useFreshVisits(): ReadonlySet<number> {
    return useContext(Fresh);
}
