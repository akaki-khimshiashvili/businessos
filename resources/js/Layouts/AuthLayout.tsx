import type { ReactNode } from "react";
import { Logo } from "@/Components/Logo";
import { LanguageSwitcher, ThemeSwitcher } from "@/Components/Preferences";

/**
 * Sign-in, registration, codes and invites. On phones the form sits directly on the canvas;
 * on larger screens it floats on a card.
 */
export default function AuthLayout({ children }: { children: ReactNode }) {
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
                <div className="enter-fade w-full max-w-[26rem] sm:rounded-[28px] sm:bg-surface sm:p-8 sm:shadow-raised">
                    {children}
                </div>
            </main>
            <footer className="safe-bottom flex justify-center pb-4 sm:hidden">
                <ThemeSwitcher className="w-[7.5rem]" />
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
            <h1 className="text-large-title text-fg">{title}</h1>
            {subtitle && <p className="text-callout text-fg-2">{subtitle}</p>}
        </div>
    );
}
