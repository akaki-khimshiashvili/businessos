import { Link, usePage } from "@inertiajs/react";
import { setMoneyCurrency } from "@/lib/money";
import {
    BookOpen,
    Bot,
    CalendarClock,
    CalendarDays,
    ClipboardList,
    Ellipsis,
    Globe,
    House,
    LifeBuoy,
    Megaphone,
    MessagesSquare,
    Package,
    Plus,
    Stethoscope,
    UserRound,
    Users,
    Wallet,
    type LucideIcon,
} from "lucide-react";
import type { ReactNode } from "react";
import { Assistant } from "@/Components/help/Assistant";
import { ChatCountBadge } from "@/Components/inbox/ChatsShortcut";
import { LogoMark } from "@/Components/Logo";
import { sectionRoutes } from "@/Components/SectionTabs";
import { NotificationBell } from "@/Components/notifications/NotificationBell";
import { useChatSounds } from "@/Components/notifications/useChatSounds";
import { useLiveNotifications } from "@/Components/notifications/useLiveNotifications";
import { GlossIcon, type GlossTone } from "@/Components/ui/Glass";
import { TrialBanner } from "@/Components/plan/TrialBanner";
import { cn } from "@/lib/cn";
import { useT } from "@/lib/i18n";

interface NavItem {
    key: string;
    label: string;
    /** A shorter name for the phone tab bar, where a fifth of the screen cannot fit the full one. */
    tabLabel?: string;
    href: string;
    icon: LucideIcon;
    active: boolean;
    /** Phone tab bar only: pages that live under this tab there but have their own sidebar item on desktop. */
    activeOnPhone?: boolean;
    primary?: boolean;
    /** The primary button's full name. */
    actionLabel?: string;
    /** Sidebar only; on phones it lives under More so the tab bar keeps five items. */
    desktopOnly?: boolean;
    /** Gloss color of the sidebar icon tile. */
    tone?: GlossTone;
    /** Count shown at the end of the sidebar item (open chats). */
    badge?: number;
}

function useNavItems(): NavItem[] {
    const t = useT();
    const { can, openChats, shop } = usePage().props;
    const is = (...names: string[]) =>
        names.some((name) => route().current(name));

    const isClinic = shop?.businessType === "clinic";
    const isResponder = shop?.businessType === "responder";

    const isOwner = shop?.role === "owner";

    const shopItems: NavItem[] = [
        // The owner's first screen. On phones it takes the Customers tab, which then lives under More.
        {
            key: "home",
            label: t("Home"),
            href: route("home"),
            icon: House,
            active: is("home"),
            tone: "slate",
        },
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
        // In the middle of the phone tab bar; on desktop it is the button above the list.
        {
            key: "new",
            label: t("New"),
            actionLabel: t("New order"),
            href: route("orders.create"),
            icon: Plus,
            active: is("orders.create"),
            primary: true,
        },
        {
            key: "customers",
            label: t("Customers"),
            // "მომხმარებლები" was cut to "მომხმარებ…" on every phone width.
            tabLabel: t("Buyers"),
            href: route("customers.index"),
            icon: Users,
            active: is("customers.*"),
            desktopOnly: isOwner,
            tone: "teal",
        },
        {
            key: "marketing",
            label: t("Marketing"),
            href: route("marketing"),
            icon: Megaphone,
            active: is(...sectionRoutes("marketing")),
            desktopOnly: true,
            tone: "rose",
        },
        {
            key: "money",
            label: t("Money"),
            href: route("money.index"),
            icon: Wallet,
            active: is("money.*"),
            desktopOnly: true,
            tone: "green",
        },
        {
            key: "ai",
            label: t("AI assistant"),
            href: route("settings.ai"),
            icon: Bot,
            active: is("settings.ai", "settings.ai.*"),
            desktopOnly: true,
            tone: "steel",
        },
        {
            key: "help",
            label: t("Help"),
            href: route("help.index"),
            icon: LifeBuoy,
            active: is("help.*", "guide", "support.*"),
            desktopOnly: true,
            tone: "blue",
        },
        {
            key: "more",
            label: t("More"),
            href: route("more"),
            icon: Ellipsis,
            active: is("more", "team.*", "settings.*", "account") && !is("settings.ai", "settings.ai.*"),
            activeOnPhone: is(
                "more",
                ...(isOwner ? ["customers.*"] : []),
                "inbox.*",
                ...sectionRoutes("marketing"),
                "money.*",
                "team.*",
                "settings.*",
                "account",
                "help.*",
                "guide",
                "support.*",
            ),
            tone: "slate",
        },
    ];

    const shared = (key: string) => shopItems.find((item) => item.key === key)!;

    const isDoctor = shop?.role === "doctor";

    // A clinic: its calendar first. On phones: Calendar, Chats, + (a new appointment), Services, More.
    const clinicItems: NavItem[] = [
        {
            key: "calendar",
            label: t("Calendar"),
            href: route("calendar.index"),
            icon: CalendarDays,
            active: is("calendar.*"),
            tone: "blue",
        },
        { ...shared("inbox"), desktopOnly: false },
        {
            key: "new",
            label: t("New"),
            actionLabel: t("New appointment"),
            href: route("calendar.index", { new: 1 }),
            icon: Plus,
            active: false,
            primary: true,
        },
        {
            key: "services",
            label: t("Services"),
            href: route("services.index"),
            icon: Stethoscope,
            active: is("services.*"),
            tone: "amber",
        },
        {
            key: "doctors",
            label: t("Doctors"),
            href: route("doctors.index"),
            icon: UserRound,
            active: is("doctors.*"),
            desktopOnly: true,
            tone: "teal",
        },
        {
            key: "website",
            label: t("Website"),
            href: route("clinic-website.index"),
            icon: Globe,
            active: is("clinic-website.*"),
            desktopOnly: true,
            tone: "blue",
        },
        {
            key: "schedule",
            label: t("My schedule"),
            href: route("my-schedule"),
            icon: CalendarClock,
            active: is("my-schedule"),
            desktopOnly: true,
            tone: "teal",
        },
        {
            key: "knowledge",
            label: t("AI knowledge"),
            href: route("knowledge.index"),
            icon: BookOpen,
            active: is("knowledge.*"),
            desktopOnly: true,
            tone: "green",
        },
        shared("ai"),
        {
            key: "team",
            label: t("Team"),
            href: route("team.index"),
            icon: Users,
            active: is("team.*"),
            desktopOnly: true,
            tone: "rose",
        },
        shared("help"),
        {
            ...shared("more"),
            active: is("more", "settings.*", "account", "booking.*") && !is("settings.ai", "settings.ai.*"),
            activeOnPhone: is(
                "more",
                "team.*",
                "settings.*",
                "account",
                "booking.*",
                "doctors.*",
                "clinic-website.*",
                "knowledge.*",
                "help.*",
                "guide",
                "support.*",
            ),
        },
    ];

    // An AI responder: chats, the people who wrote and what the AI knows (its services and prices are written there). On phones: Chats, Customers, Knowledge, More.
    const responderItems: NavItem[] = [
        { ...shared("inbox"), desktopOnly: false },
        { ...shared("customers"), tabLabel: t("Clients"), desktopOnly: false },
        {
            key: "knowledge",
            label: t("What the AI knows"),
            tabLabel: t("Knowledge"),
            href: route("knowledge.index"),
            icon: BookOpen,
            active: is("knowledge.*"),
            tone: "green",
        },
        {
            key: "posts",
            label: t("Posts"),
            href: route("posts.index"),
            icon: Megaphone,
            active: is("posts.*"),
            desktopOnly: true,
            tone: "rose",
        },
        shared("ai"),
        {
            key: "team",
            label: t("Team"),
            href: route("team.index"),
            icon: Users,
            active: is("team.*"),
            desktopOnly: true,
            tone: "rose",
        },
        shared("help"),
        {
            ...shared("more"),
            active: is("more", "settings.*", "account") && !is("settings.ai", "settings.ai.*"),
            activeOnPhone: is(
                "more",
                "posts.*",
                "team.*",
                "settings.*",
                "account",
                "help.*",
                "guide",
                "support.*",
            ),
        },
    ];

    // With Home in the owner's tab bar, New moves ahead of Products so the round button stays in the middle.
    const ownerItems = shopItems.filter((item) => item.key !== "new");
    ownerItems.splice(ownerItems.findIndex((item) => item.key === "products"), 0, shared("new"));

    const items = isResponder ? responderItems : isClinic ? clinicItems : isOwner ? ownerItems : shopItems;

    // Staff see only the sections the owner switched on for them (Team → their access).
    const allowed: Record<string, boolean> = {
        home: isOwner,
        orders: can.orders,
        new: isClinic ? !isDoctor : can.orders,
        services: !isDoctor,
        // Reception reads the doctors page (changing it is the owner's, or reception's with "Doctors and services").
        doctors: isClinic ? !isDoctor : can.manageShop,
        // A doctor with a login (or an owner who treats too) has a calendar of their own to set.
        schedule: isDoctor || shop?.doctorId != null,
        knowledge: !isDoctor,
        website: can.manageShop,
        team: can.manageTeam,
        inbox: can.chats,
        customers: can.customers,
        ai: can.manageShop,
        money: can.viewFinancials,
        posts: can.posts,
    };

    return items.filter((item) => allowed[item.key] ?? true);
}

/** Sidebar text: hidden on the rail, fades in a beat after the rail starts widening, leaves at once. */
const reveal =
    "opacity-0 -translate-x-1 transition-[opacity,translate] duration-150 ease-out group-hover/rail:translate-x-0 group-hover/rail:opacity-100 group-hover/rail:delay-150 group-hover/rail:duration-300 group-has-focus-visible/rail:translate-x-0 group-has-focus-visible/rail:opacity-100 motion-reduce:transition-none";

/** The rail-only counterpart of `reveal`: shown while collapsed, gone once the labels are back. */
const conceal =
    "transition-opacity duration-150 group-hover/rail:opacity-0 group-has-focus-visible/rail:opacity-0 motion-reduce:transition-none";

/**
 * App frame: bottom tab bar on phones, sidebar on desktop. Tab switches are not animated —
 * they happen dozens of times a day and must feel instant.
 */
export default function AppShell({ children }: { children: ReactNode }) {
    const items = useNavItems();
    const { shop, auth, assistant } = usePage().props;
    // Before the page renders: every formatMoney() on it shows the shop's currency.
    setMoneyCurrency(shop?.currency);
    const t = useT();
    useLiveNotifications();
    useChatSounds();

    return (
        <div className="min-h-dvh lg:flex">
            {/*
             * Desktop sidebar: a slim glass rail of icons that widens over the page on hover
             * (or keyboard focus). The content inside keeps its full width and is only clipped,
             * so nothing reflows while the rail grows; labels fade in just behind the edge.
             */}
            <aside className="sticky top-0 z-30 hidden h-dvh w-23 shrink-0 lg:block">
                <div className="glass scroll-area group/rail absolute inset-y-5 left-5 flex w-18 flex-col overflow-x-hidden overflow-y-auto rounded-xl p-3 transition-[width] duration-300 ease-[cubic-bezier(0.32,0.72,0,1)] hover:w-71 hover:delay-75 has-focus-visible:w-71 motion-reduce:transition-none">
                    <div className="flex w-full flex-1 flex-col gap-4">
                        <div className="glass-well flex items-center gap-3 overflow-hidden rounded-xl p-1.5">
                            <LogoMark className="size-9 shrink-0" />
                            <div className={cn("w-47 shrink-0", reveal)}>
                                <p className="truncate text-callout font-semibold text-fg">
                                    {shop?.name}
                                </p>
                                <p className="text-footnote text-fg-3">
                                    {shop?.role === "owner"
                                        ? t("Owner")
                                        : shop?.role === "doctor"
                                          ? t("Doctor")
                                          : t("Staff")}
                                </p>
                            </div>
                        </div>
                        {items
                            .filter((item) => item.primary)
                            .map((item) => (
                                <Link
                                    key={item.key}
                                    href={item.href}
                                    prefetch="hover"
                                    aria-label={item.actionLabel}
                                    className="pressable sheen flex h-12 shrink-0 items-center gap-2 overflow-hidden rounded-xl bg-accent pl-3.5 text-callout font-semibold text-accent-fg hover:bg-accent-hover"
                                >
                                    <item.icon
                                        className="size-5 shrink-0"
                                        strokeWidth={2.4}
                                    />
                                    <span
                                        className={cn(
                                            "whitespace-nowrap",
                                            reveal,
                                        )}
                                    >
                                        {item.actionLabel}
                                    </span>
                                </Link>
                            ))}
                        <nav
                            className="flex flex-col gap-1.5"
                            aria-label={t("Main")}
                        >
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
                                            "group flex h-11 items-center gap-3 overflow-hidden rounded-xl px-2.5 text-callout transition-[background-color,color,box-shadow] duration-150",
                                            item.active
                                                ? "bg-surface/85 font-semibold text-fg shadow-[0_1px_2px_rgb(0_0_0/0.05),inset_0_0_0_1px_var(--glass-well-edge)] dark:bg-white/7"
                                                : "font-medium text-fg-2 hover:bg-fg/4.5 hover:text-fg",
                                        )}
                                    >
                                        <span className="relative shrink-0">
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
                                            {/* Collapsed: the count rides on the icon's corner. */}
                                            <ChatCountBadge
                                                count={item.badge ?? 0}
                                                className={cn(
                                                    "absolute -top-1.5 -right-2 shadow-[0_0_0_2px_var(--surface)]",
                                                    conceal,
                                                )}
                                            />
                                        </span>
                                        <span
                                            className={cn(
                                                "whitespace-nowrap",
                                                reveal,
                                            )}
                                        >
                                            {item.label}
                                        </span>
                                        <ChatCountBadge
                                            count={item.badge ?? 0}
                                            className={cn(
                                                "ml-auto shrink-0",
                                                reveal,
                                            )}
                                        />
                                    </Link>
                                ))}
                        </nav>
                        <div className="mt-auto flex items-center gap-2 overflow-hidden pl-1">
                            <NotificationBell />
                            <span
                                className={cn(
                                    "w-47 shrink-0 truncate text-footnote text-fg-3",
                                    reveal,
                                )}
                            >
                                {auth.user?.email}
                            </span>
                        </div>
                    </div>
                </div>
            </aside>

            <main className="min-w-0 flex-1 pb-[calc(var(--tabbar-height)+var(--safe-bottom)+2.75rem)] lg:pb-14">
                {/* The trial banner follows a narrow page, so both end on the same edge. */}
                <div className="mx-auto w-full max-w-7xl px-4 sm:px-6 lg:px-10 [&:has([data-narrow])>[data-banner]]:max-w-3xl">
                    <TrialBanner />
                    {children}
                </div>
            </main>

            {/* Stays mounted between pages, so the chat stays open while moving around. No button on an open buyer chat: it would sit on the reply field. */}
            {assistant && auth.user && shop && <Assistant key={`${auth.user.id}:${shop.id}`} hideButton={route().current("inbox.show")} />}

            {/* Phone dock: a floating translucent pill inset from the screen edges; content scrolls underneath. */}
            <nav
                aria-label={t("Main")}
                className="material fixed inset-x-1.5 bottom-[max(0.75rem,var(--safe-bottom))] z-40 mx-auto max-w-lg rounded-xl px-0.5 min-[380px]:inset-x-3 min-[380px]:px-1 shadow-[inset_0_1px_0_var(--material-edge),0_0_0_1px_var(--line),0_18px_40px_-12px_rgb(0_0_0/0.35)] lg:hidden"
            >
                <ul className="flex h-(--tabbar-height) items-stretch">
                    {items
                        .filter((item) => !item.desktopOnly)
                        .map((item) => (
                            <li
                                key={item.key}
                                className={cn(
                                    "flex min-w-0",
                                    item.primary
                                        ? "w-11.5 shrink-0 min-[360px]:w-14 min-[400px]:w-16"
                                        : "flex-1",
                                )}
                            >
                                {item.primary ? (
                                    <Link
                                        href={item.href}
                                        prefetch="hover"
                                        aria-label={item.actionLabel}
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
                                            "my-1.5 flex min-w-0 flex-1 flex-col min-[360px]:mx-0.5 items-center justify-center gap-0.5 rounded-xl text-[clamp(9.5px,2.7vw,11px)] font-medium tracking-[-0.02em] min-[400px]:tracking-[0.01em]",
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
                                            {item.tabLabel ?? item.label}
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
