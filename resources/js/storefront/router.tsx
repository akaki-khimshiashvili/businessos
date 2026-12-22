import { useEffect, useLayoutEffect, useMemo, useRef, useState, type AnchorHTMLAttributes, type MouseEvent, type ReactNode } from 'react';
import { jumpTo } from './motion';

/**
 * The website's own navigation: real addresses (shareable, open in a new tab), pages switched without reloading.
 *
 * Back and Forward return to exactly where the buyer was: every history entry has a key, and the scroll position (and
 * how much of a long list was drawn) is remembered per key, so the page is drawn as tall as it was before scrolling
 * back. Panels (the bag, search, filters, a photo) are history entries too, so the phone's Back button closes them.
 */
export type Overlay = 'bag' | 'search' | 'filters' | 'photo' | 'menu' | 'categories' | 'size';

export interface Location {
    /** The path inside the site: "" home, "shop", "p/2-kaba", "saved". */
    path: string;
    search: string;
    key: string;
    overlay: Overlay | null;
}

/** The navigation functions: stable for the page's whole life, so components that only navigate never re-render. */
export interface Nav {
    href: (to: string) => string;
    go: (to: string, options?: { replace?: boolean; keepScroll?: boolean }) => void;
    open: (overlay: Overlay) => void;
    /** Closes the open panel; `then` runs once it is closed (Back has landed on the page under it). */
    close: (then?: () => void) => void;
    back: () => void;
}

export interface Router extends Location {
    nav: Nav;
}

interface HistoryState {
    key: string;
    overlay?: Overlay | null;
    /** How many entries of this site lie behind this one (0: the buyer arrived here), for "Back" links. */
    depth: number;
}

/* What each history entry looked like, kept for the tab's life (survives a reload). -------------------------------- */

type Memory = Record<string, { y?: number; shown?: Record<string, number> }>;
const MEMORY_KEY = 'sf:scroll';
let memory: Memory = (() => {
    try {
        return JSON.parse(sessionStorage.getItem(MEMORY_KEY) ?? '{}') as Memory;
    } catch {
        return {};
    }
})();

function remember(key: string, patch: { y?: number; shown?: Record<string, number> }): void {
    memory = { ...memory, [key]: { ...memory[key], ...patch, shown: { ...memory[key]?.shown, ...patch.shown } } };

    // Only the most recent entries matter.
    const keys = Object.keys(memory);
    if (keys.length > 60) {
        keys.slice(0, keys.length - 60).forEach((old) => delete memory[old]);
    }

    try {
        sessionStorage.setItem(MEMORY_KEY, JSON.stringify(memory));
    } catch {
        // Storage blocked: Back still works within this visit.
    }
}

/** How many list items were drawn on this history entry (for one list, named by `list`), so Back draws as many. */
export function rememberedCount(key: string, list: string): number | undefined {
    return memory[key]?.shown?.[list];
}

export function rememberCount(key: string, list: string, count: number): void {
    remember(key, { shown: { [list]: count } });
}

const newKey = () => Math.random().toString(36).slice(2, 10);
const state = () => (window.history.state ?? null) as HistoryState | null;

export function useRouter(base: string): Router {
    const normalizedBase = base.endsWith('/') ? base : `${base}/`;

    const read = (): Location => ({
        path: decodeURI(window.location.pathname.startsWith(normalizedBase) ? window.location.pathname.slice(normalizedBase.length) : '').replace(/\/+$/, ''),
        search: window.location.search,
        key: state()?.key ?? 'start',
        overlay: state()?.overlay ?? null,
    });

    const [location, setLocation] = useState<Location>(() => {
        // The first entry gets a key; a panel left open before a reload is closed.
        const current = state();
        window.history.replaceState({ key: current?.key ?? newKey(), overlay: null, depth: current?.depth ?? 0 } satisfies HistoryState, '');

        return read();
    });

    const current = useRef(location);
    current.current = location;
    /** Where to scroll once the next page has been drawn (null: leave the scroll alone). */
    const pending = useRef<number | null>(memory[location.key]?.y ?? null);
    /** What to do once a closing panel's history entry is gone. */
    const afterClose = useRef<(() => void) | null>(null);

    useEffect(() => {
        window.history.scrollRestoration = 'manual';

        const save = () => remember(current.current.key, { y: window.scrollY });
        const onPop = () => {
            const next = read();

            // Another page (not just a panel opening or closing): keep this one's spot, return to that one's.
            if (next.key !== current.current.key) {
                save();
                pending.current = memory[next.key]?.y ?? 0;
            }

            setLocation(next);

            const then = afterClose.current;
            afterClose.current = null;
            then?.();
        };

        window.addEventListener('popstate', onPop);
        window.addEventListener('pagehide', save);

        return () => {
            window.removeEventListener('popstate', onPop);
            window.removeEventListener('pagehide', save);
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    // After the page is drawn (and before it is painted), so it never shows at the wrong spot first.
    useLayoutEffect(() => {
        if (pending.current !== null) {
            jumpTo(pending.current);
            pending.current = null;
        }
    }, [location]);

    const nav = useMemo<Nav>(() => {
        const href = (to: string) => (to.startsWith('?') ? `${normalizedBase}${current.current.path}${to}` : `${normalizedBase}${to}`);

        return {
            href,
            go: (to, options = {}) => {
                const from = current.current;
                const depth = state()?.depth ?? 0;
                remember(from.key, { y: window.scrollY });

                if (options.replace) {
                    // The same page with other filters: same entry, same key.
                    window.history.replaceState({ key: from.key, overlay: null, depth } satisfies HistoryState, '', href(to));
                } else if (from.overlay) {
                    // Leaving a panel for a page: the page takes the panel's place, so Back skips the closed panel.
                    window.history.replaceState({ key: newKey(), overlay: null, depth } satisfies HistoryState, '', href(to));
                } else {
                    window.history.pushState({ key: newKey(), overlay: null, depth: depth + 1 } satisfies HistoryState, '', href(to));
                }

                if (!options.keepScroll) {
                    pending.current = 0;
                }

                setLocation(read());
            },
            open: (overlay) => {
                const from = current.current;

                if (from.overlay === overlay) {
                    return;
                }

                const entry: HistoryState = { key: from.key, overlay, depth: state()?.depth ?? 0 };

                // One panel at a time: a panel opened from another takes its place.
                if (from.overlay) {
                    window.history.replaceState(entry, '');
                } else {
                    window.history.pushState(entry, '');
                }

                setLocation(read());
            },
            close: (then) => {
                if (state()?.overlay) {
                    afterClose.current = then ?? null;
                    window.history.back();
                } else {
                    then?.();
                }
            },
            // "Back" inside the page: like the browser's when a page of this site lies behind, else to the home page.
            back: () => {
                if ((state()?.depth ?? 0) > 0) {
                    window.history.back();

                    return;
                }

                pending.current = 0;
                window.history.replaceState({ key: newKey(), overlay: null, depth: 0 } satisfies HistoryState, '', href(''));
                setLocation(read());
            },
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [normalizedBase]);

    return useMemo(() => ({ ...location, nav }), [location, nav]);
}

/** A link inside the site: a real address (opens in a new tab with a modifier), followed without reloading. */
export function Link({
    nav,
    to,
    className,
    children,
    label,
    onIntent,
    onPointerEnter,
    onFocus,
    ...attributes
}: {
    nav: Nav;
    to: string;
    className?: string;
    children: ReactNode;
    label?: string;
    /** The pointer is on its way to it: a moment to start fetching what the next page shows. */
    onIntent?: () => void;
} & Omit<AnchorHTMLAttributes<HTMLAnchorElement>, 'href' | 'onClick' | 'className' | 'children'>) {
    const onClick = (event: MouseEvent<HTMLAnchorElement>) => {
        if (event.defaultPrevented || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || event.button !== 0) {
            return;
        }

        event.preventDefault();
        nav.go(to);
    };

    return (
        <a
            {...attributes}
            href={nav.href(to)}
            onClick={onClick}
            onPointerEnter={(event) => {
                onIntent?.();
                onPointerEnter?.(event);
            }}
            onFocus={(event) => {
                onIntent?.();
                onFocus?.(event);
            }}
            className={className}
            aria-label={label}
        >
            {children}
        </a>
    );
}
