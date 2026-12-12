import { Link } from "@inertiajs/react";
import type { ReactNode } from "react";
import { Logo } from "@/Components/Logo";
import { LanguageSwitcher, ThemeSwitcher } from "@/Components/Preferences";
import { useT } from "@/lib/i18n";

/**
 * Sign-in, registration, codes and invites. On phones the form sits directly on the canvas;
 * on larger screens it floats on a card.
 */
export default function AuthLayout({ children }: { children: ReactNode }) {
    const t = useT();
    const link = "hit-area text-footnote text-fg-3 transition-colors duration-100 hover:text-fg";

    return (
        <div className="flex min-h-dvh flex-col">
            <header className="safe-top flex items-center justify-between gap-3 px-4 pt-3 sm:px-6 sm:pt-5">
                <Logo />
                <div className="flex items-center gap-2">
                    <LanguageSwitcher className="w-[7.5rem]" />
                    <ThemeSwitcher className="hidden w-[7.5rem] sm:flex" />
                </div>
            </header>
            <main className="flex flex-1 items-start justify-center px-4 pt-8 pb-12 sm:items-center sm:px-6 sm:pt-6">
                <div className="enter-fade w-full max-w-[26rem] sm:rounded-xl sm:bg-surface sm:p-8 sm:shadow-raised">
                    {children}
                </div>
            </main>
            <footer className="safe-bottom flex flex-col items-center gap-4 pb-5">
                <ThemeSwitcher className="w-[7.5rem] sm:hidden" />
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
    );
}

export function AuthHeading({
    title,
    subtitle,
}: {
    title: string;
    subtitle?: ReactNode;
}) {
    return (
        <div className="mb-7 flex flex-col gap-2">
            <h1 className="text-title text-balance text-fg sm:text-[1.75rem]">{title}</h1>
            {subtitle && <p className="text-callout text-fg-2">{subtitle}</p>}
        </div>
    );
}
