import { router } from '@inertiajs/react';
import { CircleAlert, CircleCheck } from 'lucide-react';
import { AnimatePresence, motion, useReducedMotion } from 'motion/react';
import { useEffect, useRef, useState } from 'react';
import { spring } from '@/lib/motion';

interface Toast {
    id: number;
    kind: 'success' | 'error';
    message: string;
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
            {toast.kind === 'success' ? <CircleCheck className="size-5 shrink-0 text-success" /> : <CircleAlert className="size-5 shrink-0 text-danger" />}
            <p className="text-callout font-medium text-fg">{toast.message}</p>
        </motion.div>
    );
}
