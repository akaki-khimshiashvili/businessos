import { Link, usePage } from "@inertiajs/react";
import {
    BadgePercent,
    ClipboardList,
    Ellipsis,
    Megaphone,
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
            key: "sales",
            label: t("Promotions"),
            href: route("sales.index"),
            icon: BadgePercent,
            active: is("sales.*"),
            desktopOnly: true,
            tone: "rose",
        },
        {
            key: "posts",
            label: t("Posts"),
            href: route("posts.index"),
            icon: Megaphone,
            active: is("posts.*"),
            desktopOnly: true,
            tone: "green",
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
                "sales.*",
                "posts.*",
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
            <aside className="sticky top-0 hidden h-dvh w-76 shrink-0 p-5 pr-0 lg:flex">
                <div className="glass scroll-area flex w-full flex-col gap-4 overflow-y-auto rounded-[28px] p-3.5">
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
                                prefetch="hover"
                                className="pressable sheen flex h-12 shrink-0 items-center justify-center gap-2 rounded-2xl bg-accent text-callout font-semibold text-accent-fg hover:bg-accent-hover"
                            >
                                <item.icon
                                    className="size-5"
                                    strokeWidth={2.4}
                                />
                                {t("New order")}
                            </Link>
                        ))}
                    <nav className="flex flex-col gap-1.5" aria-label={t("Main")}>
                        {items
                            .filter((item) => !item.primary)
                            .map((item) => (
                                <Link
                                    key={item.key}
                                    href={item.href}
                                    prefetch={["mount", "hover"]}
                                    aria-current={
                                        item.active ? "page" : undefined
                                    }
                                    className={cn(
                                        "group flex h-11 items-center gap-3 rounded-2xl px-2.5 text-callout transition-[background-color,color,box-shadow] duration-150",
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

            <main className="min-w-0 flex-1 pb-[calc(var(--tabbar-height)+var(--safe-bottom)+2.75rem)] lg:pb-14">
                <div className="mx-auto w-full max-w-[1600px] px-4 sm:px-6 lg:px-10 2xl:px-16">
                    {children}
                </div>
            </main>

            {/* Phone dock: a floating translucent pill inset from the screen edges; content scrolls underneath. */}
            <nav
                aria-label={t("Main")}
                className="material fixed inset-x-1.5 bottom-[max(0.75rem,var(--safe-bottom))] z-40 mx-auto max-w-lg rounded-[26px] px-0.5 min-[380px]:inset-x-3 min-[380px]:px-1 shadow-[inset_0_1px_0_var(--material-edge),0_0_0_1px_var(--line),0_18px_40px_-12px_rgb(0_0_0/0.35)] lg:hidden"
            >
                <ul className="flex h-(--tabbar-height) items-stretch">
                    {items
                        .filter((item) => !item.desktopOnly)
                        .map((item) => (
                            <li key={item.key} className={cn("flex min-w-0", item.primary ? "w-11.5 shrink-0 min-[360px]:w-14 min-[400px]:w-16" : "flex-1")}>
                                {item.primary ? (
                                    <Link
                                        href={item.href}
                                        prefetch="hover"
                                        aria-label={t("New order")}
                                        className="flex flex-1 items-center justify-center"
                                    >
                                        <span className="pressable sheen flex size-11 items-center justify-center rounded-full bg-accent text-accent-fg">
                                            <item.icon
                                                className="size-6"
                                                strokeWidth={2.5}
                                            />
                                        </span>
                                    </Link>
                                ) : (
                                    <Link
                                        href={item.href}
                                        prefetch={["mount", "hover"]}
                                        aria-current={
                                            (item.activeOnPhone ?? item.active)
                                                ? "page"
                                                : undefined
                                        }
                                        className={cn(
                                            // The whole tab (icon and label) sits on a soft pill when active; no animation, tab switches must feel instant.
                                            "my-1.5 flex min-w-0 flex-1 flex-col min-[360px]:mx-0.5 items-center justify-center gap-0.5 rounded-[20px] text-[clamp(9.5px,2.7vw,11px)] font-medium tracking-[-0.02em] min-[400px]:tracking-[0.01em]",
                                            (item.activeOnPhone ?? item.active)
                                                ? "bg-accent-soft font-semibold text-accent"
                                                : "text-fg-3",
                                        )}
                                    >
                                        <span className="flex h-7 w-12 items-center justify-center">
                                            <item.icon
                                                className="size-5.5"
                                                strokeWidth={
                                                    (item.activeOnPhone ??
                                                    item.active)
                                                        ? 2.2
                                                        : 1.8
                                                }
                                            />
                                        </span>
                                        <span className="max-w-full truncate">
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
