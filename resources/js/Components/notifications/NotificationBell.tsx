import { Link, router, usePage } from "@inertiajs/react";
import {
    Bell,
    BellOff,
    CalendarClock,
    CheckCheck,
    CreditCard,
    LifeBuoy,
    Hand,
    PackageCheck,
    PackageMinus,
    PackageX,
    Sparkles,
    Sun,
    Volume2,
    VolumeX,
    type LucideIcon,
} from "lucide-react";
import {
    useEffect,
    useMemo,
    useState,
    type CSSProperties,
    type ReactNode,
} from "react";
import { intentMeta } from "@/Components/inbox/shared";
import { AlertSettings } from "@/Components/notifications/AlertSettings";
import { useAlertPrefs } from "@/Components/notifications/useChatSounds";
import { GLOSS, type GlossTone } from "@/Components/ui/Glass";
import { Sheet } from "@/Components/ui/Sheet";
import { cn } from "@/lib/cn";
import { useLocale, useT } from "@/lib/i18n";
import { formatMoney } from "@/lib/money";
import type { NotificationItem, NotificationKind } from "@/types/global";

type Filter = "all" | NotificationKind;

/** Icon and color for an entry: chats use their topic's, so a price question looks the same here as on its card. */
function lookOf(item: NotificationItem): { icon: LucideIcon; tone: GlossTone } {
    if (item.kind === "chat") {
        const meta = intentMeta(item.intent ?? "info");

        return { icon: meta.icon, tone: meta.tone };
    }

    // The AI assistant passed a chat to the team.
    if (item.kind === "handoff") {
        return { icon: Hand, tone: "rose" };
    }

    // The shop's monthly AI chats are running out or used up.
    if (item.kind === "assistant") {
        return { icon: Sparkles, tone: "amber" };
    }

    // BusinessOS answered a request the shop sent.
    if (item.kind === "support") {
        return { icon: LifeBuoy, tone: "blue" };
    }

    // The plan's payment did not go through.
    if (item.kind === "billing") {
        return { icon: CreditCard, tone: "rose" };
    }

    // The free trial ends soon, or ended.
    if (item.kind === "trial") {
        return { icon: CreditCard, tone: "amber" };
    }

    // A sold-out size is back and buyers asked for it.
    if (item.kind === "restock") {
        return { icon: PackageCheck, tone: "green" };
    }

    // The owner's morning summary.
    if (item.kind === "summary") {
        return { icon: Sun, tone: "amber" };
    }

    if (item.kind === "stock") {
        return item.level === "out"
            ? { icon: PackageX, tone: "rose" }
            : { icon: PackageMinus, tone: "amber" };
    }

    return { icon: CalendarClock, tone: "green" };
}

/** Handoffs from the AI assistant are chats too; "back in stock" is stock news. */
function inFilter(item: NotificationItem, filter: Filter): boolean {
    return item.kind === filter || (filter === "chat" && item.kind === "handoff") || (filter === "stock" && item.kind === "restock");
}

/** "now", "5 min ago", "yesterday", in the reader's language. Re-rendered every minute while the panel is open. */
function useRelativeTime() {
    const locale = useLocale();
    const [now, setNow] = useState(() => Date.now());

    useEffect(() => {
        const timer = window.setInterval(() => setNow(Date.now()), 60_000);

        return () => window.clearInterval(timer);
    }, []);

    return useMemo(() => {
        const format = new Intl.RelativeTimeFormat(locale, {
            numeric: "auto",
            style: "short",
        });

        return (iso: string) => {
            const seconds = Math.round((new Date(iso).getTime() - now) / 1000);
            const abs = Math.abs(seconds);

            if (abs < 45) {
                return format.format(0, "second");
            }

            if (abs < 3600) {
                return format.format(Math.round(seconds / 60), "minute");
            }

            if (abs < 86_400) {
                return format.format(Math.round(seconds / 3600), "hour");
            }

            return format.format(Math.round(seconds / 86_400), "day");
        };
    }, [locale, now]);
}

/**
 * The bell: a count of what is new, and a panel of everything that happened in the shop —
 * chats that came in, items running out, payments due. It updates live over Reverb.
 */
export function NotificationBell({ className }: { className?: string }) {
    const t = useT();
    const { notifications } = usePage().props;
    const [open, setOpen] = useState(false);

    if (!notifications) {
        return null;
    }

    const unread = notifications.unread;

    return (
        <>
            <button
                type="button"
                onClick={() => setOpen(true)}
                aria-label={
                    unread > 0
                        ? t("Notifications, :count new", { count: unread })
                        : t("Notifications")
                }
                className={cn(
                    "pressable relative flex size-10 shrink-0 items-center justify-center rounded-full text-fg-2 hover:bg-fg/5 hover:text-fg",
                    className,
                )}
            >
                <Bell
                    className="size-5.5"
                    strokeWidth={unread > 0 ? 2.1 : 1.8}
                    aria-hidden="true"
                />
                {unread > 0 && (
                    <span
                        key={unread}
                        className="absolute top-1 right-0.5 flex h-4.5 min-w-4.5 items-center justify-center rounded-full bg-danger px-1 text-[0.6875rem] leading-none font-bold text-white tabular-nums shadow-[0_0_0_2px_var(--surface)] transition-transform duration-200 ease-out starting:scale-75 motion-reduce:starting:scale-100"
                    >
                        {unread > 99 ? "99+" : unread}
                    </span>
                )}
            </button>

            <Sheet
                open={open}
                onOpenChange={setOpen}
                title={t("Notifications")}
            >
                <NotificationPanel
                    items={notifications.items}
                    unread={unread}
                    onNavigate={() => setOpen(false)}
                />
            </Sheet>
        </>
    );
}

function NotificationPanel({
    items,
    unread,
    onNavigate,
}: {
    items: NotificationItem[];
    unread: number;
    onNavigate: () => void;
}) {
    const t = useT();
    const { can } = usePage().props;
    const [filter, setFilter] = useState<Filter>("all");
    const [marking, setMarking] = useState(false);
    const [settingsOpen, setSettingsOpen] = useState(false);
    const timeAgo = useRelativeTime();
    const prefs = useAlertPrefs();

    const filters: { value: Filter; label: string }[] = [
        { value: "all", label: t("All") },
        { value: "chat", label: t("Chats") },
        { value: "stock", label: t("Stock") },
        ...(can.viewFinancials
            ? [{ value: "expense" as const, label: t("Payments") }]
            : []),
    ];

    const shown =
        filter === "all" ? items : items.filter((item) => inFilter(item, filter));
    const fresh = shown.filter((item) => !item.read);
    const earlier = shown.filter((item) => item.read);
    const unreadOf = (value: Filter) =>
        items.filter(
            (item) => !item.read && (value === "all" || inFilter(item, value)),
        ).length;

    const markAllRead = () => {
        setMarking(true);
        router.post(
            route("notifications.read-all"),
            {},
            {
                preserveScroll: true,
                preserveState: true,
                only: ["notifications"],
                onFinish: () => setMarking(false),
            },
        );
    };

    if (settingsOpen) {
        return (
            <div className="-mx-5 flex h-[min(36rem,calc(92dvh-7.5rem-var(--safe-bottom,0px)))] flex-col scroll-area overflow-y-auto px-5 pb-2">
                <AlertSettings onBack={() => setSettingsOpen(false)} />
            </div>
        );
    }

    const AlertsIcon = prefs.sound ? Volume2 : VolumeX;

    return (
        <div className="flex h-[min(36rem,calc(92dvh-7.5rem-var(--safe-bottom,0px)))] flex-col gap-3">
            <div className="flex shrink-0 items-start gap-2">
                <div
                    role="group"
                    aria-label={t("Show")}
                    className="flex min-w-0 flex-1 flex-wrap gap-1.5"
                >
                    {filters.map((entry) => {
                        const active = filter === entry.value;
                        const count = unreadOf(entry.value);

                        return (
                            <button
                                key={entry.value}
                                type="button"
                                onClick={() => setFilter(entry.value)}
                                aria-pressed={active}
                                className={cn(
                                    "pressable inline-flex h-8 shrink-0 items-center gap-1.5 rounded-full px-3 text-footnote font-semibold ring-1 transition-[background-color,color,box-shadow] duration-150 ring-inset",
                                    active
                                        ? "bg-fg text-canvas ring-transparent"
                                        : "text-fg-2 ring-separator hover:bg-fg/4.5 hover:text-fg",
                                )}
                            >
                                {entry.label}
                                {count > 0 && (
                                    <span
                                        className={cn(
                                            "tabular-nums",
                                            active
                                                ? "opacity-80"
                                                : "text-accent",
                                        )}
                                    >
                                        {count}
                                    </span>
                                )}
                            </button>
                        );
                    })}
                </div>
                <button
                    type="button"
                    onClick={() => setSettingsOpen(true)}
                    aria-label={t("Sounds and alerts")}
                    title={t("Sounds and alerts")}
                    className="pressable flex size-8 shrink-0 items-center justify-center rounded-full text-fg-2 ring-1 ring-separator ring-inset hover:bg-fg/4.5 hover:text-fg"
                >
                    <AlertsIcon className="size-4.5" aria-hidden="true" />
                </button>
            </div>

            <div className="-mx-5 flex min-h-0 flex-1 flex-col gap-4 scroll-area overflow-y-auto px-5 pb-2">
                {shown.length === 0 ? (
                    <div className="my-auto flex flex-col items-center gap-2 px-6 py-10 text-center">
                        <span className="flex size-12 items-center justify-center rounded-xl bg-surface-2 text-fg-3">
                            <BellOff className="size-6" aria-hidden="true" />
                        </span>
                        <p className="text-headline text-fg">
                            {t("Nothing here yet")}
                        </p>
                        <p className="max-w-64 text-footnote text-fg-2">
                            {t(
                                "New chats, items running out and payments due will show up here as they happen.",
                            )}
                        </p>
                    </div>
                ) : (
                    <>
                        {fresh.length > 0 && (
                            <Section
                                title={t("New")}
                                items={fresh}
                                timeAgo={timeAgo}
                                onNavigate={onNavigate}
                                action={
                                    unread > 0 && (
                                        <button
                                            type="button"
                                            onClick={markAllRead}
                                            disabled={marking}
                                            className="pressable -my-1 inline-flex h-7 shrink-0 items-center gap-1.5 rounded-full px-2.5 text-footnote font-semibold text-accent hover:bg-accent-soft disabled:opacity-60"
                                        >
                                            <CheckCheck
                                                className="size-4"
                                                aria-hidden="true"
                                            />
                                            {t("Mark all as read")}
                                        </button>
                                    )
                                }
                            />
                        )}
                        {earlier.length > 0 && (
                            <Section
                                title={t("Earlier")}
                                items={earlier}
                                timeAgo={timeAgo}
                                onNavigate={onNavigate}
                            />
                        )}
                    </>
                )}
            </div>
        </div>
    );
}

function Section({
    title,
    items,
    timeAgo,
    onNavigate,
    action,
}: {
    title: string;
    items: NotificationItem[];
    timeAgo: (iso: string) => string;
    onNavigate: () => void;
    action?: ReactNode;
}) {
    return (
        <section className="flex flex-col gap-1">
            <div className="flex items-center justify-between gap-3 px-1 pb-1">
                <h3 className="text-footnote font-semibold text-fg-2">
                    {title}
                </h3>
                {action}
            </div>
            <ul className="-mx-2 flex flex-col">
                {items.map((item) => (
                    <li key={item.id} className="enter-fade">
                        <Entry
                            item={item}
                            timeAgo={timeAgo}
                            onNavigate={onNavigate}
                        />
                    </li>
                ))}
            </ul>
        </section>
    );
}

function Entry({
    item,
    timeAgo,
    onNavigate,
}: {
    item: NotificationItem;
    timeAgo: (iso: string) => string;
    onNavigate: () => void;
}) {
    const locale = useLocale();
    const look = lookOf(item);

    return (
        <Link
            href={route("notifications.open", item.id)}
            onClick={onNavigate}
            className="flex items-start gap-3 rounded-xl px-2 py-2.5 transition-colors duration-100 hover:bg-fg/4.5"
            style={{ "--tone": GLOSS[look.tone] } as CSSProperties}
        >
            <span
                className="flex size-9 shrink-0 items-center justify-center rounded-lg bg-[color-mix(in_oklab,var(--tone)_15%,transparent)] text-(--tone)"
                aria-hidden="true"
            >
                <look.icon className="size-4.5" strokeWidth={2.2} />
            </span>
            <span className="flex min-w-0 flex-1 flex-col gap-0.5">
                <span className="flex items-baseline gap-2">
                    <span
                        className={cn(
                            "min-w-0 flex-1 text-callout text-fg",
                            item.read ? "font-medium" : "font-semibold",
                        )}
                    >
                        {item.title}
                    </span>
                    <span className="shrink-0 text-caption text-fg-3 tabular-nums">
                        {timeAgo(item.createdAt)}
                    </span>
                </span>
                <span className="flex items-baseline gap-2">
                    <span className="line-clamp-2 min-w-0 flex-1 text-footnote text-fg-2">
                        {item.body}
                    </span>
                    {item.amount !== null && (
                        <span className="shrink-0 text-footnote font-semibold text-fg tabular-nums">
                            {formatMoney(item.amount, locale)}
                        </span>
                    )}
                </span>
            </span>
            <span
                className={cn(
                    "mt-2 size-2 shrink-0 rounded-full",
                    item.read ? "bg-transparent" : "bg-accent",
                )}
                aria-hidden="true"
            />
        </Link>
    );
}
