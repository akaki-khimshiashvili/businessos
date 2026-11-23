import { Link, usePage } from "@inertiajs/react";
import {
    ClipboardList,
    Ellipsis,
    MessagesSquare,
    Package,
    Plus,
    Users,
    Wallet,
    type LucideIcon,
} from "lucide-react";
import type { ReactNode } from "react";
import { ChatCountBadge } from "@/Components/inbox/ChatsShortcut";
import { LogoMark } from "@/Components/Logo";
import { NotificationBell } from "@/Components/notifications/NotificationBell";
import { useLiveNotifications } from "@/Components/notifications/useLiveNotifications";
import { GlossIcon, type GlossTone } from "@/Components/ui/Glass";
import { cn } from "@/lib/cn";
import { useT } from "@/lib/i18n";

interface NavItem {
    key: string;
    label: string;
    href: string;
    icon: LucideIcon;
    active: boolean;
    /** Phone tab bar only: pages that live under this tab there but have their own sidebar item on desktop. */
    activeOnPhone?: boolean;
    primary?: boolean;
    /** Sidebar only; on phones it lives under More so the tab bar keeps five items. */
    desktopOnly?: boolean;
    /** Gloss color of the sidebar icon tile. */
    tone?: GlossTone;
    /** Count shown at the end of the sidebar item (open chats). */
    badge?: number;
}

function useNavItems(): NavItem[] {
    const t = useT();
    const { can, openChats } = usePage().props;
    const is = (...names: string[]) =>
        names.some((name) => route().current(name));

    const items: NavItem[] = [
        {
            key: "orders",
            label: t("Orders"),
            href: route("orders.index"),
            icon: ClipboardList,
            active: is("orders.index", "orders.show", "orders.edit"),
            tone: "blue",
        },
        {
            key: "inbox",
            label: t("Chats"),
            href: route("inbox.index"),
            icon: MessagesSquare,
            active: is("inbox.*"),
            desktopOnly: true,
            tone: "steel",
            badge: openChats ?? 0,
        },
        {
            key: "products",
            label: t("Products"),
            href: route("products.index"),
            icon: Package,
            active: is("products.*"),
            tone: "amber",
        },
        {
            key: "customers",
            label: t("Customers"),
            href: route("customers.index"),
            icon: Users,
            active: is("customers.*"),
            desktopOnly: true,
            tone: "teal",
        },
        {
            key: "new",
            label: t("New"),
            href: route("orders.create"),
            icon: Plus,
            active: is("orders.create"),
            primary: true,
        },
        {
            key: "money",
            label: t("Money"),
            href: route("money.index"),
            icon: Wallet,
            active: is("money.*"),
            tone: "green",
        },
        {
            key: "more",
            label: t("More"),
            href: route("more"),
            icon: Ellipsis,
            active: is("more", "team.*", "settings.*", "account"),
            activeOnPhone: is(
                "more",
                "inbox.*",
                "customers.*",
                "team.*",
                "settings.*",
                "account",
            ),
            tone: "slate",
        },
    ];

    // Staff never see money (cost prices, profit).
    return items.filter((item) => item.key !== "money" || can.viewFinancials);
}

/**
 * App frame: bottom tab bar on phones, sidebar on desktop. Tab switches are not animated —
 * they happen dozens of times a day and must feel instant.
 */
export default function AppShell({ children }: { children: ReactNode }) {
    const items = useNavItems();
    const { shop, auth } = usePage().props;
    const t = useT();
    useLiveNotifications();

    return (
        <div className="min-h-dvh lg:flex">
            {/* Desktop sidebar: a floating glass widget, inset from the window edges. */}
            <aside className="sticky top-0 hidden h-dvh w-72 shrink-0 p-4 lg:flex">
                <div className="glass flex w-full flex-col gap-3 rounded-[28px] p-3">
                    <div className="glass-well flex items-center gap-3 rounded-[20px] p-3 pr-1.5">
                        <LogoMark className="size-9" />
                        <div className="min-w-0 flex-1">
                            <p className="truncate text-callout font-semibold text-fg">
                                {shop?.name}
                            </p>
                            <p className="text-footnote text-fg-3">
                                {shop?.role === "owner"
                                    ? t("Owner")
                                    : t("Staff")}
                            </p>
                        </div>
                        <NotificationBell />
                    </div>
                    {items
                        .filter((item) => item.primary)
                        .map((item) => (
                            <Link
                                key={item.key}
                                href={item.href}
                                className="pressable flex h-11 shrink-0 items-center justify-center gap-2 rounded-2xl bg-accent text-callout font-semibold text-accent-fg shadow-[inset_0_1px_0_rgb(255_255_255/0.25),0_8px_20px_-8px_var(--accent)] hover:bg-accent-hover"
                            >
                                <item.icon
                                    className="size-5"
                                    strokeWidth={2.4}
                                />
                                {t("New order")}
                            </Link>
                        ))}
                    <nav className="flex flex-col gap-1" aria-label={t("Main")}>
                        {items
                            .filter((item) => !item.primary)
                            .map((item) => (
                                <Link
                                    key={item.key}
                                    href={item.href}
                                    aria-current={
                                        item.active ? "page" : undefined
                                    }
                                    className={cn(
                                        "group flex h-11 items-center gap-2.5 rounded-xl px-2 text-callout transition-[background-color,color,box-shadow] duration-150",
                                        item.active
                                            ? "bg-surface/85 font-semibold text-fg shadow-[0_1px_2px_rgb(0_0_0/0.05),inset_0_0_0_1px_var(--glass-well-edge)] dark:bg-white/7"
                                            : "font-medium text-fg-2 hover:bg-fg/4.5 hover:text-fg",
                                    )}
                                >
                                    <GlossIcon
                                        tone={item.tone ?? "slate"}
                                        size="sm"
                                        active={item.active}
                                        interactive
                                    >
                                        <item.icon
                                            strokeWidth={
                                                item.active ? 2.2 : 1.8
                                            }
                                        />
                                    </GlossIcon>
                                    <span className="truncate">
                                        {item.label}
                                    </span>
                                    <ChatCountBadge
                                        count={item.badge ?? 0}
                                        className="ml-auto"
                                    />
                                </Link>
                            ))}
                    </nav>
                    <div className="mt-auto truncate px-3 pb-1 text-footnote text-fg-3">
                        {auth.user?.email}
                    </div>
                </div>
            </aside>

            <main className="min-w-0 flex-1 pb-[calc(var(--tabbar-height)+var(--safe-bottom)+1.5rem)] lg:pb-10">
                <div className="mx-auto w-full max-w-[1600px] px-4 sm:px-6 lg:px-10 2xl:px-14">
                    {children}
                </div>
            </main>

            {/* Phone tab bar: translucent material, content scrolls underneath. */}
            <nav
                aria-label={t("Main")}
                className="material safe-bottom fixed inset-x-0 bottom-0 z-40 border-t border-[var(--material-edge)] lg:hidden"
            >
                <ul className="mx-auto flex h-[var(--tabbar-height)] max-w-lg items-stretch">
                    {items
                        .filter((item) => !item.desktopOnly)
                        .map((item) => (
                            <li key={item.key} className={cn("flex min-w-0", item.primary ? "w-14 shrink-0 min-[360px]:w-16" : "flex-1")}>
                                {item.primary ? (
                                    <Link
                                        href={item.href}
                                        aria-label={t("New order")}
                                        className="flex flex-1 items-center justify-center"
                                    >
                                        <span className="pressable flex size-11 items-center justify-center rounded-full bg-accent text-accent-fg shadow-[0_4px_14px_var(--accent-soft)]">
                                            <item.icon
                                                className="size-6"
                                                strokeWidth={2.5}
                                            />
                                        </span>
                                    </Link>
                                ) : (
                                    <Link
                                        href={item.href}
                                        aria-current={
                                            (item.activeOnPhone ?? item.active)
                                                ? "page"
                                                : undefined
                                        }
                                        className={cn(
                                            "flex min-w-0 flex-1 flex-col items-center justify-center gap-0.5 text-[clamp(0.625rem,2.8vw,0.6875rem)] font-medium min-[400px]:tracking-[0.01em]",
                                            (item.activeOnPhone ?? item.active)
                                                ? "text-accent"
                                                : "text-fg-3",
                                        )}
                                    >
                                        <item.icon
                                            className="size-6"
                                            strokeWidth={
                                                (item.activeOnPhone ??
                                                item.active)
                                                    ? 2.2
                                                    : 1.8
                                            }
                                        />
                                        <span className="max-w-full truncate px-0.5">
                                            {item.label}
                                        </span>
                                    </Link>
                                )}
                            </li>
                        ))}
                </ul>
            </nav>
        </div>
    );
}
