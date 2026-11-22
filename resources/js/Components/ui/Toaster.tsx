import { router } from '@inertiajs/react';
import { Bell, CircleAlert, CircleCheck } from 'lucide-react';
import { AnimatePresence, motion, useReducedMotion } from 'motion/react';
import { useEffect, useRef, useState } from 'react';
import { spring } from '@/lib/motion';

interface Toast {
    id: number;
    kind: 'success' | 'error' | 'notification';
    message: string;
    /** Notifications: a second line, and where tapping the toast goes. */
    detail?: string;
    href?: string;
}

export interface NotificationToast {
    message: string;
    detail?: string;
    href?: string;
}

const TOAST_EVENT = 'bos:toast';

/** Show a toast from outside the server flash flow (e.g. a live notification). */
export function showToast(toast: NotificationToast) {
    window.dispatchEvent(new CustomEvent<NotificationToast>(TOAST_EVENT, { detail: toast }));
}

const DURATION_MS = 3500;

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
                incoming.push({ id: nextId.current++, kind: 'success', message: flash.success });
            }

            if (flash.error) {
                incoming.push({ id: nextId.current++, kind: 'error', message: flash.error });
            }

            if (incoming.length > 0) {
                setToasts((current) => [...current, ...incoming].slice(-3));
            }
        });
    }, []);

    useEffect(() => {
        const onToast = (event: Event) => {
            const { message, detail, href } = (event as CustomEvent<NotificationToast>).detail;
            setToasts((current) => [...current, { id: nextId.current++, kind: 'notification' as const, message, detail, href }].slice(-3));
        };

        window.addEventListener(TOAST_EVENT, onToast);

        return () => window.removeEventListener(TOAST_EVENT, onToast);
    }, []);

    const dismiss = (id: number) => setToasts((current) => current.filter((toast) => toast.id !== id));

    return (
        <div aria-live="polite" className="pointer-events-none fixed inset-x-0 top-0 z-[60] flex flex-col items-center gap-2 px-4 pt-[max(0.75rem,var(--safe-top))]">
            <AnimatePresence initial={false}>
                {toasts.map((toast) => (
                    <ToastItem key={toast.id} toast={toast} onDismiss={() => dismiss(toast.id)} reduceMotion={reduceMotion ?? false} />
                ))}
            </AnimatePresence>
        </div>
    );
}

function ToastItem({ toast, onDismiss, reduceMotion }: { toast: Toast; onDismiss: () => void; reduceMotion: boolean }) {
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
    }, [onDismiss]);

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
            className="material pointer-events-auto flex w-full max-w-sm items-center gap-3 rounded-2xl px-4 py-3 shadow-raised"
        >
            {toast.kind === 'success' ? (
                <CircleCheck className="size-5 shrink-0 text-success" />
            ) : toast.kind === 'error' ? (
                <CircleAlert className="size-5 shrink-0 text-danger" />
            ) : (
                <span className="flex size-8 shrink-0 items-center justify-center rounded-[10px] bg-accent-soft text-accent">
                    <Bell className="size-4.5" strokeWidth={2.2} />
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
