import { Link, usePage } from "@inertiajs/react";
import type { ReactNode } from "react";
import { Logo } from "@/Components/Logo";
import { LanguageSwitcher, ThemeSwitcher } from "@/Components/Preferences";
import { useT } from "@/lib/i18n";

/**
 * The public legal pages: readable by anyone, signed in or not. A plain reading column, like a document.
 */
export default function LegalLayout({ children }: { children: ReactNode }) {
    const t = useT();
    const { auth } = usePage().props;

    return (
        <div className="flex min-h-dvh flex-col">
            <header className="safe-top mx-auto flex w-full max-w-3xl items-center justify-between gap-3 px-4 pt-3 sm:px-6 sm:pt-5">
                <Link href={auth.user ? route("home") : route("login")} aria-label={t("Home")}>
                    <Logo />
                </Link>
                <div className="flex items-center gap-2">
                    <LanguageSwitcher className="w-[7.5rem]" />
                    <ThemeSwitcher className="hidden w-[7.5rem] sm:flex" />
                </div>
            </header>
            <main className="mx-auto w-full max-w-3xl flex-1 px-4 pt-8 pb-16 sm:px-6 sm:pt-12">{children}</main>
        </div>
    );
}
