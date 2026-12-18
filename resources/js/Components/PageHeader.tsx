import { Head, Link } from '@inertiajs/react';
import { ChevronLeft, ChevronRight, House } from 'lucide-react';
import { useEffect, useRef, useState, type ReactNode } from 'react';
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
                            <Link prefetch
                                href={back.href}
                                className="pressable -ml-2 flex h-11 max-w-full items-center gap-0.5 rounded-lg pr-2 text-callout font-medium text-accent"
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
            <div className="relative flex flex-wrap items-end justify-between gap-x-6 gap-y-4 pt-2 pb-8 lg:pt-8 lg:pb-7">
                {/* A bare title only needs its longest word, so the actions stay beside it on a phone. With a subtitle the block
                    keeps ~14rem, so the sentence is not squeezed into a sliver; the actions then take their own row. */}
                <div className={subtitle ? 'min-w-0 flex-[1_1_14rem]' : 'flex-[1_1_0%]'}>
                    {/* Desktop breadcrumb: home, the page it came from (if any), this page. */}
                    <nav aria-label={t('Breadcrumb')} className="mb-5 hidden items-center gap-2 text-footnote text-fg-3 lg:flex">
                        <Link prefetch href={route('home')} aria-label={t('Home')} className="flex size-7 items-center justify-center rounded-md hover:bg-fg/5 hover:text-fg">
                            <House className="size-4" strokeWidth={1.8} aria-hidden="true" />
                        </Link>
                        {back && !back.mobileOnly && (
                            <>
                                <ChevronRight className="size-3.5" aria-hidden="true" />
                                <Link prefetch href={back.href} className="rounded-md px-1.5 py-0.5 hover:text-fg">
                                    {back.label}
                                </Link>
                            </>
                        )}
                        <ChevronRight className="size-3.5" aria-hidden="true" />
                        <span className="max-w-64 truncate rounded-md bg-surface-2 px-2 py-0.5 font-medium text-fg">{title}</span>
                    </nav>
                    <h1 className="title-ink text-large-title">{title}</h1>
                    {subtitle && <p className="mt-2 text-callout text-fg-2">{subtitle}</p>}
                </div>
                {actions && <div className="flex max-w-full flex-wrap items-center gap-2">{actions}</div>}
                {/* When this passes under the compact bar, the bar fades in. */}
                <div ref={sentinel} aria-hidden="true" className="pointer-events-none absolute bottom-8 left-0 h-px w-px" />
            </div>
        </>
    );
}
