import { Link, usePage } from "@inertiajs/react";
import { useEffect, useLayoutEffect, useRef, useState, type ReactNode } from "react";
import { AuthStage } from "@/Components/AuthStage";
import { Logo, LogoSymbol } from "@/Components/Logo";
import { LanguageSwitcher, ThemeSwitcher } from "@/Components/Preferences";
import { loadedGsap, loadGsap } from "@/lib/gsap";
import { useT } from "@/lib/i18n";
import { pageIsReady, whenPageReady } from "@/lib/pageReady";

/**
 * Sign-in, registration, codes and invites. On large screens the page splits: a dark brand stage on the left and the
 * form on the canvas to its right. On phones the form sits directly on the canvas under the logo.
 */
export default function AuthLayout({ children }: { children: ReactNode }) {
    const t = useT();
    const { url } = usePage();
    const body = useRef<HTMLDivElement>(null);
    // The first sign-in screen of a visit waits behind the loader until fonts, files and GSAP are in; only then do the
    // entrances play, so nothing is shown and then hidden again.
    const [ready, setReady] = useState(() => pageIsReady() && loadedGsap() !== null);
    const link = "hit-area text-footnote text-fg-3 transition-colors duration-100 hover:text-fg";

    useEffect(() => {
        if (!ready) {
            let gone = false;
            let timeout = 0;
            // A slow or failed download must not hold the form back.
            const gsapOrGiveUp = Promise.race([loadGsap(), new Promise<void>((done) => (timeout = window.setTimeout(done, 4000)))]);

            void Promise.all([whenPageReady(), gsapOrGiveUp]).then(() => {
                if (!gone) {
                    setReady(true);
                }
            });

            return () => {
                gone = true;
                window.clearTimeout(timeout);
            };
        }

        // The page was inert behind the loader (so the browser's saved-accounts list could not pop up over it):
        // the field that wants focus gets it now.
        // The entrance keeps the form hidden for its first moments, and a hidden field cannot take focus.
        const timer = window.setTimeout(() => {
            const field = body.current?.querySelector<HTMLElement>("[data-autofocus]");

            if (field && document.activeElement === document.body) {
                field.focus({ preventScroll: true });
            }
        }, 450);

        return () => window.clearTimeout(timer);
    }, [ready]);

    // Each sign-in page plays its own entrance: the heading word by word, then the form's rows.
    useLayoutEffect(() => {
        const element = body.current;
        const gsap = loadedGsap();

        if (!element || !ready || !gsap) {
            return;
        }

        const media = gsap.matchMedia();

        media.add("(prefers-reduced-motion: no-preference)", () => {
            const rows = element.querySelectorAll(":scope > form > *, :scope > p, :scope > [data-rise]");

            // Buttons and links ease their own opacity and transform in CSS; that must not fight the entrance.
            gsap.set(rows, { transition: "none" });

            gsap.timeline({ defaults: { ease: "power3.out" } })
                .from("[data-auth-word]", { yPercent: 110, duration: 0.7, stagger: 0.05 }, 0)
                .from("[data-auth-sub]", { autoAlpha: 0, y: 8, duration: 0.6 }, 0.2)
                .from(rows, { autoAlpha: 0, y: 14, duration: 0.6, stagger: 0.055, clearProps: "all" }, 0.25);
        }, element);

        return () => media.revert();
    }, [url, ready]);

    return (
        <>
        <div className="auth-loader" data-done={ready ? "" : undefined} role="status" aria-live="polite" aria-hidden={ready}>
            <span className="boot-splash__mark">
                <LogoSymbol animated className="size-[34px]" />
            </span>
            <span className="boot-splash__name">BusinessOS</span>
            <span className="sr-only">{t("Loading…")}</span>
        </div>
        <div inert={!ready} className="min-h-dvh lg:grid lg:grid-cols-[minmax(0,1fr)_minmax(0,1fr)] lg:gap-3 lg:p-3 xl:grid-cols-[minmax(0,1.08fr)_minmax(0,1fr)]">
            <div className="hidden lg:sticky lg:top-3 lg:block lg:h-[calc(100dvh-1.5rem)]">
                <AuthStage ready={ready} />
            </div>
            <div className="flex min-h-dvh flex-col lg:min-h-[calc(100dvh-1.5rem)]">
                <header className="flex items-center justify-between gap-3 px-5 pt-[calc(var(--safe-top)+1.25rem)] sm:px-8 sm:pt-[calc(var(--safe-top)+1.75rem)] lg:justify-end lg:pt-5">
                    <Logo className="lg:hidden" />
                    <div className="flex items-center gap-2">
                        <LanguageSwitcher className="w-[7.5rem]" />
                        <ThemeSwitcher className="w-[7.5rem] max-lg:hidden" />
                    </div>
                </header>
                <main className="flex flex-1 items-center justify-center px-5 py-10 sm:px-8 lg:py-6">
                    <div ref={body} data-auth-body className="w-full max-w-[26rem]">
                        {children}
                    </div>
                </main>
                <footer className="flex flex-col items-center gap-4 pb-[calc(var(--safe-bottom)+1.25rem)]">
                    <ThemeSwitcher className="w-[7.5rem] lg:hidden" />
                    <nav aria-label={t("Legal")} className="flex flex-wrap items-center justify-center gap-x-5 gap-y-2">
                        <Link href={route("legal.privacy")} className={link}>
                            {t("Privacy Policy")}
                        </Link>
                        <Link href={route("legal.terms")} className={link}>
                            {t("Terms of Service")}
                        </Link>
                        <Link href={route("legal.data-deletion")} className={link}>
                            {t("Data deletion")}
                        </Link>
                    </nav>
                </footer>
            </div>
        </div>
        </>
    );
}

export function AuthHeading({
    title,
    subtitle,
    icon,
    align = "start",
}: {
    title: string;
    subtitle?: ReactNode;
    /** A mark above the title (the code page). */
    icon?: ReactNode;
    align?: "start" | "center";
}) {
    const words = title.split(" ");
    const centered = align === "center";

    return (
        <div className={`mb-8 flex flex-col gap-3 ${centered ? "items-center text-center" : ""}`}>
            {icon}
            <h1
                aria-label={title}
                className="text-[2rem] leading-[1.08] font-[650] tracking-[-0.035em] text-balance text-fg sm:text-[2.25rem]"
            >
                {words.map((word, index) => (
                    <span key={index} aria-hidden="true" className="inline-block overflow-hidden pb-[0.1em] align-top">
                        <span data-auth-word className="inline-block">
                            {word}
                            {index < words.length - 1 ? "\u00a0" : ""}
                        </span>
                    </span>
                ))}
            </h1>
            {subtitle && (
                <p data-auth-sub className="text-callout text-pretty text-fg-2">
                    {subtitle}
                </p>
            )}
        </div>
    );
}
