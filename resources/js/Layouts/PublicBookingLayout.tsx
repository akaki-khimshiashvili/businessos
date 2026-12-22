import { usePage } from '@inertiajs/react';
import { useEffect, useState, type ReactNode } from 'react';
import { LanguageSwitcher, ThemeSwitcher } from '@/Components/Preferences';
import { cn } from '@/lib/cn';
import { useT } from '@/lib/i18n';
import { setMoneyCurrency } from '@/lib/money';
import type { PublicClinic } from '@/lib/book';

/**
 * A clinic's public booking pages: no app chrome, a translucent top bar with the language and theme switches, the
 * clinic name fading in once the page's hero title (`data-book-hero`) has scrolled away. Mobile first.
 */
export default function PublicBookingLayout({ children }: { children: ReactNode }) {
    const t = useT();
    const { clinic } = usePage<{ clinic?: PublicClinic }>().props;
    const [scrolled, setScrolled] = useState(false);
    const [heroGone, setHeroGone] = useState(false);

    setMoneyCurrency(clinic?.currency);

    const isAppointments = clinic?.businessType === 'appointments';

    // The teal palette is the clinic's; an appointments business keeps the plain shop colours.
    useEffect(() => {
        if (isAppointments) {
            delete document.documentElement.dataset.business;
        } else {
            document.documentElement.dataset.business = 'clinic';
        }
    }, [isAppointments]);

    useEffect(() => {
        let frame = 0;

        const read = () => {
            const hero = document.querySelector('[data-book-hero]');

            setScrolled(window.scrollY > 4);
            setHeroGone(hero ? hero.getBoundingClientRect().bottom < 64 : true);
        };
        const onScroll = () => {
            window.cancelAnimationFrame(frame);
            frame = window.requestAnimationFrame(read);
        };

        read();
        window.addEventListener('scroll', onScroll, { passive: true });
        window.addEventListener('resize', onScroll);

        return () => {
            window.cancelAnimationFrame(frame);
            window.removeEventListener('scroll', onScroll);
            window.removeEventListener('resize', onScroll);
        };
    }, []);

    return (
        <div className="flex min-h-dvh flex-col">
            <a href="#book-main" className="sr-only focus:not-sr-only focus:absolute focus:left-3 focus:top-3 focus:z-50 focus:rounded-lg focus:bg-surface focus:px-4 focus:py-2 focus:text-fg">
                {t('Skip to content')}
            </a>
            <header
                className={cn(
                    'material safe-top sticky top-0 z-40 border-b transition-[border-color] duration-200 contrast-more:border-fg/40',
                    scrolled ? 'border-separator' : 'border-transparent',
                )}
            >
                <div className="mx-auto flex h-14 w-full max-w-[45rem] items-center justify-between gap-3 px-4 sm:px-6">
                    <span aria-hidden={!heroGone} className={cn('min-w-0 line-clamp-2 text-[1rem] leading-tight font-semibold tracking-[-0.01em] [overflow-wrap:anywhere] text-fg transition-opacity duration-200 ease-out', heroGone ? 'opacity-100' : 'opacity-0')}>
                        {clinic?.name}
                    </span>
                    <div className="flex shrink-0 items-center gap-2">
                        <LanguageSwitcher className="w-[6.5rem]" />
                        <ThemeSwitcher className="w-[6rem]" />
                    </div>
                </div>
            </header>
            <main id="book-main" className="mx-auto w-full max-w-[45rem] flex-1 px-4 pt-6 pb-16 sm:px-6 sm:pt-10">
                {children}
            </main>
            <footer className="px-4 pb-6 text-center text-footnote text-fg-3">{t('Booking by BusinessOS')}</footer>
        </div>
    );
}
