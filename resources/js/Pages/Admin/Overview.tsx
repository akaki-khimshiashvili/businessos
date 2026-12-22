import { Head, Link } from "@inertiajs/react";
import { ArrowRight } from "lucide-react";
import { Columns, plural, describePayment, money, moneyTotals, type MoneyByCurrency, HealthPill, Panel, PaymentPill, StatTile, SubscriptionPill, type HealthCheck, type HealthStatus, type PaymentRow } from "@/Components/admin/shared";
import { useState } from "react";
import { SegmentedControl } from "@/Components/ui/SegmentedControl";
import { cn } from "@/lib/cn";
import type { CurrencyCode } from "@/types/global";

export interface ShopRow {
    id: number;
    name: string;
    city: string | null;
    owner: { name: string; email: string } | null;
    members: number;
    plan: string;
    period: string;
    status: string;
    paidUntil: string | null;
    cancelAtPeriodEnd: boolean;
    pendingPlan: string | null;
    card: string | null;
    failedAttempts: number;
    mrr: number;
    currency: CurrencyCode;
    orders: number;
    orders30d: number;
    aiRepliesUsed: number;
    aiRepliesAllowance: number;
    lastOrderAt: string | null;
    createdAt: string | null;
}

interface Props {
    stats: {
        shops: number;
        newShops30d: number;
        users: number;
        paying: number;
        pastDue: number;
        expired: number;
        cancelling: number;
        mrr: MoneyByCurrency;
        revenue30d: MoneyByCurrency;
        revenueMonth: MoneyByCurrency;
        failedPayments30d: number;
    };
    /** Bookings made across every clinic and appointments business; "before" is the same stretch of the previous period. */
    bookings: {
        today: number;
        week: number;
        weekBefore: number;
        month: number;
        monthBefore: number;
        monthCancelled: number;
        businesses: number;
        sources: { source: "assistant" | "online" | "staff"; week: number; month: number }[];
    };
    planMix: Record<string, number>;
    daily: { date: string; shops: number; revenue: MoneyByCurrency }[];
    recentShops: ShopRow[];
    recentPayments: PaymentRow[];
    health: {
        overall: HealthStatus;
        problems: HealthCheck[];
        traffic: { requests: number; errors: number; avgMs: number; errorRate: number };
    };
}

const HEALTH_HEADLINE: Record<HealthStatus, string> = {
    ok: "Everything works",
    warn: "Needs a look",
    fail: "Something is down",
    info: "Everything works",
};

/**
 * The business at a glance, as a bento grid: money and shops first, then health, then what just happened.
 */
export default function AdminOverview({ stats, bookings, planMix, daily, recentShops, recentPayments, health }: Props) {
    const conversion = stats.shops > 0 ? Math.round((stats.paying / stats.shops) * 100) : 0;
    const planOrder = ["start", "business", "pro", "clinic_solo", "clinic_practice", "clinic_team", "clinic_center", "responder_start", "responder_standard", "responder_plus"];
    // The chart shows one currency at a time: the one with the most revenue first.
    const chartCurrencies = (["GEL", "USD", "EUR"] as CurrencyCode[]).filter((currency) => daily.some((day) => (day.revenue[currency] ?? 0) > 0));
    const [chosenCurrency, setChosenCurrency] = useState<CurrencyCode | null>(null);
    const chartCurrency = chosenCurrency ?? chartCurrencies[0] ?? "GEL";

    return (
        <div className="flex flex-col gap-6">
            <Head title="Console" />
            <header className="flex flex-col gap-1">
                <h1 className="text-large-title text-fg">Overview</h1>
                <p className="text-callout text-fg-2">BusinessOS across every shop.</p>
            </header>

            <div className="stat-strip grid-cols-2 lg:grid-cols-4">
                <StatTile label="Monthly recurring revenue" value={moneyTotals(stats.mrr, true)} detail={plural(stats.paying, "paying shop")} />
                <StatTile label="Revenue, last 30 days" value={moneyTotals(stats.revenue30d, true)} detail={`${moneyTotals(stats.revenueMonth, true)} this month`} />
                <StatTile label="Shops" value={stats.shops} detail={`+${stats.newShops30d} in 30 days · ${stats.users} users`} />
                <StatTile label="Paying" value={`${conversion}%`} detail={`${stats.paying} of ${stats.shops} shops`} />
                <StatTile label="Past due" value={stats.pastDue} tone={stats.pastDue > 0 ? "warning" : undefined} detail="Card declined, retried daily" />
                <StatTile label="Expired" value={stats.expired} tone={stats.expired > 0 ? "danger" : undefined} detail={`${stats.cancelling} cancelling at period end`} />
                <StatTile label="Failed payments, 30 days" value={stats.failedPayments30d} tone={stats.failedPayments30d > 0 ? "warning" : undefined} />
                <Link href={route("admin.health")} className="pressable flex flex-col gap-1 rounded-lg border border-separator bg-surface p-4 transition-colors duration-150 hover:bg-surface-2">
                    <span className="flex items-center justify-between text-caption font-semibold tracking-wide text-fg-3 uppercase">
                        Website health <HealthPill status={health.overall} />
                    </span>
                    <span className={cn("text-[1.375rem] leading-7 font-semibold", health.overall === "fail" ? "text-danger" : health.overall === "warn" ? "text-warning" : "text-fg")}>{HEALTH_HEADLINE[health.overall]}</span>
                    <span className="text-footnote text-fg-3 tabular-nums">
                        {health.traffic.requests.toLocaleString("en")} requests · {health.traffic.avgMs} ms avg · {health.traffic.errorRate}% errors (24 h)
                    </span>
                </Link>
            </div>

            <section className="flex flex-col gap-2">
                <h2 className="text-callout font-semibold text-fg">Bookings made</h2>
                <div className="stat-strip grid-cols-2 lg:grid-cols-4">
                    <StatTile label="This week" value={bookings.week} detail={`${bookings.weekBefore} by this time last week · ${bookings.today} today`} />
                    <StatTile label="This month" value={bookings.month} detail={`${bookings.monthBefore} by this time last month · ${bookings.monthCancelled} cancelled`} />
                    <StatTile
                        label="Made by the AI, this month"
                        value={bookings.month > 0 ? `${Math.round((sourceOf(bookings, "assistant") / bookings.month) * 100)}%` : "0%"}
                        detail={`${sourceOf(bookings, "assistant")} AI · ${sourceOf(bookings, "online")} website · ${sourceOf(bookings, "staff")} team`}
                    />
                    <StatTile label="Businesses with bookings" value={bookings.businesses} detail="At least one made this month" />
                </div>
            </section>

            <div className="grid grid-cols-1 gap-4 lg:grid-cols-3">
                <Panel title="Revenue per day" className="lg:col-span-2">
                    {chartCurrencies.length > 1 && (
                        <SegmentedControl<CurrencyCode> label="Currency" value={chartCurrency} onChange={setChosenCurrency} options={chartCurrencies.map((currency) => ({ value: currency, label: currency }))} className="mb-3 max-w-60" />
                    )}
                    <Columns data={daily} value={(day) => day.revenue[chartCurrency] ?? 0} label={(day) => day.date} format={(day) => money(day.revenue[chartCurrency] ?? 0, chartCurrency)} ariaLabel="Revenue per day for the last 30 days" />
                </Panel>
                <Panel title="Paying shops by plan">
                    <ul className="flex flex-col gap-3">
                        {planOrder.map((plan) => {
                            const count = planMix[plan] ?? 0;

                            return (
                                <li key={plan} className="flex flex-col gap-1.5">
                                    <span className="flex justify-between text-callout">
                                        <span className="text-fg capitalize">{plan.replace("_", " ")}</span>
                                        <span className="text-fg-2 tabular-nums">{count}</span>
                                    </span>
                                    <span className="h-1.5 overflow-hidden rounded-full bg-surface-2">
                                        <span className="block h-full rounded-full bg-accent" style={{ width: `${stats.paying > 0 ? (count / stats.paying) * 100 : 0}%` }} />
                                    </span>
                                </li>
                            );
                        })}
                    </ul>
                </Panel>
            </div>

            <div className="grid grid-cols-1 gap-4 lg:grid-cols-3">
                <Panel title="New shops per day">
                    <Columns data={daily} value={(day) => day.shops} label={(day) => day.date} format={(day) => `${day.shops} new`} ariaLabel="New shops per day for the last 30 days" height={96} />
                </Panel>
                <Panel title="Needs attention" className="lg:col-span-2" trailing={<SeeAll href={route("admin.health")} />}>
                    {health.problems.length === 0 ? (
                        <p className="text-callout text-fg-3">No problems found.</p>
                    ) : (
                        <ul className="flex flex-col divide-y divide-separator">
                            {health.problems.map((check) => (
                                <li key={check.key} className="flex items-start gap-3 py-2.5 first:pt-0 last:pb-0">
                                    <HealthPill status={check.status} />
                                    <div className="min-w-0">
                                        <p className="text-callout font-semibold text-fg">
                                            {check.label} <span className="font-normal text-fg-2">· {check.detail}</span>
                                        </p>
                                        {check.hint && <p className="text-footnote text-fg-3">{check.hint}</p>}
                                    </div>
                                </li>
                            ))}
                        </ul>
                    )}
                </Panel>
            </div>

            <div className="grid grid-cols-1 gap-4 lg:grid-cols-2">
                <Panel title="Newest shops" trailing={<SeeAll href={route("admin.shops.index")} />}>
                    <ul className="flex flex-col divide-y divide-separator">
                        {recentShops.map((shop) => (
                            <li key={shop.id}>
                                <Link href={route("admin.shops.show", shop.id)} className="flex items-center gap-3 py-2.5 hover:opacity-80">
                                    <div className="min-w-0 flex-1">
                                        <p className="truncate text-callout font-semibold text-fg">{shop.name}</p>
                                        <p className="truncate text-footnote text-fg-3">
                                            {shop.owner?.email ?? "No owner"} · {shop.createdAt}
                                        </p>
                                    </div>
                                    <SubscriptionPill status={shop.status} cancelling={shop.cancelAtPeriodEnd} />
                                </Link>
                            </li>
                        ))}
                    </ul>
                </Panel>
                <Panel title="Latest payments" trailing={<SeeAll href={route("admin.payments.index")} />}>
                    {recentPayments.length === 0 ? (
                        <p className="text-callout text-fg-3">No payments yet.</p>
                    ) : (
                        <ul className="flex flex-col divide-y divide-separator">
                            {recentPayments.map((payment) => (
                                <li key={payment.id} className="flex items-center gap-3 py-2.5">
                                    <div className="min-w-0 flex-1">
                                        <p className="truncate text-callout font-semibold text-fg">{payment.shop?.name ?? "Deleted shop"}</p>
                                        <p className="truncate text-footnote text-fg-3">
                                            {describePayment(payment)} · {payment.createdAt}
                                        </p>
                                    </div>
                                    <span className="text-callout text-fg tabular-nums">{money(payment.amount, payment.currency)}</span>
                                    <PaymentPill status={payment.status} />
                                </li>
                            ))}
                        </ul>
                    )}
                </Panel>
            </div>
        </div>
    );
}

/** How many of this month's bookings came one way. */
function sourceOf(bookings: Props["bookings"], source: Props["bookings"]["sources"][number]["source"]): number {
    return bookings.sources.find((row) => row.source === source)?.month ?? 0;
}

function SeeAll({ href }: { href: string }) {
    return (
        <Link href={href} className="flex items-center gap-1 text-footnote font-semibold text-accent hover:opacity-80">
            See all <ArrowRight className="size-3.5" />
        </Link>
    );
}
