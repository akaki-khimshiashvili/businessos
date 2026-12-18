import { useEffect, useRef, useState, type ReactNode } from 'react';
import { cn } from '@/lib/cn';

const FOCUSABLE = 'a[href],button:not([disabled]),input:not([disabled]):not([tabindex="-1"]),textarea:not([disabled]),select:not([disabled]),[tabindex]:not([tabindex="-1"])';

/**
 * A bottom sheet on phones (drag down to dismiss, 1:1 tracking, velocity projection, rubber band at the top) and a
 * centred dialog on larger screens. Focus is trapped, Esc closes, focus returns, the page behind does not scroll.
 */
export function BookingSheet({ open, onClose, label, children }: { open: boolean; onClose: () => void; label: string; children: ReactNode }) {
    const [mounted, setMounted] = useState(open);
    const [shown, setShown] = useState(false);
    const panel = useRef<HTMLDivElement>(null);
    const restore = useRef<HTMLElement | null>(null);
    const drag = useRef<{ id: number; startY: number; lastY: number; lastTime: number; velocity: number } | null>(null);
    const closeTimer = useRef<number | undefined>(undefined);

    // Enter: mount first, then flip to "shown" on the next frame so the transition runs.
    useEffect(() => {
        window.clearTimeout(closeTimer.current);

        if (open) {
            restore.current = document.activeElement as HTMLElement | null;
            setMounted(true);
            const frame = window.requestAnimationFrame(() => window.requestAnimationFrame(() => setShown(true)));

            return () => window.cancelAnimationFrame(frame);
        }

        setShown(false);
        closeTimer.current = window.setTimeout(() => setMounted(false), 300);

        return () => window.clearTimeout(closeTimer.current);
    }, [open]);

    useEffect(() => {
        if (!mounted) {
            return;
        }

        const previous = document.body.style.overflow;
        document.body.style.overflow = 'hidden';

        return () => {
            document.body.style.overflow = previous;
            restore.current?.focus?.({ preventScroll: true });
        };
    }, [mounted]);

    useEffect(() => {
        if (shown) {
            const first = panel.current?.querySelector<HTMLElement>('[data-autofocus]') ?? panel.current;
            first?.focus({ preventScroll: true });
        }
    }, [shown]);

    if (!mounted) {
        return null;
    }

    const keydown = (event: React.KeyboardEvent) => {
        if (event.key === 'Escape') {
            event.stopPropagation();
            onClose();

            return;
        }

        if (event.key !== 'Tab' || !panel.current) {
            return;
        }

        const items = Array.from(panel.current.querySelectorAll<HTMLElement>(FOCUSABLE)).filter((item) => item.offsetParent !== null);

        if (items.length === 0) {
            return;
        }

        const first = items[0];
        const last = items[items.length - 1];

        if (event.shiftKey && (document.activeElement === first || document.activeElement === panel.current)) {
            event.preventDefault();
            last.focus();
        } else if (!event.shiftKey && document.activeElement === last) {
            event.preventDefault();
            first.focus();
        }
    };

    const onDown = (event: React.PointerEvent<HTMLDivElement>) => {
        if (drag.current || !window.matchMedia('(max-width: 639px)').matches || (event.pointerType === 'mouse' && event.button !== 0)) {
            return;
        }

        event.currentTarget.setPointerCapture(event.pointerId);
        drag.current = { id: event.pointerId, startY: event.clientY, lastY: event.clientY, lastTime: event.timeStamp, velocity: 0 };

        if (panel.current) {
            panel.current.style.transition = 'none';
        }
    };

    const onMove = (event: React.PointerEvent<HTMLDivElement>) => {
        const state = drag.current;

        if (!state || state.id !== event.pointerId || !panel.current) {
            return;
        }

        const raw = event.clientY - state.startY;
        // Rubber band when pulled up: the further, the heavier.
        const offset = raw >= 0 ? raw : -Math.pow(-raw, 0.7);
        const elapsed = Math.max(event.timeStamp - state.lastTime, 1);

        state.velocity = (event.clientY - state.lastY) / elapsed;
        state.lastY = event.clientY;
        state.lastTime = event.timeStamp;
        panel.current.style.translate = `0 ${offset}px`;
    };

    const onUp = (event: React.PointerEvent<HTMLDivElement>) => {
        const state = drag.current;

        if (!state || state.id !== event.pointerId || !panel.current) {
            return;
        }

        drag.current = null;

        const height = panel.current.offsetHeight;
        const distance = event.clientY - state.startY;
        const dismiss = state.velocity > 0.11 || distance > height * 0.3;

        panel.current.style.transition = '';

        if (dismiss) {
            panel.current.style.translate = '0 100%';
            onClose();
        } else {
            panel.current.style.translate = '';
        }
    };

    return (
        <div className="fixed inset-0 z-[60] flex items-end justify-center sm:items-center sm:p-6" onKeyDown={keydown}>
            <div
                aria-hidden="true"
                onClick={onClose}
                className={cn('absolute inset-0 bg-(--scrim) transition-opacity duration-[280ms] ease-out motion-reduce:duration-[120ms]', shown ? 'opacity-100' : 'opacity-0')}
            />
            <div
                ref={panel}
                role="dialog"
                aria-modal="true"
                aria-label={label}
                tabIndex={-1}
                data-shown={shown}
                onTransitionEnd={() => {
                    if (panel.current && !drag.current && !open) {
                        panel.current.style.translate = '';
                    }
                }}
                className={cn(
                    'relative flex max-h-[92dvh] w-full flex-col overflow-hidden bg-surface text-fg shadow-(--shadow-sheet) outline-none',
                    'rounded-t-[1.75rem] sm:max-h-[min(88dvh,46rem)] sm:max-w-[30rem] sm:rounded-3xl',
                    'transition-[translate,scale,opacity] duration-[320ms] ease-(--ease-drawer) sm:duration-[180ms] sm:ease-(--ease-out)',
                    'translate-y-full sm:translate-y-0 sm:scale-[0.96] sm:opacity-0',
                    'data-[shown=true]:translate-y-0 sm:data-[shown=true]:scale-100 sm:data-[shown=true]:opacity-100',
                    'motion-reduce:translate-y-0 motion-reduce:scale-100 motion-reduce:opacity-0 motion-reduce:duration-[120ms] motion-reduce:data-[shown=true]:opacity-100',
                )}
            >
                <div onPointerDown={onDown} onPointerMove={onMove} onPointerUp={onUp} onPointerCancel={onUp} className="flex shrink-0 cursor-grab touch-none items-center justify-center pt-2.5 pb-3 sm:hidden" aria-hidden="true">
                    <span className="h-1.5 w-10 rounded-full bg-surface-3" />
                </div>
                <div className="flex min-h-0 flex-1 flex-col overflow-y-auto overscroll-contain px-5 pt-1 pb-[calc(1.25rem+env(safe-area-inset-bottom))] sm:px-6 sm:pt-6 sm:pb-6">{children}</div>
            </div>
        </div>
    );
}

