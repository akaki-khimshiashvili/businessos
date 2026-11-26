import { Link, router, usePage } from "@inertiajs/react";
import { BellRing, CreditCard, Inbox, HeartPulse, LayoutGrid, LogOut, ScrollText, ShieldCheck, Store, type LucideIcon } from "lucide-react";
import type { ReactNode } from "react";
import { LogoMark } from "@/Components/Logo";
import { cn } from "@/lib/cn";

interface ConsoleNavItem {
    label: string;
    href: string;
    icon: LucideIcon;
    active: boolean;
    /** Open alerts: a red count beside the item. */
    badge?: number;
}

/**
 * The admin console's frame: an operator tool with its own look, so it is never mistaken for a shop. A solid rail
 * with the sections grouped by job (the business, operations), the environment always visible, and the signed-in
 * admin with sign out at the bottom. Phones get the sections as a strip under a slim top bar.
 */
export default function AdminLayout({ children }: { children: ReactNode }) {
    const { admin } = usePage().props;
    const is = (name: string) => route().current(name);

    const groups: { title: string; items: ConsoleNavItem[] }[] = [
        {
            title: "Business",
            items: [
                { label: "Overview", href: route("admin.overview"), icon: LayoutGrid, active: is("admin.overview") },
                { label: "Shops", href: route("admin.shops.index"), icon: Store, active: is("admin.shops.*") },
                { label: "Payments", href: route("admin.payments.index"), icon: CreditCard, active: is("admin.payments.*") },
                { label: "Requests", href: route("admin.requests"), icon: Inbox, active: is("admin.requests*"), badge: admin?.newRequests ?? 0 },
            ],
        },
        {
            title: "Operations",
            items: [
                { label: "Alerts", href: route("admin.alerts"), icon: BellRing, active: is("admin.alerts"), badge: admin?.openAlerts ?? 0 },
                { label: "Health", href: route("admin.health"), icon: HeartPulse, active: is("admin.health*") },
                { label: "Logs", href: route("admin.logs"), icon: ScrollText, active: is("admin.logs") },
                { label: "Security", href: route("admin.security"), icon: ShieldCheck, active: is("admin.security") },
            ],
        },
    ];

    const signOut = () => router.post(route("admin.logout"));

    return (
        <div className="admin-console min-h-dvh bg-canvas lg:flex">
            <aside className="sticky top-0 hidden h-dvh w-60 shrink-0 flex-col border-r border-separator bg-surface lg:flex">
                <div className="flex h-14 items-center gap-2.5 border-b border-separator px-4">
                    <LogoMark className="size-7" />
                    <span className="text-callout font-semibold text-fg">BusinessOS</span>
                    <span className="rounded-md bg-fg px-1.5 py-0.5 text-[11px] leading-4 font-bold tracking-wide text-canvas uppercase">Console</span>
                </div>

                <div className="px-3 pt-3">
                    <EnvironmentBadge />
                </div>

                <nav className="scroll-area flex flex-1 flex-col gap-5 overflow-y-auto px-3 py-4" aria-label="Admin console">
                    {groups.map((group) => (
                        <div key={group.title} className="flex flex-col gap-0.5">
                            <p className="px-2.5 pb-1 text-[11px] leading-4 font-semibold tracking-wider text-fg-3 uppercase">{group.title}</p>
                            {group.items.map((item) => (
                                <Link
                                    key={item.label}
                                    href={item.href}
                                    prefetch="hover"
                                    aria-current={item.active ? "page" : undefined}
                                    className={cn(
                                        "flex h-9 items-center gap-2.5 rounded-lg px-2.5 text-footnote transition-colors duration-100",
                                        item.active ? "bg-accent-soft font-semibold text-accent" : "font-medium text-fg-2 hover:bg-surface-2 hover:text-fg",
                                    )}
                                >
                                    <item.icon className="size-4.5 shrink-0" strokeWidth={item.active ? 2.2 : 1.8} />
                                    {item.label}
                                    {(item.badge ?? 0) > 0 && (
                                        <span className="ml-auto rounded-md bg-danger px-1.5 text-caption leading-5 font-bold text-white tabular-nums" aria-label={`${item.badge} open`}>
                                            {item.badge}
                                        </span>
                                    )}
                                </Link>
                            ))}
                        </div>
                    ))}
                </nav>

                <div className="flex items-center gap-2 border-t border-separator p-3">
                    <div className="min-w-0 flex-1 px-1">
                        <p className="truncate text-footnote font-semibold text-fg">{admin?.name}</p>
                        <p className="truncate text-caption text-fg-3">{admin?.email}</p>
                    </div>
                    <button
                        type="button"
                        onClick={signOut}
                        className="flex size-9 shrink-0 items-center justify-center rounded-lg text-fg-3 transition-colors duration-100 hover:bg-surface-2 hover:text-fg"
                        aria-label="Sign out of the console"
                        title="Sign out"
                    >
                        <LogOut className="size-4.5" />
                    </button>
                </div>
            </aside>

            <div className="min-w-0 flex-1">
                <div className="sticky top-0 z-20 border-b border-separator bg-surface/95 backdrop-blur lg:hidden">
                    <div className="flex h-12 items-center gap-2 px-4 pt-[env(safe-area-inset-top)]">
                        <LogoMark className="size-6" />
                        <span className="text-footnote font-semibold text-fg">Console</span>
                        <div className="ml-auto flex items-center gap-1">
                            <EnvironmentBadge compact />
                            <button type="button" onClick={signOut} className="flex size-9 items-center justify-center rounded-lg text-fg-3" aria-label="Sign out of the console">
                                <LogOut className="size-4.5" />
                            </button>
                        </div>
                    </div>
                    <nav className="no-scrollbar flex gap-1 overflow-x-auto px-3 pb-2" aria-label="Admin console">
                        {groups.flatMap((group) => group.items).map((item) => (
                            <Link
                                key={item.label}
                                href={item.href}
                                aria-current={item.active ? "page" : undefined}
                                className={cn(
                                    "flex h-8 shrink-0 items-center gap-1.5 rounded-lg px-3 text-footnote font-semibold",
                                    item.active ? "bg-accent-soft text-accent" : "text-fg-2",
                                )}
                            >
                                <item.icon className="size-4" />
                                {item.label}
                                {(item.badge ?? 0) > 0 && <span className="rounded bg-danger px-1 text-caption leading-4 font-bold text-white">{item.badge}</span>}
                            </Link>
                        ))}
                    </nav>
                </div>
                <main className="mx-auto w-full max-w-7xl px-4 py-6 sm:px-6 lg:px-8 lg:py-8">{children}</main>
            </div>
        </div>
    );
}

/** Which system this is, always on screen: a console on production must look different from a local one. */
function EnvironmentBadge({ compact = false }: { compact?: boolean }) {
    const { admin } = usePage().props;
    const isProduction = admin?.environment === "production";
    const label = isProduction ? "Production" : admin?.environment === "local" ? "Local" : (admin?.environment ?? "");

    return (
        <div
            className={cn(
                "flex items-center gap-2 rounded-lg text-caption font-semibold",
                compact ? "h-7 px-2" : "h-8 px-2.5",
                isProduction ? "bg-danger-soft text-danger" : "bg-surface-2 text-fg-2",
            )}
        >
            <span className={cn("size-1.5 shrink-0 rounded-full", isProduction ? "bg-danger" : "bg-success")} aria-hidden="true" />
            <span className="capitalize">{label}</span>
            {admin?.testPayments && !compact && <span className="ml-auto text-warning">Test payments</span>}
        </div>
    );
}
