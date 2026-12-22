import { Minus, Plus, X } from 'lucide-react';
import { useCallback, useEffect, useLayoutEffect, useRef, useState, type CSSProperties, type PointerEvent as ReactPointerEvent, type RefObject, type WheelEvent } from 'react';
import { money, useT } from './i18n';
import type { Product } from './types';

/**
 * A product photo over the whole screen, like a phone's photo viewer.
 *
 * - It grows out of the photo on the page and shrinks back into it (the same path both ways). The page shows a cropped
 *   photo with rounded corners and this shows the whole one, so the crop opens and closes on the way; the page's own
 *   photo is hidden meanwhile (data-lifted), so there is only ever one.
 * - Pinch, double-tap (touch) or click (mouse) zooms at that point; the wheel zooms on a computer; a zoomed photo is
 *   dragged around and never leaves the screen.
 * - At normal size, dragging it away (mostly down) closes it once it went far enough or was flicked; the background fades
 *   as it goes, and a short drag springs back.
 * - Escape, the close button and the phone's Back button close it (it is a history entry, see router.tsx).
 *
 * Three layers each own one transform, so gestures and the open/close flight never fight: `flight` (opening and
 * closing), `drag` (swipe to close) and the image itself (zoom and pan).
 */

const MAX_ZOOM = 4;
const TAP_ZOOM = 2.5;
const EASE = 'cubic-bezier(0.32, 0.72, 0, 1)';

/** The photo's shape on the page and here: where it is, and how the page draws it. */
interface Pose {
    transform: string;
    clipPath: string;
    opacity: string;
    filter: string;
}

interface Point {
    x: number;
    y: number;
}

export function Lightbox({ product, open, onClose, origin }: { product: Product; open: boolean; onClose: () => void; origin: RefObject<HTMLElement | null> }) {
    const t = useT();
    const [mounted, setMounted] = useState(open);
    const [zoomed, setZoomed] = useState(false);
    const [chrome, setChrome] = useState(true);
    const [src, setSrc] = useState<string | null>(null);
    /** Width / height of the photo: its size here comes from this alone, so the full-size file changes nothing but sharpness. */
    const [ratio, setRatio] = useState<number | null>(null);
    const root = useRef<HTMLDivElement>(null);
    const backdrop = useRef<HTMLDivElement>(null);
    const flight = useRef<HTMLDivElement>(null);
    const drag = useRef<HTMLDivElement>(null);
    const image = useRef<HTMLImageElement>(null);
    const closeButton = useRef<HTMLButtonElement>(null);
    const view = useRef({ x: 0, y: 0, scale: 1 });
    const closing = useRef(false);
    const reduceMotion = typeof window !== 'undefined' && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    // Opening: decided while drawing, so the photo is in place before anything measures it. It starts as the page's
    // own photo (already loaded there, so it shows at once); the full-size one replaces it when it arrives.
    const [wasOpen, setWasOpen] = useState(false);

    if (open !== wasOpen) {
        setWasOpen(open);

        if (open) {
            setMounted(true);
            setZoomed(false);
            setChrome(true);
            const pagePhoto = origin.current?.querySelector('img');
            setSrc(pagePhoto?.currentSrc || product.image);
            setRatio(pagePhoto?.naturalWidth ? pagePhoto.naturalWidth / pagePhoto.naturalHeight : null);
        }
    }

    /* Zoom and pan ------------------------------------------------------------------------------------------------- */

    /** Keeps a zoomed photo covering the screen where it can: its edges never come inside the screen's. */
    const clamp = useCallback((next: { x: number; y: number; scale: number }) => {
        const box = image.current;

        if (!box) {
            return next;
        }

        const scale = Math.min(MAX_ZOOM, Math.max(1, next.scale));
        const limitX = Math.max(0, (box.offsetWidth * scale - window.innerWidth) / 2);
        const limitY = Math.max(0, (box.offsetHeight * scale - window.innerHeight) / 2);

        return { scale, x: Math.min(limitX, Math.max(-limitX, next.x)), y: Math.min(limitY, Math.max(-limitY, next.y)) };
    }, []);

    const applyView = useCallback(
        (next: { x: number; y: number; scale: number }, animate: boolean) => {
            const box = image.current;
            const clamped = clamp(next);
            view.current = clamped;

            if (box) {
                box.style.transition = animate && !reduceMotion ? `transform 320ms ${EASE}` : 'none';
                box.style.transform = `translate3d(${clamped.x}px, ${clamped.y}px, 0) scale(${clamped.scale})`;
            }

            setZoomed(clamped.scale > 1.01);
        },
        [clamp, reduceMotion],
    );

    /** Zooms to `scale`, keeping the screen point `focus` (relative to the screen's centre) where it is. */
    const zoomAt = useCallback(
        (scale: number, focus: Point, animate: boolean) => {
            const current = view.current;
            const ratio = Math.min(MAX_ZOOM, Math.max(1, scale)) / current.scale;
            applyView({ scale: current.scale * ratio, x: focus.x - (focus.x - current.x) * ratio, y: focus.y - (focus.y - current.y) * ratio }, animate);
        },
        [applyView],
    );

    const centred = (event: { clientX: number; clientY: number }): Point => ({ x: event.clientX - window.innerWidth / 2, y: event.clientY - window.innerHeight / 2 });

    /* Opening and closing ------------------------------------------------------------------------------------------ */

    /** The whole photo, just as it is drawn now (dragged, zoomed): nothing cropped. */
    const wholePose = (): Pose => {
        const layer = flight.current;
        const now = image.current?.getBoundingClientRect();

        return {
            transform: 'translate3d(0px, 0px, 0) scale(1)',
            clipPath: layer && now ? `inset(${now.top}px ${layer.offsetWidth - now.right}px ${layer.offsetHeight - now.bottom}px ${now.left}px round 0px)` : 'none',
            opacity: '1',
            filter: 'grayscale(0)',
        };
    };

    /**
     * The flight that puts the photo exactly over the one on the page: filling the same box, cropped to it (less what the
     * page's header or buy bar covers), with its corners. Null when that box is off the screen. Measured with the flight
     * layer at rest.
     */
    const originPose = (): Pose | null => {
        const layer = flight.current;
        const box = origin.current;
        const now = image.current?.getBoundingClientRect();

        if (!layer || !box || !now || now.width === 0 || now.height === 0) {
            return null;
        }

        const from = box.getBoundingClientRect();
        const header = document.querySelector('.header')?.getBoundingClientRect();
        const bar = document.querySelector('.buy-bar[data-show="true"]')?.getBoundingClientRect();
        const top = Math.max(from.top, header && header.top <= 0 ? header.bottom : 0);
        const bottom = Math.min(from.bottom, bar && bar.height > 0 ? bar.top : window.innerHeight);

        if (from.width === 0 || bottom - top < 24) {
            return null;
        }

        // Like object-fit: cover, which is how the page crops it.
        const scale = Math.max(from.width / now.width, from.height / now.height);
        const x = from.left + from.width / 2 - scale * (now.left + now.width / 2);
        const y = from.top + from.height / 2 - scale * (now.top + now.height / 2);
        const style = getComputedStyle(box);
        const radius = (parseFloat(style.borderTopLeftRadius) || 0) / scale;
        const topRadius = top > from.top ? 0 : radius;
        const bottomRadius = bottom < from.bottom ? 0 : radius;

        return {
            transform: `translate3d(${x}px, ${y}px, 0) scale(${scale})`,
            clipPath: `inset(${(top - y) / scale}px ${layer.offsetWidth - (from.right - x) / scale}px ${layer.offsetHeight - (bottom - y) / scale}px ${(from.left - x) / scale}px round ${topRadius}px ${topRadius}px ${bottomRadius}px ${bottomRadius}px)`,
            // A sold-out product's photo is faded on the page.
            opacity: style.opacity,
            filter: style.filter === 'none' ? 'grayscale(0)' : style.filter,
        };
    };

    /** Hides the page's own photo while this one stands in for it. */
    const lift = (lifted: boolean) => origin.current?.toggleAttribute('data-lifted', lifted);

    // Opened (again): every layer starts plain, and the full-size photo starts loading.
    useLayoutEffect(() => {
        if (!open) {
            return;
        }

        closing.current = false;
        view.current = { x: 0, y: 0, scale: 1 };
        [image.current, drag.current, flight.current, backdrop.current].forEach((layer) => {
            layer?.getAnimations().forEach((animation) => animation.cancel());
            layer?.style.removeProperty('transform');
            layer?.style.removeProperty('opacity');
        });

        // The original upload is the sharpest for zooming (sizes are asked for with ?w=; without it, the upload).
        const full = product.image?.replace(/([?&])w=\d+&?/, '$1').replace(/[?&]$/, '') ?? null;
        if (full && full !== src) {
            const loader = new Image();
            loader.src = full;
            // Ready to draw, and not in the middle of the opening flight.
            loader
                .decode()
                .then(() => Promise.all((flight.current?.getAnimations() ?? []).map((animation) => animation.finished)))
                .then(() => !closing.current && setSrc((shown) => (shown === null ? shown : full)))
                .catch(() => undefined);
        }
        // Only when it opens: `src` changing to the full-size photo must not start this again.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [open, product.image]);

    useEffect(() => {
        if (!open || !image.current) {
            return;
        }

        const box = image.current;
        let cancelled = false;
        const previous = document.activeElement as HTMLElement | null;

        const fly = () => {
            if (cancelled || !flight.current) {
                return;
            }

            const from = reduceMotion ? null : originPose();
            flight.current.style.removeProperty('opacity');
            lift(from !== null);
            backdrop.current?.animate([{ opacity: 0 }, { opacity: 1 }], { duration: reduceMotion ? 150 : 260, easing: 'ease-out', fill: 'both' });
            flight.current.animate(
                from ? [{ ...from }, { ...wholePose() }] : [{ transform: reduceMotion ? 'none' : 'scale(0.94)', opacity: 0 }, { transform: 'none', opacity: 1 }],
                { duration: reduceMotion ? 150 : 360, easing: EASE },
            );
            closeButton.current?.focus({ preventScroll: true });
        };

        // Measured once the photo has its size (it usually comes from the page's cache at once).
        if (flight.current) {
            flight.current.style.opacity = '0';
        }
        if (box.complete && box.naturalWidth > 0) {
            fly();
        } else {
            box.addEventListener('load', fly, { once: true });
            box.addEventListener('error', fly, { once: true });
        }

        return () => {
            cancelled = true;
            box.removeEventListener('load', fly);
            previous?.focus({ preventScroll: true });
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [open]);

    // Closing (Back, Escape, the button, a swipe): fly back into the page's photo from wherever it is now.
    useEffect(() => {
        if (open || !mounted || closing.current) {
            return;
        }

        closing.current = true;
        const layer = flight.current;

        // Everything stops where it is on the screen (a zoom, a drag or the opening may still be on its way).
        [image.current, drag.current].forEach((element) => {
            if (element) {
                const { transform } = getComputedStyle(element);
                element.style.transition = 'none';
                element.style.transform = transform;
            }
        });
        const running = layer?.getAnimations() ?? [];
        const caught = layer && running.length > 0 ? (({ transform, clipPath, opacity, filter }) => ({ transform, clipPath, opacity, filter }))(getComputedStyle(layer)) : null;
        running.forEach((animation) => animation.cancel());

        const to = reduceMotion ? null : originPose();
        const from = caught && caught.clipPath !== 'none' ? caught : wholePose();
        const duration = reduceMotion ? 150 : 320;
        const current = backdrop.current ? getComputedStyle(backdrop.current).opacity : '1';
        lift(to !== null);
        backdrop.current?.getAnimations().forEach((animation) => animation.cancel());
        backdrop.current?.animate([{ opacity: current }, { opacity: 0 }], { duration, easing: 'ease-out', fill: 'forwards' });
        const animation = flight.current?.animate(
            to ? [{ ...from }, { ...to }] : [{ opacity: 1, transform: 'none' }, { opacity: 0, transform: reduceMotion ? 'none' : 'scale(0.96)' }],
            { duration, easing: EASE, fill: 'forwards' },
        );
        // The page's photo shows again only when this one has landed on it.
        const done = () => {
            lift(false);
            setMounted(false);
        };

        if (animation) {
            animation.onfinish = done;
        } else {
            done();
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [open]);

    // Left for another page while open: the page's photo is never left hidden.
    useEffect(() => {
        const box = origin.current;

        return () => box?.removeAttribute('data-lifted');
    }, [origin]);

    // The wheel zooms here; it never scrolls the page underneath (the photo would land beside its place).
    useEffect(() => {
        const element = root.current;
        const hold = (event: globalThis.WheelEvent) => event.preventDefault();
        element?.addEventListener('wheel', hold, { passive: false });

        return () => element?.removeEventListener('wheel', hold);
    }, [mounted]);

    // Keys: Escape closes; + and − zoom; 0 back to the whole photo.
    useEffect(() => {
        if (!open) {
            return;
        }

        const onKey = (event: KeyboardEvent) => {
            if (event.key === 'Escape') {
                onClose();
            } else if (event.key === '+' || event.key === '=') {
                zoomAt(view.current.scale * 1.5, { x: 0, y: 0 }, true);
            } else if (event.key === '-') {
                zoomAt(view.current.scale / 1.5, { x: 0, y: 0 }, true);
            } else if (event.key === '0') {
                applyView({ x: 0, y: 0, scale: 1 }, true);
            }
        };

        document.addEventListener('keydown', onKey);

        return () => document.removeEventListener('keydown', onKey);
    }, [open, onClose, zoomAt, applyView]);

    /* Gestures ----------------------------------------------------------------------------------------------------- */

    const pointers = useRef(new Map<number, Point>());
    const gesture = useRef<{
        kind: 'none' | 'pan' | 'dismiss' | 'pinch';
        start: Point;
        startView: { x: number; y: number; scale: number };
        startDistance: number;
        moved: boolean;
        history: { y: number; at: number }[];
        onImage: boolean;
    }>({ kind: 'none', start: { x: 0, y: 0 }, startView: { x: 0, y: 0, scale: 1 }, startDistance: 0, moved: false, history: [], onImage: false });
    const lastTap = useRef<{ at: number; point: Point } | null>(null);
    const tapTimer = useRef<number | undefined>(undefined);

    const setDrag = (dx: number, dy: number, animate: boolean) => {
        const progress = Math.min(1, Math.abs(dy) / (window.innerHeight * 0.6));

        if (drag.current) {
            drag.current.style.transition = animate ? `transform 320ms ${EASE}` : 'none';
            drag.current.style.transform = dx === 0 && dy === 0 ? '' : `translate3d(${dx}px, ${dy}px, 0) scale(${1 - progress * 0.25})`;
        }

        if (backdrop.current) {
            backdrop.current.style.transition = animate ? 'opacity 320ms ease' : 'none';
            backdrop.current.style.opacity = String(1 - progress * 0.85);
        }
    };

    const onPointerDown = (event: ReactPointerEvent<HTMLDivElement>) => {
        if (!open || (event.target as HTMLElement).closest('button')) {
            return;
        }

        event.currentTarget.setPointerCapture(event.pointerId);
        pointers.current.set(event.pointerId, { x: event.clientX, y: event.clientY });
        const g = gesture.current;

        if (pointers.current.size === 2) {
            // A second finger: pinch from wherever the first one got to.
            const [a, b] = [...pointers.current.values()];
            setDrag(0, 0, true);
            Object.assign(g, { kind: 'pinch', startDistance: Math.hypot(a.x - b.x, a.y - b.y), startView: { ...view.current }, start: { x: (a.x + b.x) / 2, y: (a.y + b.y) / 2 }, moved: true });

            return;
        }

        Object.assign(g, {
            kind: 'none',
            start: { x: event.clientX, y: event.clientY },
            startView: { ...view.current },
            moved: false,
            history: [{ y: event.clientY, at: event.timeStamp }],
            onImage: event.target === image.current,
        });
    };

    const onPointerMove = (event: ReactPointerEvent<HTMLDivElement>) => {
        if (!pointers.current.has(event.pointerId)) {
            return;
        }

        pointers.current.set(event.pointerId, { x: event.clientX, y: event.clientY });
        const g = gesture.current;

        if (g.kind === 'pinch' && pointers.current.size >= 2) {
            const [a, b] = [...pointers.current.values()];
            const mid = centred({ clientX: (a.x + b.x) / 2, clientY: (a.y + b.y) / 2 });
            const startMid = centred({ clientX: g.start.x, clientY: g.start.y });
            const scale = Math.min(MAX_ZOOM, Math.max(1, g.startView.scale * (Math.hypot(a.x - b.x, a.y - b.y) / g.startDistance)));
            const ratio = scale / g.startView.scale;
            applyView({ scale, x: mid.x - (startMid.x - g.startView.x) * ratio, y: mid.y - (startMid.y - g.startView.y) * ratio }, false);

            return;
        }

        const dx = event.clientX - g.start.x;
        const dy = event.clientY - g.start.y;

        // A little movement first, so a tap stays a tap.
        if (!g.moved && Math.hypot(dx, dy) < 8) {
            return;
        }

        g.moved = true;
        g.history = [...g.history.slice(-4), { y: event.clientY, at: event.timeStamp }];

        if (g.kind === 'none') {
            g.kind = view.current.scale > 1.01 ? 'pan' : 'dismiss';
            setChrome(false);
        }

        if (g.kind === 'pan') {
            applyView({ ...g.startView, x: g.startView.x + dx, y: g.startView.y + dy }, false);
        } else {
            setDrag(dx, dy, false);
        }
    };

    const onPointerUp = (event: ReactPointerEvent<HTMLDivElement>) => {
        if (!pointers.current.has(event.pointerId)) {
            return;
        }

        pointers.current.delete(event.pointerId);
        const g = gesture.current;

        if (g.kind === 'pinch') {
            // The last finger left: settle (a pinch below normal size springs back to it).
            if (pointers.current.size === 0) {
                g.kind = 'none';
                applyView(view.current, true);
            }

            return;
        }

        if (g.kind === 'dismiss') {
            const dy = event.clientY - g.start.y;
            const first = g.history[0];
            const last = g.history[g.history.length - 1];
            // px per ms over the last few moves (at least a frame apart, so two events in a row cannot look like a flick).
            const velocity = last && first ? (last.y - first.y) / Math.max(16, last.at - first.at) : 0;

            // Far enough, or flicked (fast, and moving for real): away it goes, from right here. Otherwise it springs back.
            if (Math.abs(dy) > window.innerHeight * 0.14 || (Math.abs(velocity) > 0.55 && Math.abs(dy) > 56)) {
                onClose();
            } else {
                setDrag(0, 0, true);
                setChrome(true);
            }

            g.kind = 'none';

            return;
        }

        if (g.kind === 'pan') {
            g.kind = 'none';
            setChrome(true);

            return;
        }

        // A tap.
        const point = centred(event);

        if (event.pointerType === 'mouse') {
            // Mouse: a click on the photo zooms in (or back out); a click beside it closes.
            if (g.onImage || view.current.scale > 1.01) {
                zoomAt(view.current.scale > 1.01 ? 1 : TAP_ZOOM, point, true);
            } else {
                onClose();
            }

            return;
        }

        // Touch: a double tap zooms; a single tap shows or hides the buttons.
        const previous = lastTap.current;

        if (previous && event.timeStamp - previous.at < 300 && Math.hypot(point.x - previous.point.x, point.y - previous.point.y) < 40) {
            window.clearTimeout(tapTimer.current);
            lastTap.current = null;
            zoomAt(view.current.scale > 1.01 ? 1 : TAP_ZOOM, point, true);
        } else {
            lastTap.current = { at: event.timeStamp, point };
            tapTimer.current = window.setTimeout(() => setChrome((shown) => !shown), 300);
        }
    };

    const onWheel = (event: WheelEvent<HTMLDivElement>) => {
        if (!open) {
            return;
        }

        zoomAt(view.current.scale * Math.exp(-event.deltaY * 0.0025), centred(event), false);
    };

    useEffect(() => () => window.clearTimeout(tapTimer.current), []);

    if (!mounted) {
        return null;
    }

    return (
        <div
            ref={root}
            role="dialog"
            aria-modal="true"
            aria-label={product.name}
            className="lightbox fixed inset-0 z-[70] touch-none overscroll-none select-none"
            // The window's full width, scrollbar included: the scrollbar coming back must not move the photo.
            style={{ '--screen': `${window.innerWidth}px` } as CSSProperties}
            onPointerDown={onPointerDown}
            onPointerMove={onPointerMove}
            onPointerUp={onPointerUp}
            onPointerCancel={onPointerUp}
            onWheel={onWheel}
        >
            <div ref={backdrop} className="absolute inset-0 bg-black" />

            <div ref={flight} className="absolute inset-y-0 left-0 flex w-(--screen) origin-top-left items-center justify-center will-change-transform">
                <div ref={drag} className="flex size-full items-center justify-center will-change-transform">
                    {src && (
                        <img
                            ref={image}
                            src={src}
                            alt={product.name}
                            draggable={false}
                            decoding="sync"
                            onLoad={(event) => ratio === null && setRatio(event.currentTarget.naturalWidth / event.currentTarget.naturalHeight)}
                            style={ratio ? { width: `min(100%, ${100 * ratio}dvh)`, aspectRatio: ratio } : undefined}
                            className={`max-h-dvh max-w-full object-cover will-change-transform ${zoomed ? 'cursor-grab active:cursor-grabbing' : 'cursor-zoom-in'}`}
                        />
                    )}
                </div>
            </div>

            {/* The buttons step aside while the photo is dragged, and on a tap. */}
            <div className="lightbox-chrome pointer-events-none absolute inset-0 flex flex-col justify-between" data-shown={open && chrome}>
                <div className="flex items-start justify-between gap-4 bg-gradient-to-b from-black/60 to-transparent px-4 pt-[max(0.75rem,env(safe-area-inset-top))] pb-10 text-white sm:px-6">
                    <div className="flex min-w-0 flex-col pt-1.5">
                        <p className="truncate text-[0.95rem] font-medium">{product.name}</p>
                        <p className="text-sm text-white/70 tabular-nums">{money(product.price)}</p>
                    </div>
                    <button
                        ref={closeButton}
                        type="button"
                        onClick={() => onClose()}
                        className="press pointer-events-auto flex size-11 shrink-0 items-center justify-center rounded-full bg-white/15 backdrop-blur-md hover:bg-white/25 focus-visible:outline-2 focus-visible:outline-white"
                        aria-label={t('Close')}
                    >
                        <X className="size-5" />
                    </button>
                </div>

                <div className="flex justify-center pb-[max(1.25rem,env(safe-area-inset-bottom))]">
                    <div className="pointer-events-auto flex items-center gap-1 rounded-full bg-white/15 p-1 text-white backdrop-blur-md">
                        <button type="button" onClick={() => zoomAt(view.current.scale / 1.6, { x: 0, y: 0 }, true)} disabled={!zoomed} className="press flex size-10 items-center justify-center rounded-full hover:bg-white/15 disabled:opacity-40" aria-label={t('Zoom out')}>
                            <Minus className="size-4.5" />
                        </button>
                        <button
                            type="button"
                            onClick={() => (zoomed ? applyView({ x: 0, y: 0, scale: 1 }, true) : zoomAt(TAP_ZOOM, { x: 0, y: 0 }, true))}
                            className="press h-10 min-w-16 rounded-full px-3 text-sm font-semibold tabular-nums hover:bg-white/15"
                        >
                            {zoomed ? t('Fit') : t('Zoom')}
                        </button>
                        <button type="button" onClick={() => zoomAt(view.current.scale * 1.6, { x: 0, y: 0 }, true)} className="press flex size-10 items-center justify-center rounded-full hover:bg-white/15" aria-label={t('Zoom in')}>
                            <Plus className="size-4.5" />
                        </button>
                    </div>
                </div>
            </div>
        </div>
    );
}
