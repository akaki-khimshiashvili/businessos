import { useLayoutEffect, useRef } from 'react';
import { LogoSymbol, MONOGRAM_PATH, MONOGRAM_VIEWBOX } from '@/Components/Logo';
import { loadedGsap } from '@/lib/gsap';
import { useT } from '@/lib/i18n';

/** What the product does, in the words the sign-up page already uses. */
const LEDGER = ['Your chats, clients and records in one place', 'AI answers your customers around the clock', 'Bookings, orders and sales, always in view'];

/**
 * The left half of the sign-in pages (large screens): the monogram drawn in outline, a light that follows the pointer,
 * one line of promise and what is inside. Always dark, in both themes. Everything is on screen from the first frame
 * and the motion is layered on top; with reduced motion nothing moves.
 */
export function AuthStage({ ready }: { ready: boolean }) {
    const t = useT();
    const root = useRef<HTMLElement>(null);

    useLayoutEffect(() => {
        const element = root.current;
        // Fetched by the layout before it says ready; without it the stage stays as drawn.
        const gsap = loadedGsap();

        if (!element || !ready || !gsap) {
            return;
        }

        const media = gsap.matchMedia();

        media.add('(min-width: 1024px) and (prefers-reduced-motion: no-preference)', () => {
            const timeline = gsap.timeline({ defaults: { ease: 'power3.out' } });

            timeline
                .from('[data-stage-outline]', { strokeDashoffset: 1, duration: 2, ease: 'power2.inOut' }, 0)
                .from('[data-stage-fill]', { opacity: 0, duration: 1.4, ease: 'power1.out' }, 0.9)
                .from('[data-stage-word]', { yPercent: 115, duration: 0.9, stagger: 0.06 }, 0.35)
                .from('[data-stage-row]', { autoAlpha: 0, y: 14, duration: 0.7, stagger: 0.1 }, 0.9)
                .from('[data-stage-brand]', { autoAlpha: 0, y: -8, duration: 0.6 }, 0.2)
                // The travelling light waits until the outline has been drawn, so it never runs along a line that is not there yet.
                .from('.auth-cut', { opacity: 0, duration: 0.8, ease: 'power1.out' }, 2);

            const bounds = () => element.getBoundingClientRect();
            const rest = { x: bounds().width * 0.62, y: bounds().height * 0.38 };

            gsap.set(element, { '--mx': `${rest.x}px`, '--my': `${rest.y}px` });

            const letter = element.querySelector('[data-stage-letter]');
            const moveLetterX = gsap.quickTo(letter, 'x', { duration: 1.1, ease: 'power3.out' });
            const moveLetterY = gsap.quickTo(letter, 'y', { duration: 1.1, ease: 'power3.out' });

            const follow = (x: number, y: number) => {
                const box = bounds();

                gsap.to(element, { '--mx': `${x}px`, '--my': `${y}px`, duration: 0.7, ease: 'power3.out', overwrite: 'auto' });
                moveLetterX(((x / box.width) - 0.5) * -28);
                moveLetterY(((y / box.height) - 0.5) * -28);
            };

            const onMove = (event: PointerEvent) => {
                if (event.pointerType === 'mouse') {
                    const box = bounds();
                    follow(event.clientX - box.left, event.clientY - box.top);
                }
            };

            const settle = () => follow(rest.x, rest.y);

            const onVisibility = () => {
                if (document.hidden) {
                    settle();
                }
            };

            element.addEventListener('pointermove', onMove);
            element.addEventListener('pointerleave', settle);
            window.addEventListener('blur', settle);
            document.addEventListener('visibilitychange', onVisibility);

            return () => {
                element.removeEventListener('pointermove', onMove);
                element.removeEventListener('pointerleave', settle);
                window.removeEventListener('blur', settle);
                document.removeEventListener('visibilitychange', onVisibility);
            };
        }, element);

        return () => media.revert();
    }, [ready]);

    const headline = t('Run your whole business from one place.').split(' ');

    return (
        <aside ref={root} className="auth-stage relative hidden h-full overflow-hidden rounded-[1.75rem] ring-1 ring-white/10 lg:block" aria-label="BusinessOS">
            <div className="auth-stage__grid pointer-events-none absolute inset-0" aria-hidden="true" />
            <div className="auth-stage__light pointer-events-none absolute inset-0" aria-hidden="true" />

            <div data-stage-letter className="pointer-events-none absolute -right-[18%] top-[4%] w-[80%]" aria-hidden="true">
                <svg viewBox={MONOGRAM_VIEWBOX} className="size-full overflow-visible">
                    <path data-stage-fill d={MONOGRAM_PATH} fill="white" fillOpacity="0.045" fillRule="evenodd" />
                    <path
                        data-stage-outline
                        d={MONOGRAM_PATH}
                        pathLength={1}
                        strokeDasharray={1}
                        strokeDashoffset={0}
                        fill="none"
                        fillRule="evenodd"
                        stroke="white"
                        strokeOpacity="0.34"
                        strokeWidth="2.2"
                        strokeLinejoin="round"
                    />
                    <path className="auth-cut" d={MONOGRAM_PATH} pathLength={1} fillRule="evenodd" strokeLinejoin="round" fill="none" stroke="var(--accent)" strokeWidth="3" strokeLinecap="round" style={{ filter: 'drop-shadow(0 0 6px var(--accent))' }} />
                </svg>
            </div>

            <div className="pointer-events-none absolute inset-x-0 bottom-0 h-[58%] bg-linear-to-t from-[#08090c] via-[#08090c]/80 to-transparent" aria-hidden="true" />

            <div className="relative flex h-full flex-col justify-between p-9 xl:p-11">
                <div data-stage-brand className="flex items-center gap-2 text-white">
                    <LogoSymbol className="size-9" />
                    <span className="font-sans text-[1.375rem] leading-none font-[750] tracking-[-0.042em]">
                        BusinessOS
                    </span>
                </div>

                <div className="flex max-w-[30rem] flex-col gap-9">
                    <h2 className="text-[clamp(2.25rem,3.6vw,3.5rem)] leading-[1.04] font-[650] tracking-[-0.035em] text-balance" aria-label={headline.join(' ')}>
                        {headline.map((word, index) => (
                            <span key={index} aria-hidden="true" className="inline-block overflow-hidden pb-[0.12em] align-top">
                                <span data-stage-word className="inline-block">
                                    {word}
                                    {index < headline.length - 1 ? '\u00a0' : ''}
                                </span>
                            </span>
                        ))}
                    </h2>

                    <ol className="flex flex-col border-t border-white/12">
                        {LEDGER.map((item, index) => (
                            <li key={item} data-stage-row className="flex items-baseline gap-4 border-b border-white/12 py-3.5">
                                <span className="w-5 shrink-0 font-mono text-[0.75rem] text-white/40 tabular-nums">{String(index + 1).padStart(2, '0')}</span>
                                <span className="text-callout text-pretty text-white/78">{t(item)}</span>
                            </li>
                        ))}
                    </ol>
                </div>
            </div>
        </aside>
    );
}
