import { router } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import { cn } from '@/lib/cn';

/** Waits before showing anything: most screens open instantly (prefetched), and a flash of a loader reads as slowness. */
const BAR_AFTER_MS = 250;
const CARD_AFTER_MS = 1000;

/**
 * The word under the logo. This component lives beside the pages (with the toaster), outside Inertia's page context,
 * so it cannot use the translation hook: it reads the page language the server set on <html> instead.
 */
function loadingLabel(): string {
    return document.documentElement.lang.startsWith('ka') ? 'იტვირთება…' : 'Loading…';
}

/** The BusinessOS mark with its tiles lighting up in turn (styles in app.css, shared with the first-open splash). */
export function LoaderMark({ className }: { className?: string }) {
    return (
        <svg viewBox="0 0 32 32" className={cn('loader-mark size-8', className)} aria-hidden="true">
            <rect width="32" height="32" rx="9" className="fill-accent" />
            {[
                { x: 7, y: 7, width: 10, height: 10, rx: 3 },
                { x: 19, y: 7, width: 6, height: 10, rx: 2.5 },
                { x: 15, y: 19, width: 10, height: 6, rx: 2.5 },
                { x: 7, y: 19, width: 6, height: 6, rx: 2.5 },
            ].map((tile, index) => (
                <rect key={index} {...tile} className="loader-tile fill-accent-fg" style={{ '--delay': `${index * 150}ms` } as React.CSSProperties} />
            ))}
        </svg>
    );
}

/**
 * While a screen that was not ready loads: a slim sweeping bar at the top after a moment, and if it takes longer a
 * small card with the animated logo. Prefetching, background refreshes (live updates) and visits that ask for no
 * progress never show it. It never blocks the screen.
 */
export function NavigationLoader() {
    const [phase, setPhase] = useState<'idle' | 'bar' | 'card'>('idle');
    const active = useRef(0);
    const timers = useRef<number[]>([]);

    useEffect(() => {
        const clear = () => {
            timers.current.forEach((timer) => window.clearTimeout(timer));
            timers.current = [];
        };

        const offStart = router.on('start', (event) => {
            const visit = event.detail.visit;

            if (visit.prefetch || visit.async || !visit.showProgress) {
                return;
            }

            active.current += 1;

            if (active.current === 1) {
                clear();
                timers.current.push(
                    window.setTimeout(() => setPhase('bar'), BAR_AFTER_MS),
                    window.setTimeout(() => setPhase('card'), CARD_AFTER_MS),
                );
            }
        });

        const offFinish = router.on('finish', (event) => {
            const visit = event.detail.visit;

            if (visit.prefetch || visit.async || !visit.showProgress || active.current === 0) {
                return;
            }

            active.current -= 1;

            if (active.current === 0) {
                clear();
                setPhase('idle');
            }
        });

        return () => {
            offStart();
            offFinish();
            clear();
        };
    }, []);

    return (
        <>
            {phase !== 'idle' && <div className="nav-progress" role="progressbar" aria-label={loadingLabel()} />}
            <div
                role="status"
                aria-live="polite"
                className={cn(
                    'material pointer-events-none fixed top-[max(1rem,var(--safe-top,0px))] left-1/2 z-[95] flex -translate-x-1/2 items-center gap-2.5 rounded-full py-2 pr-4 pl-2 shadow-[inset_0_1px_0_var(--material-edge),0_0_0_1px_var(--line),0_12px_30px_-10px_rgb(0_0_0/0.35)]',
                    'transition-[opacity,transform] duration-200 ease-[cubic-bezier(0.23,1,0.32,1)]',
                    phase === 'card' ? 'translate-y-0 scale-100 opacity-100' : 'invisible -translate-y-1 scale-[0.97] opacity-0',
                )}
            >
                <LoaderMark className="size-7" />
                <span className="text-footnote font-semibold text-fg">{loadingLabel()}</span>
            </div>
        </>
    );
}
