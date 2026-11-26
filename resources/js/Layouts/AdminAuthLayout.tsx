import type { ReactNode } from "react";
import { LogoMark } from "@/Components/Logo";

/**
 * The console's sign-in pages: plain and solid, nothing of the shop app's sign-in, so it is clear this is a different
 * door.
 */
export default function AdminAuthLayout({ children }: { children: ReactNode }) {
    return (
        <div className="admin-console flex min-h-dvh flex-col items-center justify-center bg-canvas px-4 py-10">
            <div className="flex w-full max-w-sm flex-col gap-6">
                <div className="flex items-center gap-2.5">
                    <LogoMark className="size-8" />
                    <span className="text-callout font-semibold text-fg">BusinessOS</span>
                    <span className="rounded-md bg-fg px-1.5 py-0.5 text-[11px] leading-4 font-bold tracking-wide text-canvas uppercase">Console</span>
                </div>
                <div className="rounded-2xl border border-separator bg-surface p-6">{children}</div>
                <p className="text-caption text-fg-3">For BusinessOS operators only. Sign-ins are recorded.</p>
            </div>
        </div>
    );
}
