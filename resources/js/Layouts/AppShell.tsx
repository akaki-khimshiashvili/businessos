import { DailyGreeting } from "@/Components/clinic/DailyGreeting";
import { Link, usePage } from "@inertiajs/react";
import { setMoneyCurrency } from "@/lib/money";
import {
    BookOpen,
    Bot,
    CalendarClock,
    CalendarDays,
    History,
    ClipboardList,
    Ellipsis,
    Globe,
    House,
    LifeBuoy,
    Megaphone,
    MessagesSquare,
    Package,
    Plus,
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
import type { GlossTone } from "@/Components/ui/Glass";
import { cn } from "@/lib/cn";
import { useT } from "@/lib/i18n";
import { useServiceIcon } from "@/lib/shop";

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

/** Sidebar sections, in order. A page not listed here sits in the last one. */
const NAV_GROUPS = ["work", "chats", "manage", "support"] as const;
type NavGroup = (typeof NAV_GROUPS)[number];

const NAV_GROUP_OF: Record<string, NavGroup> = {
    home: "work",
    calendar: "work",
    orders: "work",
    products: "work",
    customers: "work",
    patients: "work",
    inbox: "chats",
    "booking-chats": "chats",
    knowledge: "chats",
    ai: "chats",
    services: "manage",
    doctors: "manage",
    schedule: "manage",
    website: "manage",
    marketing: "manage",
    money: "manage",
    "my-money": "manage",
    posts: "manage",
    team: "manage",
};

function useNavItems(): NavItem[] {
    const t = useT();
    const { can, openChats, shop } = usePage().props;
    const is = (...names: string[]) =>
        names.some((name) => route().current(name));

    // The booking engine: a clinic or an appointments business (their words come through t()).
    const isClinic = shop?.businessType === "clinic" || shop?.businessType === "appointments";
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
        // A doctor's own home: the greeting and today's visits (the owner and operators start at the calendar).
        {
            key: "home",
            label: t("Home"),
            href: route("home"),
            icon: House,
            active: is("home"),
            tone: "blue",
        },
        {
            key: "calendar",
            label: t("Calendar"),
            href: route("calendar.index"),
            icon: CalendarDays,
            active: is("calendar.*"),
            tone: "blue",
        },
        // Everyone who wrote and what they answered about the AI. Only a clinic asks.
        ...(shop?.businessType === "clinic"
            ? [
                  {
                      key: "patients",
                      label: t("Patients"),
                      href: route("patients.index"),
                      icon: Users,
                      active: is("patients.*"),
                      desktopOnly: true,
                      tone: "steel" as const,
                  },
              ]
            : []),
        { ...shared("inbox"), desktopOnly: false },
        // The chats visits were booked in, kept until after each visit.
        {
            key: "booking-chats",
            label: t("Booking chats"),
            href: route("booking-chats.index"),
            icon: History,
            active: is("booking-chats.*"),
            desktopOnly: true,
            tone: "teal",
        },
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
            icon: useServiceIcon(),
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
            label: t("Profile"),
            href: route("my-schedule"),
            icon: CalendarClock,
            active: is("my-schedule"),
            // A doctor's own profile is a main tab on the phone too; for an owner who treats it stays under More.
            desktopOnly: !isDoctor,
            tone: "teal",
        },
        // The whole business for who may see it; a doctor's own numbers for a doctor (on phones under More).
        isDoctor
            ? { ...shared("money"), key: "my-money", label: t("My finances"), href: route("money.mine") }
            : shared("money"),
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
                "money.*",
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
        home: isClinic ? isDoctor : isOwner,
        orders: can.orders,
        // A doctor books their own visits when the owner lets them (Team → their switches).
        new: isClinic ? !isDoctor || can.own_visits : can.orders,
        services: !isDoctor,
        // Reception reads the doctors page (changing it is the owner's, or reception's with "Doctors and services").
        doctors: isClinic ? !isDoctor : can.manageShop,
        // A doctor with a login (or an owner who treats too) has a calendar of their own to set.
        schedule: isDoctor || shop?.doctorId != null,
        knowledge: !isDoctor,
        website: can.manageShop,
        team: can.manageTeam,
        inbox: can.chats,
        "booking-chats": can.chats,
        patients: can.chats,
        customers: can.customers,
        ai: can.manageShop,
        money: can.viewFinancials,
        "my-money": can.own_money,
        posts: can.posts,
    };

    return items.filter((item) => allowed[item.key] ?? true);
}

/**
 * App frame: bottom tab bar on phones, sidebar on desktop. Tab switches are not animated —
 * they happen dozens of times a day and must feel instant.
 */
export default function AppShell({ children }: { children: ReactNode }) {
    const items = useNavItems();
    const { props, component } = usePage();
    const { shop, auth, assistant } = props;
    // Before the page renders: every formatMoney() on it shows the shop's currency.
    setMoneyCurrency(shop?.currency);
    const t = useT();
    const groupLabels: Record<NavGroup, string> = {
        work: t("Daily work"),
        chats: t("Chats and AI"),
        manage: t("Manage"),
        support: t("Help and settings"),
    };
    const sidebarSections = NAV_GROUPS.map((group) => ({
        group,
        items: items.filter(
            (item) => !item.primary && (NAV_GROUP_OF[item.key] ?? "support") === group,
        ),
    })).filter((section) => section.items.length > 0);
    useLiveNotifications();
    useChatSounds();

    return (
        <div className="app-frame min-h-dvh lg:flex lg:bg-frame">
            <DailyGreeting />
            {/* Desktop sidebar: a plain column on the frame. Shop card, the main action, then the sections. */}
            <aside className="sticky top-0 z-30 hidden h-dvh w-64 shrink-0 flex-col gap-3 px-3 py-4 lg:flex">
                <div className="flex items-center gap-2.5 px-2 pb-1">
                    <LogoMark className="size-9 shrink-0" />
                    <div className="min-w-0 flex-1">
                        <p className="text-caption text-fg-3">
                            {shop?.role === "owner"
                                ? t("Owner")
                                : shop?.role === "doctor"
                                  ? t("Doctor")
                                  : shop?.businessType === "clinic" || shop?.businessType === "appointments"
                                    ? t("Operator")
                                    : t("Staff")}
                        </p>
                        <p className="truncate text-callout font-semibold text-fg">
                            {shop?.name}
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
                            // Quiet on purpose: the page itself carries the one solid button.
                            className="pressable flex h-10 shrink-0 items-center justify-center gap-2 rounded-lg bg-surface text-callout font-medium text-fg shadow-card hover:shadow-raised"
                        >
                            <item.icon className="size-4 text-fg-3" strokeWidth={2.2} />
                            {item.actionLabel}
                        </Link>
                    ))}
                <nav
                    className="scroll-area -mx-1 flex min-h-0 flex-1 flex-col gap-5 overflow-y-auto px-1 pt-2"
                    aria-label={t("Main")}
                >
                    {sidebarSections.map((section) => (
                        <div key={section.group} className="flex flex-col gap-0.5">
                            <p className="px-2.5 pb-1.5 text-caption text-fg-3">
                                {groupLabels[section.group]}
                            </p>
                            {section.items.map((item) => (
                                <Link
                                    key={item.key}
                                    href={item.href}
                                    prefetch={["mount", "hover", "click"]}
                                    aria-current={item.active ? "page" : undefined}
                                    className={cn(
                                        "group flex h-9 shrink-0 items-center gap-2.5 rounded-lg px-2.5 text-callout transition-colors duration-150",
                                        item.active
                                            ? "bg-fg/7 font-medium text-fg"
                                            : "text-fg-2 hover:bg-fg/4 hover:text-fg",
                                    )}
                                >
                                    <item.icon
                                        className={cn("size-4.5 shrink-0 transition-colors duration-150", item.active ? "text-fg" : "text-fg-3 group-hover:text-fg")}
                                        strokeWidth={1.7}
                                        aria-hidden="true"
                                    />
                                    <span className="min-w-0 flex-1 truncate">
                                        {item.label}
                                    </span>
                                    <ChatCountBadge
                                        count={item.badge ?? 0}
                                        className="shrink-0"
                                    />
                                </Link>
                            ))}
                        </div>
                    ))}
                </nav>
                <div className="flex items-center gap-2 border-t border-line pt-3">
                    <NotificationBell />
                    <span className="min-w-0 flex-1 truncate text-footnote text-fg-3">
                        {auth.user?.email}
                    </span>
                </div>
            </aside>

            <main className="min-w-0 flex-1 pb-[calc(var(--tabbar-height)+var(--safe-bottom)+2.75rem)] lg:py-3 lg:pr-3 lg:pb-3">
                <div className="min-h-dvh lg:min-h-[calc(100dvh-1.5rem)] lg:rounded-2xl lg:border lg:border-line lg:bg-canvas lg:shadow-[0_1px_2px_rgb(16_20_28/0.03)]">
                    <div className="mx-auto w-full max-w-7xl px-4 pb-14 sm:px-6 lg:px-10">
                        {/* A short fade-and-rise when the page changes (not when the same page reloads its data). */}
                        <div key={component} className="page-enter">
                            {children}
                        </div>
                    </div>
                </div>
            </main>

            {/* Stays mounted between pages, so the chat stays open while moving around. No button on an open buyer chat: it would sit on the reply field. */}
            {assistant && auth.user && shop && <Assistant key={`${auth.user.id}:${shop.id}`} hideButton={route().current("inbox.show")} />}

            {/* Phone dock: a floating translucent pill inset from the screen edges; content scrolls underneath. */}
            <nav
                aria-label={t("Main")}
                className="material fixed inset-x-1.5 bottom-[max(0.75rem,var(--safe-bottom))] z-40 mx-auto max-w-lg rounded-xl px-0.5 min-[380px]:inset-x-3 min-[380px]:px-1 shadow-[inset_0_1px_0_var(--material-edge),0_0_0_1px_var(--line),0_14px_32px_-14px_rgb(0_0_0/0.3)] lg:hidden"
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
                                        <span className="pressable flex size-11 items-center justify-center rounded-full bg-primary text-primary-fg">
                                            <item.icon
                                                className="size-6"
                                                strokeWidth={2.5}
                                            />
                                        </span>
                                    </Link>
                                ) : (
                                    <Link
                                        href={item.href}
                                        prefetch={["mount", "hover", "click"]}
                                        aria-current={
                                            (item.activeOnPhone ?? item.active)
                                                ? "page"
                                                : undefined
                                        }
                                        className={cn(
                                            // The whole tab (icon and label) sits on a soft pill when active; no animation, tab switches must feel instant.
                                            "my-1.5 flex min-w-0 flex-1 flex-col min-[360px]:mx-0.5 items-center justify-center gap-0.5 rounded-xl text-[clamp(9.5px,2.7vw,11px)] font-medium tracking-[-0.02em] min-[400px]:tracking-[0.01em]",
                                            (item.activeOnPhone ?? item.active)
                                                ? "bg-fg/7 font-semibold text-fg"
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
