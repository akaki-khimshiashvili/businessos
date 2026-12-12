import { ChevronLeft, ChevronRight } from 'lucide-react';
import { useCallback, useEffect, useRef, useState, type PointerEvent as ReactPointerEvent, type ReactNode } from 'react';
import { useT } from './i18n';
import { prefersReducedMotion } from './motion';

/** How far a press moves before it is a drag, not a click. */
const DRAG_THRESHOLD = 6;

/** How far a flick carries on after release: this many milliseconds of its speed. */
const FLICK_MS = 220;

/**
 * A row that slides sideways. Touch screens and trackpads scroll it natively (their own momentum, snapping to each
 * item); a mouse can drag and flick it, and the arrows move it a screenful. The arrows and the position bar appear only
 * when there is more than fits. Children are the <li> items, each with its own width.
 */
export function Slider({ label, children }: { label: string; children: ReactNode }) {
    const t = useT();
    const track = useRef<HTMLUListElement>(null);
    const bar = useRef<HTMLSpanElement>(null);
    const dragged = useRef(false);
    const stop = useRef<(() => void) | null>(null);
    const [edges, setEdges] = useState({ start: true, end: true });

    const measure = useCallback(() => {
        const element = track.current;

        if (!element) {
            return;
        }

        const max = element.scrollWidth - element.clientWidth;
        const next = { start: element.scrollLeft <= 2, end: element.scrollLeft >= max - 2 };
        setEdges((current) => (current.start === next.start && current.end === next.end ? current : next));

        // Moved directly, not through state: it follows every frame of a scroll.
        if (bar.current && element.scrollWidth > 0) {
            const size = element.clientWidth / element.scrollWidth;
            bar.current.style.width = `${size * 100}%`;
            bar.current.style.transform = `translateX(${max > 0 ? (element.scrollLeft / max) * (1 / size - 1) * 100 : 0}%)`;
        }
    }, []);

    useEffect(() => {
        const element = track.current;

        if (!element) {
            return;
        }

        measure();
        const observer = new ResizeObserver(measure);
        observer.observe(element);

        return () => {
            observer.disconnect();
            stop.current?.();
        };
    }, [measure, children]);

    const overflows = !(edges.start && edges.end);
    const behavior = (): ScrollBehavior => (prefersReducedMotion() ? 'auto' : 'smooth');

    // The bar appears with the first overflow: place it once it is there.
    useEffect(measure, [measure, overflows]);

    const page = (direction: -1 | 1) => {
        const element = track.current;
        element?.scrollBy({ left: direction * element.clientWidth * 0.85, behavior: behavior() });
    };

    const startDrag = (event: ReactPointerEvent<HTMLUListElement>) => {
        const element = track.current;
        // Touch and pen scroll natively; only a mouse needs the drag made for it.
        if (!element || event.pointerType !== 'mouse' || event.button !== 0 || !overflows) {
            return;
        }

        stop.current?.();
        dragged.current = false;
        const startX = event.clientX;
        const startLeft = element.scrollLeft;
        let last = { x: startX, time: event.timeStamp };
        let speed = 0;

        const move = (next: PointerEvent) => {
            const moved = next.clientX - startX;

            if (!dragged.current && Math.abs(moved) < DRAG_THRESHOLD) {
                return;
            }

            dragged.current = true;
            // Snapping would fight the hand: off while it holds the row.
            element.style.scrollSnapType = 'none';
            element.style.cursor = 'grabbing';
            element.scrollLeft = startLeft - moved;
            speed = (next.clientX - last.x) / Math.max(1, next.timeStamp - last.time);
            last = { x: next.clientX, time: next.timeStamp };
        };

        const release = (next: PointerEvent) => {
            cleanup();

            if (!dragged.current) {
                return;
            }

            element.style.cursor = '';
            // Held still before letting go: no flick.
            const carried = next.timeStamp - last.time > 80 ? 0 : speed * FLICK_MS;
            const aim = element.scrollLeft - carried;
            const items = Array.from(element.children) as HTMLElement[];
            const offsets = items.map((item) => item.offsetLeft - items[0].offsetLeft);
            const target = offsets.reduce((best, offset) => (Math.abs(offset - aim) < Math.abs(best - aim) ? offset : best), 0);
            element.scrollTo({ left: target, behavior: behavior() });

            // Snapping comes back once the glide is over (restoring it mid-way would jump).
            const restore = () => {
                element.style.scrollSnapType = '';
                element.removeEventListener('scrollend', restore);
                window.clearTimeout(timer);
            };
            const timer = window.setTimeout(restore, 700);
            element.addEventListener('scrollend', restore);
            stop.current = restore;
            // The click that follows this release is swallowed below; keyboard clicks after it are not.
            window.setTimeout(() => (dragged.current = false), 0);
        };

        const cleanup = () => {
            window.removeEventListener('pointermove', move);
            window.removeEventListener('pointerup', release);
            window.removeEventListener('pointercancel', release);
        };

        window.addEventListener('pointermove', move);
        window.addEventListener('pointerup', release);
        window.addEventListener('pointercancel', release);
        stop.current = cleanup;
    };

    const arrow = 'press focus-ring flex size-11 shrink-0 items-center justify-center rounded-full border border-line bg-surface text-ink hover:border-ink/40 disabled:pointer-events-none disabled:opacity-35';

    return (
        <div>
            <ul
                ref={track}
                aria-label={label}
                onScroll={measure}
                onPointerDown={startDrag}
                // Links would otherwise be picked up as files to drag.
                onDragStart={(event) => event.preventDefault()}
                onClickCapture={(event) => {
                    if (dragged.current) {
                        event.preventDefault();
                        event.stopPropagation();
                    }
                }}
                className={`-mx-4 flex snap-x snap-mandatory scroll-px-4 gap-3 overflow-x-auto overscroll-x-contain px-4 py-1 select-none [scrollbar-width:none] sm:-mx-1 sm:scroll-px-1 sm:gap-4 sm:px-1 [&::-webkit-scrollbar]:hidden ${overflows ? 'cursor-grab' : ''}`}
            >
                {children}
            </ul>
            {overflows && (
                <div className="mt-5 flex items-center gap-4">
                    <span className="h-0.5 min-w-0 flex-1 overflow-hidden rounded-full bg-line" aria-hidden="true">
                        <span ref={bar} className="block h-full rounded-full bg-ink" />
                    </span>
                    <button type="button" onClick={() => page(-1)} disabled={edges.start} aria-label={t('Previous')} className={arrow}>
                        <ChevronLeft className="size-5" aria-hidden="true" />
                    </button>
                    <button type="button" onClick={() => page(1)} disabled={edges.end} aria-label={t('Next')} className={arrow}>
                        <ChevronRight className="size-5" aria-hidden="true" />
                    </button>
                </div>
            )}
        </div>
    );
}
