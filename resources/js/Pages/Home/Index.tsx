import { Link, usePage, usePoll } from "@inertiajs/react";
import {
    BarChart3,
    Banknote,
    Bot,
    CheckCircle2,
    ChevronRight,
    ClipboardCheck,
    ClipboardList,
    Inbox,
    MessageCircle,
    MessagesSquare,
    Package,
    PackageCheck,
    PackageX,
    Plus,
    ReceiptText,
    ShoppingBag,
    Sparkles,
    Truck,
    UserPlus,
    Wallet,
    type LucideIcon,
} from "lucide-react";
import type { CSSProperties, ReactNode } from "react";
import { ChannelIcon, StatusBadge, type OrderCardData, type OrderChannel } from "@/Components/orders/shared";
import { Page } from "@/Components/Page";
import { PageHeader } from "@/Components/PageHeader";
import { SetupCard, type SetupProgress } from "@/Components/setup/SetupCard";
import { LinkButton } from "@/Components/ui/Button";
import { Ambient, GLOSS, GlassPanel, type GlossTone } from "@/Components/ui/Glass";
import { cn } from "@/lib/cn";
import { useLocale, useT } from "@/lib/i18n";
import { useLiveOrders } from "@/lib/liveOrders";
import { formatMoney } from "@/lib/money";

interface WaitingChat {
    id: number;
    channel: OrderChannel;
    buyerName: string | null;
    preview: string;
    createdAt: string;
    handoff: { label: string } | null;
}

interface Overview {
    date: string;
    /** The hour on the shop's clock, for the greeting. */
    hour: number;
    todo: { newOrders: number; confirmed: number; packed: number; withCourier: number; chatsWaiting: number };
    today: {
        orders: number;
        ordersYesterday: number;
        sales: number;
        newCustomers: number;
        buyerMessages: number;
        aiReplies: number;
    };
    week: { key: string; label: string; orders: number; sales: number }[];
    month: { label: string; revenue: number; profit: number; delivered: number; withCouriers: number };
    orders: OrderCardData[];
    chats: WaitingChat[];
    stock: {
        soldOut: number;
        low: number;
        waitingBuyers: number;
        items: { id: number; productId: number; name: string; qty: number }[];
    };
    payments: { count: number; amount: number };
    ai: { enabled: boolean; used: number; limit: number };
}

/**
 * The owner's first screen: what waits for them, how today is going, then the general state of the shop.
 * No entrance motion: it is opened many times a day.
 */
export default function HomeIndex({ overview, setup }: { overview: Overview; setup: SetupProgress | null }) {
    const t = useT();
    const locale = useLocale();
    const { auth } = usePage().props;
    const money = (tetri: number) => formatMoney(tetri, locale);
    const { todo, today, month, stock, payments, ai, hour } = overview;
    const toSend = todo.confirmed + todo.packed;
    const greeting = hour < 5 ? t("Good evening") : hour < 12 ? t("Good morning") : hour < 18 ? t("Good afternoon") : t("Good evening");
    const firstName = auth.user?.name?.split(/\s+/)[0];

    // New orders and messages arrive while the screen is open.
    useLiveOrders(["overview"]);
    usePoll(60_000, { only: ["overview", "openChats"] });

    return (
        <Page>
            <Ambient />
            <PageHeader
                title={t("Home")}
                subtitle={
                    <>
                        {greeting}
                        {firstName ? `, ${firstName}` : ""}
                        <span className="block text-footnote text-fg-3">{overview.date}</span>
                    </>
                }
                actions={
                    <LinkButton href={route("orders.create")} size="sm" icon={<Plus className="size-4" />}>
                        {t("New order")}
                    </LinkButton>
                }
            />

            {setup && <SetupCard setup={setup} />}

            <div className="flex flex-col gap-8">
                <Block title={t("Waiting for you")}>
                    <div className="stat-strip grid-cols-2 lg:grid-cols-4">
                        <Figure
                            icon={ShoppingBag}
                            tone="blue"
                            label={t("New orders")}
                            value={todo.newOrders}
                            hint={t("to confirm")}
                            href={route("orders.index", { status: "new" })}
                            clear={todo.newOrders === 0}
                        />
                        <Figure
                            icon={MessagesSquare}
                            tone="rose"
                            label={t("Chats waiting")}
                            value={todo.chatsWaiting}
                            hint={t("to answer")}
                            href={route("inbox.index")}
                            clear={todo.chatsWaiting === 0}
                        />
                        <Figure
                            icon={PackageCheck}
                            tone="amber"
                            label={t("To send")}
                            value={toSend}
                            hint={t(":confirmed confirmed, :packed packed", { confirmed: todo.confirmed, packed: todo.packed })}
                            href={route("orders.index", { status: todo.confirmed === 0 && todo.packed > 0 ? "packed" : "confirmed" })}
                            clear={toSend === 0}
                        />
                        <Figure
                            icon={Truck}
                            tone="teal"
                            label={t("With courier")}
                            value={todo.withCourier}
                            hint={t("on the way")}
                            href={route("orders.index", { status: "sent" })}
                            clear={todo.withCourier === 0}
                        />
                    </div>
                </Block>

                <Block title={t("Today")}>
                    <div className="stat-strip grid-cols-2 lg:grid-cols-4">
                        <Figure icon={ClipboardList} tone="blue" label={t("Orders")} value={today.orders} hint={t("Yesterday: :count", { count: today.ordersYesterday })} />
                        <Figure icon={Banknote} tone="green" label={t("Sales")} value={formatMoney(today.sales, locale, { whole: true })} hint={t("value of today's orders")} />
                        <Figure
                            icon={MessageCircle}
                            tone="rose"
                            label={t("Messages from buyers")}
                            value={today.buyerMessages}
                            hint={t("AI answered: :count", { count: today.aiReplies })}
                        />
                        <Figure icon={UserPlus} tone="teal" label={t("New customers")} value={today.newCustomers} hint={t("added today")} />
                    </div>
                </Block>

                <div className="grid grid-cols-1 gap-3 sm:gap-4 lg:grid-cols-2 [&>*]:min-w-0">
                    <GlassPanel gloss>
                        <Heading icon={BarChart3} tone="blue" title={t("Orders, last 7 days")} />
                        <WeekBars days={overview.week} />
                    </GlassPanel>

                    <GlassPanel gloss>
                        <Heading icon={Wallet} tone="green" title={month.label} href={route("money.index")} link={t("Money")} />
                        <p className="mt-4 text-footnote text-fg-3">{t("Profit")}</p>
                        <p className={cn("text-title text-fg tabular-nums", month.profit < 0 && "text-danger")}>{money(month.profit)}</p>
                        <dl className="mt-4 flex flex-col divide-y divide-separator border-t border-separator">
                            <Line icon={Banknote} label={t("Revenue")} value={money(month.revenue)} />
                            <Line icon={ClipboardCheck} label={t("Delivered orders")} value={month.delivered} />
                            <Line icon={Truck} label={t("Still with couriers")} value={money(month.withCouriers)} />
                            {payments.count > 0 && (
                                <Line
                                    icon={ReceiptText}
                                    label={
                                        <Link prefetch href={route("money.expenses")} className="hit-area text-accent hover:underline">
                                            {t("Payments due (:count)", { count: payments.count })}
                                        </Link>
                                    }
                                    value={money(payments.amount)}
                                />
                            )}
                        </dl>
                    </GlassPanel>

                    <GlassPanel gloss>
                        <Heading icon={ClipboardList} tone="amber" title={t("Latest orders")} href={route("orders.index")} link={t("All orders")} />
                        {overview.orders.length === 0 ? (
                            <Empty icon={ShoppingBag} text={t("No orders yet.")} />
                        ) : (
                            <ul className="mt-2 flex flex-col divide-y divide-separator">
                                {overview.orders.map((order) => (
                                    <li key={order.id}>
                                        <Link prefetch href={route("orders.show", order.id)} className="pressable -mx-2 flex items-center gap-3 rounded-lg px-2 py-3 hover:bg-surface-2">
                                            <Avatar name={order.customerName} className="max-[359px]:hidden" />
                                            <span className="min-w-0 flex-1">
                                                <span className="block text-callout font-semibold text-pretty text-fg">{order.customerName}</span>
                                                <span className="block text-footnote text-pretty text-fg-3">
                                                    #{order.number} · {order.summary}
                                                    {order.moreItems > 0 && ` +${order.moreItems}`}
                                                </span>
                                            </span>
                                            <span className="flex shrink-0 flex-col items-end gap-1">
                                                <span className="text-callout font-semibold text-fg tabular-nums">{money(order.total)}</span>
                                                <StatusBadge status={order.status} />
                                            </span>
                                        </Link>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </GlassPanel>

                    <GlassPanel gloss>
                        <Heading icon={MessagesSquare} tone="rose" title={t("Chats waiting")} href={route("inbox.index")} link={t("All chats")} />
                        {overview.chats.length === 0 ? (
                            <Empty icon={Inbox} text={t("Nobody is waiting for an answer.")} />
                        ) : (
                            <ul className="mt-2 flex flex-col divide-y divide-separator">
                                {overview.chats.map((chat) => (
                                    <li key={chat.id}>
                                        <Link prefetch href={route("inbox.show", chat.id)} className="pressable -mx-2 flex items-center gap-3 rounded-lg px-2 py-3 hover:bg-surface-2">
                                            <span className="relative shrink-0">
                                                <Avatar name={chat.buyerName ?? t("No buyer")} />
                                                <span className="absolute -right-1 -bottom-1 flex size-5 items-center justify-center rounded-full bg-surface">
                                                    <ChannelIcon channel={chat.channel} className="size-3.5" />
                                                </span>
                                            </span>
                                            <span className="min-w-0 flex-1">
                                                <span className="flex items-baseline justify-between gap-3">
                                                    <span className="min-w-0 text-callout font-semibold text-pretty text-fg">{chat.buyerName ?? t("No buyer")}</span>
                                                    <span className="shrink-0 text-caption text-fg-3">{chat.createdAt}</span>
                                                </span>
                                                <span className="block truncate text-footnote text-fg-3">{chat.preview}</span>
                                                {chat.handoff && <span className="block text-caption font-semibold text-warning">{chat.handoff.label}</span>}
                                            </span>
                                        </Link>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </GlassPanel>

                    <GlassPanel gloss>
                        <Heading icon={Package} tone="teal" title={t("Stock")} href={route("products.index")} link={t("Products")} />
                        <p className="mt-4 text-footnote text-fg-2">
                            {t(":soldOut sold out, :low running low", { soldOut: stock.soldOut, low: stock.low })}
                        </p>
                        {stock.items.length === 0 ? (
                            <Empty icon={CheckCircle2} text={t("Nothing is running out.")} />
                        ) : (
                            <ul className="mt-2 flex flex-col divide-y divide-separator border-t border-separator">
                                {stock.items.map((item) => (
                                    <li key={item.id}>
                                        <Link prefetch href={route("products.edit", item.productId)} className="pressable -mx-2 flex items-center gap-3 rounded-lg px-2 py-2.5 hover:bg-surface-2">
                                            <Tile icon={item.qty === 0 ? PackageX : Package} tone={item.qty === 0 ? "rose" : "amber"} size="sm" />
                                            <span className="min-w-0 flex-1 text-callout text-pretty text-fg">{item.name}</span>
                                            <span className={cn("shrink-0 text-footnote font-semibold tabular-nums", item.qty === 0 ? "text-danger" : "text-warning")}>
                                                {item.qty === 0 ? t("Sold out") : t(":count left", { count: item.qty })}
                                            </span>
                                        </Link>
                                    </li>
                                ))}
                            </ul>
                        )}
                        {stock.waitingBuyers > 0 && (
                            <Link prefetch href={route("customers.waiting")} className="hit-area mt-3 inline-flex items-center gap-1 self-start text-footnote font-semibold text-accent hover:underline">
                                {t("Buyers waiting for restock: :count", { count: stock.waitingBuyers })}
                                <ChevronRight className="size-4" aria-hidden="true" />
                            </Link>
                        )}
                    </GlassPanel>

                    <GlassPanel gloss>
                        <Heading icon={Sparkles} tone="steel" title={t("AI assistant")} href={route("settings.ai")} link={t("Settings")} />
                        <div className="mt-4 flex items-center gap-4">
                            <Tile icon={Bot} tone={ai.enabled ? "green" : "slate"} size="md" />
                            <div className="min-w-0">
                                <p className="text-title text-fg">{ai.enabled ? t("On") : t("Off")}</p>
                                <p className="text-footnote text-pretty text-fg-2">
                                    {ai.enabled ? t("It answers buyers' messages.") : t("Buyers' messages wait for you.")}
                                </p>
                            </div>
                        </div>
                        <dl className="mt-4 border-t border-separator">
                            <Line icon={MessageCircle} label={t("AI replies used")} value={`${ai.used} / ${ai.limit}`} />
                        </dl>
                        <div className="h-1.5 overflow-hidden rounded-full bg-fg/10" aria-hidden="true">
                            <div className="h-full rounded-full bg-accent" style={{ width: `${Math.min(100, (ai.used / Math.max(1, ai.limit)) * 100)}%` }} />
                        </div>
                    </GlassPanel>
                </div>
            </div>
        </Page>
    );
}

/** A flat, softly tinted square around an icon: the color says which subject it is at a glance. */
function Tile({ icon: Icon, tone, size = "md" }: { icon: LucideIcon; tone: GlossTone; size?: "sm" | "md" | "lg" }) {
    const sizes = { sm: "size-8 [&_svg]:size-4", md: "size-10 [&_svg]:size-5", lg: "size-14 [&_svg]:size-7" };

    return (
        <span
            style={{ "--tone": GLOSS[tone] } as CSSProperties}
            className={cn("flex shrink-0 items-center justify-center rounded-lg icon-tile", sizes[size])}
            aria-hidden="true"
        >
            <Icon strokeWidth={1.8} />
        </span>
    );
}

/** A buyer's first letter in a round badge, so a list of people reads as people. */
function Avatar({ name, className }: { name: string; className?: string }) {
    return (
        <span className={cn("flex size-10 shrink-0 items-center justify-center rounded-full icon-tile text-callout font-semibold uppercase", className)} aria-hidden="true">
            {Array.from(name.trim())[0] ?? "?"}
        </span>
    );
}

function Block({ title, children }: { title: string; children: ReactNode }) {
    return (
        <section>
            <h2 className="mb-3 text-headline text-fg">{title}</h2>
            {children}
        </section>
    );
}

/** A panel's title row: icon tile, name and the way to the full screen. */
function Heading({ icon, tone, title, href, link }: { icon: LucideIcon; tone: GlossTone; title: string; href?: string; link?: string }) {
    return (
        <div className="flex items-center gap-3">
            <Tile icon={icon} tone={tone} size="sm" />
            <h2 className="min-w-0 flex-1 text-callout leading-snug font-semibold text-pretty text-fg">{title}</h2>
            {href && link && (
                <Link prefetch href={href} className="group hit-area inline-flex shrink-0 items-center gap-0.5 text-footnote font-medium text-fg-3 transition-colors duration-150 hover:text-fg">
                    {link}
                    <ChevronRight className="nudge size-4" aria-hidden="true" />
                </Link>
            )}
        </div>
    );
}

/**
 * One figure of a strip; with `href` the whole cell opens what it counts. `clear` marks a to-do with nothing left in it.
 */
function Figure({ icon, tone, label, value, hint, href, clear = false }: { icon: LucideIcon; tone: GlossTone; label: string; value: string | number; hint: string; href?: string; clear?: boolean }) {
    const t = useT();
    const body = (
        <>
            <span className="flex items-center justify-between gap-2">
                <span className={cn("text-title leading-tight font-semibold tracking-[-0.02em] whitespace-nowrap tabular-nums", clear ? "text-fg-3" : "text-fg")}>{value}</span>
                <Tile icon={icon} tone={tone} />
            </span>
            <span className="mt-2 text-footnote leading-snug font-semibold text-pretty text-fg">{label}</span>
            {clear ? (
                <span className="mt-auto flex items-center gap-1 pt-1.5 text-footnote font-medium text-success">
                    <CheckCircle2 className="size-4 shrink-0" aria-hidden="true" />
                    {t("All done")}
                </span>
            ) : (
                <span className="mt-auto pt-1.5 text-footnote text-pretty text-fg-3">{hint}</span>
            )}
        </>
    );
    const layout = "flex min-w-0 flex-col p-4 sm:p-5";

    return href ? (
        <Link prefetch href={href} className={cn(layout, "transition-colors duration-150 hover:bg-surface-2/70! active:bg-surface-2!")}>
            {body}
        </Link>
    ) : (
        <div className={layout}>{body}</div>
    );
}

function Empty({ icon: Icon, text }: { icon: LucideIcon; text: string }) {
    return (
        <div className="flex flex-1 flex-col items-center justify-center gap-2 py-8 text-center">
            <Icon className="size-8 text-fg-3" strokeWidth={1.6} aria-hidden="true" />
            <p className="text-footnote text-pretty text-fg-2">{text}</p>
        </div>
    );
}

function Line({ icon: Icon, label, value }: { icon: LucideIcon; label: ReactNode; value: ReactNode }) {
    return (
        <div className="flex items-center justify-between gap-4 py-2.5 text-callout">
            <dt className="flex min-w-0 items-center gap-2 text-fg-2">
                <Icon className="size-4 shrink-0 text-fg-3" aria-hidden="true" />
                <span className="min-w-0">{label}</span>
            </dt>
            <dd className="whitespace-nowrap text-fg tabular-nums">{value}</dd>
        </div>
    );
}

/** One series, one hue; every bar carries its own number, so there is nothing to hover for. Today is last and solid. */
function WeekBars({ days }: { days: Overview["week"] }) {
    const t = useT();
    const max = Math.max(...days.map((day) => day.orders), 1);

    return (
        <ol className="mt-4 grid flex-1 grid-cols-7 gap-1.5 sm:gap-2" aria-label={t("Orders, last 7 days")}>
            {days.map((day, index) => {
                const isToday = index === days.length - 1;

                return (
                    <li key={day.key} className="flex min-w-0 flex-col items-center gap-1.5">
                        <span className={cn("text-footnote tabular-nums", isToday ? "font-semibold text-fg" : "text-fg-2")}>{day.orders}</span>
                        <span className="flex min-h-32 w-full flex-1 items-end justify-center" aria-hidden="true">
                            <span
                                className={cn("w-full max-w-10 rounded-t-md", day.orders > 0 ? "bg-chart-revenue" : "bg-chart-grid", day.orders > 0 && !isToday && "opacity-70")}
                                style={{ height: day.orders > 0 ? `${(day.orders / max) * 100}%` : 2 }}
                            />
                        </span>
                        <span className={cn("max-w-full truncate rounded-md px-1 text-caption", isToday ? "bg-accent-soft font-semibold text-accent" : "text-fg-3")}>{day.label}</span>
                    </li>
                );
            })}
        </ol>
    );
}
