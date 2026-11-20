import { Head } from '@inertiajs/react';
import { useEffect, useRef, useState, type ReactNode } from 'react';
import { cn } from '@/lib/cn';

/**
 * Large title that collapses into a compact translucent bar once you scroll past it.
 * The bar only gets its material and edge when content actually sits underneath.
 */
export function PageHeader({ title, subtitle, actions }: { title: string; subtitle?: ReactNode; actions?: ReactNode }) {
    const sentinel = useRef<HTMLDivElement>(null);
    const [scrolled, setScrolled] = useState(false);

    useEffect(() => {
        const node = sentinel.current;

        if (!node) {
            return;
        }

        const observer = new IntersectionObserver(([entry]) => setScrolled(!entry.isIntersecting), { threshold: 0, rootMargin: '-56px 0px 0px 0px' });
        observer.observe(node);

        return () => observer.disconnect();
    }, []);

    return (
        <>
            <Head title={title} />
            <div
                className={cn(
                    'safe-top sticky top-0 z-30 -mx-4 px-4 transition-[background-color,border-color] duration-200 sm:-mx-6 sm:px-6 lg:hidden',
                    scrolled ? 'material border-b border-line' : 'border-b border-transparent',
                )}
            >
                <div className="flex h-11 items-center justify-center">
                    <span className={cn('text-headline text-fg transition-opacity duration-200', scrolled ? 'opacity-100' : 'opacity-0')} aria-hidden={!scrolled}>
                        {title}
                    </span>
                </div>
            </div>
            <div className="relative flex items-end justify-between gap-4 pt-1 pb-6 lg:pt-10">
                <div className="min-w-0">
                    <h1 className="text-large-title text-fg">{title}</h1>
                    {subtitle && <p className="mt-1 text-callout text-fg-2">{subtitle}</p>}
                </div>
                {actions && <div className="flex shrink-0 items-center gap-2">{actions}</div>}
                {/* When this passes under the compact bar, the bar fades in. */}
                <div ref={sentinel} aria-hidden="true" className="pointer-events-none absolute bottom-6 left-0 h-px w-px" />
            </div>
        </>
    );
}
