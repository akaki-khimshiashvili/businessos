import { Head, Link } from '@inertiajs/react';
import { ChevronLeft } from 'lucide-react';
import { useEffect, useRef, useState, type MouseEvent, type ReactNode } from 'react';
import { ChatsShortcut } from '@/Components/inbox/ChatsShortcut';
import { NotificationBell } from '@/Components/notifications/NotificationBell';
import { cn } from '@/lib/cn';
import { useT } from '@/lib/i18n';

export interface BackLink {
    href: string;
    /** The page it goes back to ("Chats", "Customers"), shown next to the arrow. */
    label: string;
    /** Only on phones: for pages that are in the desktop sidebar but sit under "More" on phones. */
    mobileOnly?: boolean;
    /** For a step back inside the same page: call `preventDefault` to stay on it. */
    onClick?: (event: MouseEvent) => void;
}

/**
 * Large title that collapses into a compact translucent bar once you scroll past it.
 * The bar only gets its material and edge when content actually sits underneath.
 *
 * Inner pages pass `back`: on phones it sits at the left of the bar and stays reachable while scrolling
 * (there is no sidebar there); on desktop it is a small link above the title.
 */
export function PageHeader({ title, subtitle, actions, back }: { title: string; subtitle?: ReactNode; actions?: ReactNode; back?: BackLink }) {
    const t = useT();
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
                {/* Back | title | chats + bell, so the title stays centred whatever the back label's length. */}
                <div className="grid h-11 grid-cols-[minmax(0,1fr)_auto_minmax(0,1fr)] items-center gap-2">
                    <div className="min-w-0">
                        {back && (
                            <Link prefetch={!back.onClick}
                                href={back.href}
                                onClick={back.onClick}
                                className="pressable -ml-2 flex h-11 max-w-full items-center gap-0.5 rounded-lg pr-2 text-callout font-medium text-fg-2"
                            >
                                <ChevronLeft className="size-6 shrink-0" strokeWidth={2.2} aria-hidden="true" />
                                <span className="truncate">{back.label}</span>
                            </Link>
                        )}
                    </div>
                    {/* Takes no width until it shows, so the back label has the whole bar while the large title is on screen. */}
                    <span
                        className={cn('truncate text-headline text-fg transition-opacity duration-200', scrolled ? 'max-w-[44vw] opacity-100' : 'max-w-0 opacity-0')}
                        aria-hidden={!scrolled}
                    >
                        {title}
                    </span>
                    <div className="-mr-2 flex justify-end">
                        <ChatsShortcut />
                        <NotificationBell />
                    </div>
                </div>
            </div>
            <div className="relative flex flex-wrap items-end justify-between gap-x-6 gap-y-4 pt-2 pb-7 lg:pt-10 lg:pb-8">
                {/* A bare title only needs its longest word, so the actions stay beside it on a phone. With a subtitle the block
                    keeps ~14rem, so the sentence is not squeezed into a sliver; the actions then take their own row. */}
                <div className={subtitle ? 'min-w-0 flex-[1_1_14rem]' : 'flex-[1_1_0%]'}>
                    {/* Desktop: the way back to the page above. A section's own page needs none: the sidebar shows where you are. */}
                    {back && !back.mobileOnly && (
                        <nav aria-label={t('Breadcrumb')} className="mb-3 hidden lg:block">
                            <Link prefetch href={back.href} className="hit-area inline-flex items-center gap-1 text-footnote font-medium text-fg-3 transition-colors duration-150 hover:text-fg">
                                <ChevronLeft className="size-4" aria-hidden="true" />
                                {back.label}
                            </Link>
                        </nav>
                    )}
                    <h1 className="title-ink text-large-title">{title}</h1>
                    {subtitle && <p className="mt-1.5 text-callout text-fg-3">{subtitle}</p>}
                </div>
                {actions && <div className="flex max-w-full flex-wrap items-center gap-2">{actions}</div>}
                {/* When this passes under the compact bar, the bar fades in. */}
                <div ref={sentinel} aria-hidden="true" className="pointer-events-none absolute bottom-8 left-0 h-px w-px" />
            </div>
        </>
    );
}
