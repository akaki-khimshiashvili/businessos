import { useEffect, useLayoutEffect, useState, type ReactNode, type RefObject } from 'react';
import { cn } from '@/lib/cn';

/** True when the visitor asked for less motion. */
export function prefersReducedMotion(): boolean {
    return typeof window !== 'undefined' && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
}

/**
 * First-load entrance: items fade and rise 40ms apart, once. Reduced motion shows them at once.
 */
export function Reveal({ index = 0, className, children }: { index?: number; className?: string; children: ReactNode }) {
    const [entered, setEntered] = useState(false);

    useEffect(() => {
        const frame = window.requestAnimationFrame(() => setEntered(true));

        return () => window.cancelAnimationFrame(frame);
    }, []);

    return (
        <div
            style={{ transitionDelay: `${index * 40}ms` }}
            className={cn(
                'transition-[opacity,transform] duration-[420ms] ease-(--ease-out) motion-reduce:translate-y-0 motion-reduce:opacity-100 motion-reduce:transition-none',
                entered ? 'translate-y-0 opacity-100' : 'translate-y-2 opacity-0',
                className,
            )}
        >
            {children}
        </div>
    );
}

/**
 * Measures the active child of a row (`[data-key]`) so a pill can glide to it with a transform. The width is set
 * directly; only the transform is transitioned.
 */
export function useIndicator(container: RefObject<HTMLElement | null>, active: string | null, deps: unknown[] = []): { x: number; width: number; ready: boolean } {
    const [box, setBox] = useState({ x: 0, width: 0, ready: false });

    useLayoutEffect(() => {
        const measure = () => {
            const element = active === null ? null : container.current?.querySelector<HTMLElement>(`[data-key="${CSS.escape(active)}"]`);

            if (element) {
                setBox((current) => (current.x === element.offsetLeft && current.width === element.offsetWidth && current.ready ? current : { x: element.offsetLeft, width: element.offsetWidth, ready: true }));
            } else {
                setBox((current) => (current.ready ? { ...current, ready: false } : current));
            }
        };

        measure();
        window.addEventListener('resize', measure);

        return () => window.removeEventListener('resize', measure);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [active, container, ...deps]);

    return box;
}

/** The sliding pill itself: transform and opacity only. */
export function Indicator({ box, className, animate }: { box: { x: number; width: number; ready: boolean }; className?: string; animate: boolean }) {
    return (
        <span
            aria-hidden="true"
            style={{ width: box.width, transform: `translateX(${box.x}px)` }}
            className={cn(
                'pointer-events-none absolute top-0 left-0 h-full',
                animate && 'transition-[transform,opacity] duration-[220ms] ease-(--ease-out) motion-reduce:duration-[120ms]',
                box.ready ? 'opacity-100' : 'opacity-0',
                className,
            )}
        />
    );
}

/** A text field at 16px (no iOS zoom) with its label above and an inline error. */
export function Field({ label, error, hint, children }: { label: string; error?: string; hint?: string; children: (props: { id: string; className: string; 'aria-invalid': boolean | undefined; 'aria-describedby': string | undefined }) => ReactNode }) {
    const id = `field-${label.replace(/\W+/g, '-').toLowerCase()}`;
    const note = error ? `${id}-error` : hint ? `${id}-hint` : undefined;

    return (
        <div className="flex flex-col gap-1.5">
            <label htmlFor={id} className="px-1 text-[0.8125rem] font-medium text-fg-2">{label}</label>
            {children({
                id,
                'aria-invalid': error ? true : undefined,
                'aria-describedby': note,
                className: cn(
                    'w-full rounded-2xl border bg-surface-2 px-4 text-[1rem] text-fg outline-none transition-[border-color,background-color,box-shadow] duration-150 ease-out placeholder:text-fg-3',
                    'focus:border-accent focus:bg-surface focus:shadow-[0_0_0_4px_var(--accent-soft)]',
                    error ? 'border-danger' : 'border-transparent',
                ),
            })}
            {error ? <p id={`${id}-error`} role="alert" className="px-1 text-[0.8125rem] text-danger">{error}</p> : hint ? <p id={`${id}-hint`} className="px-1 text-[0.8125rem] text-fg-3">{hint}</p> : null}
        </div>
    );
}
