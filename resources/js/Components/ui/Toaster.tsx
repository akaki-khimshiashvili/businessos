import { router } from '@inertiajs/react';
import { Bell, CircleAlert, CircleCheck, type LucideIcon } from 'lucide-react';
import { AnimatePresence, motion, useReducedMotion } from 'motion/react';
import { useCallback, useEffect, useRef, useState, type CSSProperties } from 'react';
import { GLOSS, type GlossTone } from '@/Components/ui/Glass';
import { spring } from '@/lib/motion';

interface Toast {
    id: number;
    kind: 'success' | 'error' | 'notification';
    message: string;
    /** Notifications: a second line, and where tapping the toast goes. */
    detail?: string;
    href?: string;
    icon?: LucideIcon;
    tone?: GlossTone;
    /** What the notification is about: a newer one about the same thing takes its place. */
    group?: string;
    /** Bumped when the same message arrives again, so its timer starts over. */
    shownAt: number;
}

export interface NotificationToast {
    message: string;
    detail?: string;
    href?: string;
    /** The notification's category, in place of the bell. */
    icon?: LucideIcon;
    tone?: GlossTone;
    group?: string;
}

const TOAST_EVENT = 'bos:toast';

/** Show a toast from outside the server flash flow (e.g. a live notification). */
export function showToast(toast: NotificationToast) {
    window.dispatchEvent(new CustomEvent<NotificationToast>(TOAST_EVENT, { detail: toast }));
}

/** What the web server answers while the app itself is restarting (an update) or not reachable. */
const UNAVAILABLE = [502, 503, 504];

/** The toaster lives outside the pages and their translations, and this must show when the server cannot send any. */
const unavailableMessage = () =>
    document.documentElement.lang === 'ka' ? 'აპი ახლა განახლდება. სცადეთ ისევ რამდენიმე წამში.' : 'The app is updating. Try again in a few seconds.';

const DURATION_MS = 3500;

/** At most this many toasts on screen; a newer one pushes the oldest out. */
const MAX_VISIBLE = 2;

/**
 * Adds toasts to the stack. A toast with the same kind and text as the newest one replaces it
 * (and restarts its timer) instead of stacking a copy; so does a notification about the same thing as one on screen.
 */
function pushToasts(current: Toast[], incoming: Toast[]): Toast[] {
    let next = current;

    for (const toast of incoming) {
        const newest = next[next.length - 1];
        const related = toast.group ? next.find((shown) => shown.group === toast.group) : undefined;

        if (related) {
            next = next.map((shown) => (shown === related ? { ...toast, id: related.id, shownAt: Math.max(toast.shownAt, related.shownAt + 1) } : shown));
            continue;
        }

        if (newest && newest.kind === toast.kind && newest.message === toast.message && newest.detail === toast.detail) {
            next = [...next.slice(0, -1), { ...newest, href: toast.href, shownAt: Math.max(toast.shownAt, newest.shownAt + 1) }];
        } else {
            next = [...next, toast];
        }
    }

    return next.slice(-MAX_VISIBLE);
}

/**
 * Shows one-time flash messages from the server. Toasts enter from the top and leave the same way,
 * and the timer pauses while the tab is hidden so nobody misses one.
 */
export function Toaster() {
    const [toasts, setToasts] = useState<Toast[]>([]);
    const nextId = useRef(1);
    const reduceMotion = useReducedMotion();

    useEffect(() => {
        return router.on('flash', (event) => {
            const flash = event.detail.flash;
            const incoming: Toast[] = [];

            if (flash.success) {
                incoming.push({ id: nextId.current++, kind: 'success', message: flash.success, shownAt: Date.now() });
            }

            if (flash.error) {
                incoming.push({ id: nextId.current++, kind: 'error', message: flash.error, shownAt: Date.now() });
            }

            if (incoming.length > 0) {
                setToasts((current) => pushToasts(current, incoming));
            }
        });
    }, []);

    // Instead of Inertia's white window with the web server's empty error page.
    useEffect(() => {
        return router.on('httpException', (event) => {
            if (UNAVAILABLE.includes(event.detail.response.status)) {
                event.preventDefault();
                setToasts((current) => pushToasts(current, [{ id: nextId.current++, kind: 'error', message: unavailableMessage(), shownAt: Date.now() }]));
            }
        });
    }, []);

    useEffect(() => {
        const onToast = (event: Event) => {
            const { message, detail, href, icon, tone, group } = (event as CustomEvent<NotificationToast>).detail;
            setToasts((current) => pushToasts(current, [{ id: nextId.current++, kind: 'notification', message, detail, href, icon, tone, group, shownAt: Date.now() }]));
        };

        window.addEventListener(TOAST_EVENT, onToast);

        return () => window.removeEventListener(TOAST_EVENT, onToast);
    }, []);

    const dismiss = useCallback((id: number) => setToasts((current) => current.filter((toast) => toast.id !== id)), []);

    return (
        <div aria-live="polite" className="pointer-events-none fixed inset-x-0 top-0 z-[60] flex flex-col items-center gap-2 px-4 pt-[max(0.75rem,var(--safe-top))]">
            <AnimatePresence initial={false}>
                {toasts.map((toast) => (
                    <ToastItem key={toast.id} toast={toast} onDismiss={dismiss} reduceMotion={reduceMotion ?? false} />
                ))}
            </AnimatePresence>
        </div>
    );
}

function ToastItem({ toast, onDismiss: dismissById, reduceMotion }: { toast: Toast; onDismiss: (id: number) => void; reduceMotion: boolean }) {
    const { id, shownAt } = toast;
    const onDismiss = useCallback(() => dismissById(id), [dismissById, id]);

    useEffect(() => {
        let remaining = DURATION_MS;
        let startedAt = Date.now();
        let timer = window.setTimeout(onDismiss, remaining);

        const onVisibility = () => {
            if (document.hidden) {
                window.clearTimeout(timer);
                remaining -= Date.now() - startedAt;
            } else {
                startedAt = Date.now();
                timer = window.setTimeout(onDismiss, Math.max(remaining, 800));
            }
        };

        document.addEventListener('visibilitychange', onVisibility);

        return () => {
            window.clearTimeout(timer);
            document.removeEventListener('visibilitychange', onVisibility);
        };
    }, [onDismiss, shownAt]);

    const Icon = toast.icon ?? Bell;
    const offscreen = reduceMotion ? { opacity: 0 } : { opacity: 0, y: -24, scale: 0.96 };

    return (
        <motion.div
            layout={!reduceMotion}
            initial={offscreen}
            animate={{ opacity: 1, y: 0, scale: 1 }}
            exit={offscreen}
            transition={spring.default}
            drag={reduceMotion ? false : 'y'}
            dragConstraints={{ top: 0, bottom: 0 }}
            dragElastic={{ top: 0.8, bottom: 0.1 }}
            onDragEnd={(_, info) => (info.offset.y < -24 || info.velocity.y < -300) && onDismiss()}
            role={toast.kind === 'error' ? 'alert' : 'status'}
            className="material pointer-events-auto flex w-full max-w-sm items-center gap-3 rounded-xl px-4 py-3 shadow-raised"
        >
            {toast.kind === 'success' ? (
                <CircleCheck className="size-5 shrink-0 text-success" />
            ) : toast.kind === 'error' ? (
                <CircleAlert className="size-5 shrink-0 text-danger" />
            ) : (
                <span
                    className={
                        toast.tone
                            ? 'flex size-8 shrink-0 items-center justify-center rounded-lg bg-[color-mix(in_oklab,var(--tone)_15%,transparent)] text-(--tone)'
                            : 'flex size-8 shrink-0 items-center justify-center rounded-lg bg-accent-soft text-accent'
                    }
                    style={toast.tone ? ({ '--tone': GLOSS[toast.tone] } as CSSProperties) : undefined}
                    aria-hidden="true"
                >
                    <Icon className="size-4.5" strokeWidth={2.2} />
                </span>
            )}
            {toast.href ? (
                <button
                    type="button"
                    className="flex min-w-0 flex-1 flex-col text-left"
                    onClick={() => {
                        router.visit(toast.href as string);
                        onDismiss();
                    }}
                >
                    <span className="text-callout font-semibold text-fg">{toast.message}</span>
                    {toast.detail && <span className="line-clamp-1 text-footnote text-fg-2">{toast.detail}</span>}
                </button>
            ) : (
                <p className="text-callout font-medium text-fg">{toast.message}</p>
            )}
        </motion.div>
    );
}
