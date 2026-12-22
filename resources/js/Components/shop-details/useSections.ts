import { router, usePage } from "@inertiajs/react";
import { useCallback, useEffect, useRef, useState } from "react";
import { onHistoryStep } from "@/lib/backButton";

/** Where the list and the open section sit side by side (Tailwind's `lg`). */
const isWide = () => window.matchMedia("(min-width: 64rem)").matches;

const readHash = () => window.location.hash.slice(1);

interface Options {
    /** For jumps to one field: the caller scrolls to it. Otherwise a section opens at its top. */
    preserveScroll?: boolean;
}

/**
 * Which section of a long settings page is open. Null means none was picked: phones then show the list of sections,
 * wide screens the first one. The section is kept in the address ("#delivery"), so links and reloads open the right one.
 */
export function useSections<Id extends string>(resolve: (hash: string) => Id | null) {
    const [section, setSection] = useState<Id | null>(() => (typeof window === "undefined" ? null : resolve(readHash())));
    const pushed = useRef(false);
    const latestResolve = useRef(resolve);
    latestResolve.current = resolve;

    const path = () => window.location.pathname + window.location.search;

    const open = useCallback(
        (id: Id, { preserveScroll = false }: Options = {}) => {
            const visit = { url: `${path()}#${id}`, preserveState: true, preserveScroll, preserveFlash: true };

            if (section === null && !isWide()) {
                pushed.current = true;
                // Inertia never adds an entry for a "#..." of the same page, so the step is added here.
                window.history.pushState(window.history.state, "", visit.url);
            }

            router.replace(visit);
            setSection(id);
        },
        [section],
    );

    /** Back to the list (phones). */
    const close = useCallback(() => {
        if (pushed.current) {
            window.history.back();

            return;
        }

        router.replace({ url: path(), preserveState: true, preserveFlash: true });
        setSection(null);
    }, []);

    useEffect(() => {
        const pathname = window.location.pathname;

        return onHistoryStep(() => {
            if (window.location.pathname !== pathname) {
                return false;
            }

            const next = latestResolve.current(readHash());
            pushed.current = next !== null;
            setSection(next);
            router.replace({ url: path() + (next === null ? "" : `#${next}`), preserveState: true, preserveFlash: true });

            return true;
        });
    }, []);

    // Saving comes back to the plain address: the open section is put into it again.
    const page = usePage();
    useEffect(() => {
        if (section !== null && readHash() === "") {
            router.replace({ url: `${path()}#${section}`, preserveState: true, preserveScroll: true, preserveFlash: true });
        }
    }, [page, section]);

    return { section, open, close };
}
