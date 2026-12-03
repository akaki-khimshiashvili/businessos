import { Link, router } from "@inertiajs/react";
import {
    ArrowDownRight,
    ArrowUpRight,
    BarChart3,
    ChevronLeft,
    ChevronRight,
    CircleAlert,
    Clock,
    FileDown,
    Landmark,
    PieChart,
    Receipt,
    ShoppingBag,
    Trophy,
    TrendingUp,
    Truck,
    Undo2,
    Wallet,
    Zap,
    type LucideIcon,
} from "lucide-react";
import { useReducedMotion } from "motion/react";
import { useEffect, useRef, useState, type CSSProperties, type ReactNode } from "react";
import { StatusDot } from "@/Components/orders/shared";
import {
    RevenueChart,
    type RevenuePoint,
} from "@/Components/charts/RevenueChart";
import { PageHeader } from "@/Components/PageHeader";
import { LinkButton, buttonClasses } from "@/Components/ui/Button";
import {
    Ambient,
    GLOSS,
    GlassPanel,
    GlossIcon,
    PanelHeader,
    type GlossTone,
} from "@/Components/ui/Glass";
import { SegmentedControl } from "@/Components/ui/SegmentedControl";
import { cn } from "@/lib/cn";
import {
    CATEGORIES,
    CHANNEL_LABELS,
    type ExpenseCategory,
    type OrderChannel,
} from "@/lib/finance";
import { useLocale, useT } from "@/lib/i18n";
import { formatGel } from "@/lib/money";

type Range = "week" | "month" | "year";

interface Summary {
    revenue: number;
    productCost: number;
    returns: number;
    expenses: number;
    grossProfit: number;
    profit: number;
    orders: number;
    delivered: number;
    returned: number;
    cancelled: number;
    averageOrder: number;
    returnRate: number;
}

interface Report {
    range: Range;
    offset: number;
    label: string;
    isCurrent: boolean;
    summary: Summary;
    previous: { revenue: number; profit: number; orders: number };
    today: { revenue: number; profit: number; orders: number };
    series: RevenuePoint[];
    channels: { channel: OrderChannel; orders: number; revenue: number }[];
    pipeline: Record<"new" | "confirmed" | "packed" | "sent", number>;
    topProducts: {
        name: string;
        qty: number;
        revenue: number;
        profit: number;
    }[];
    expensesByCategory: { category: ExpenseCategory; amount: number }[];
    cod: {
        withCouriers: number;
        withCouriersOrders: number;
        receivedInPeriod: number;
        inTransit: number;
        inTransitOrders: number;
    };
    turnover: {
        amount: number;
        limit: number;
        percent: number;
        projected: number;
        year: number;
    };
    fixedCosts: {
        monthly: number;
        next: {
            name: string;
            amount: number;
            date: string;
            daysLeft: number;
        } | null;
    };
}

/**
 * Owner dashboard as a bento of glass panels.
 * Phones: two columns. Laptops: four. Wide desktops: a 12-column grid that uses the full width.
 */
export default function MoneyIndex({ report }: { report: Report }) {
    const t = useT();
    const locale = useLocale();
    const gel = (tetri: number) => formatGel(tetri, locale);
    const { summary, previous } = report;
    const margin =
        summary.revenue > 0
            ? Math.round((summary.profit / summary.revenue) * 100)
            : null;

    const go = (range: Range, offset: number) => {
        router.get(
            route("money.index"),
            { range, offset },
            {
                preserveScroll: true,
                preserveState: true,
                replace: true,
                only: ["report"],
            },
        );
    };

    const previousLabel = {
        week: t("vs last week"),
        month: t("vs last month"),
        year: t("vs last year"),
    }[report.range];
    const chartTitle =
        report.range === "year" ? t("Revenue by month") : t("Revenue by day");

    return (
        <div className="mx-auto w-full max-w-6xl">
            <Ambient />
            <PageHeader
                title={t("Money")}
                actions={
                    <>
                        {/* A plain link: the browser downloads the file for the period on screen. */}
                        <a
                            href={route("money.export", { range: report.range, offset: report.offset })}
                            className={buttonClasses("secondary", "sm")}
                            title={t("Download this period as Excel")}
                        >
                            <FileDown className="size-4" aria-hidden="true" />
                            <span className="max-sm:sr-only">{t("Excel")}</span>
                        </a>
                        <LinkButton
                            href={route("money.expenses")}
                            variant="secondary"
                            size="sm"
                            icon={<Receipt className="size-4" />}
                        >
                            {t("Expenses")}
                        </LinkButton>
                    </>
                }
            />

            {/* Period controls: one row, above everything they filter. */}
            <div className="mb-4 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <div className="glass rounded-2xl p-1 sm:w-80">
                    <SegmentedControl<Range>
                        label={t("Period")}
                        value={report.range}
                        onChange={(range) => go(range, 0)}
                        options={[
                            { value: "week", label: t("Week") },
                            { value: "month", label: t("Month") },
                            { value: "year", label: t("Year") },
                        ]}
                        className="h-10"
                    />
                </div>
                <div className="glass flex items-center justify-between gap-1 rounded-2xl p-1 sm:min-w-72">
                    <PeriodButton
                        label={t("Previous period")}
                        onClick={() => go(report.range, report.offset + 1)}
                        disabled={report.offset >= 60}
                    >
                        <ChevronLeft className="size-5" />
                    </PeriodButton>
                    <span className="text-callout font-semibold text-fg">
                        {report.label}
                    </span>
                    <PeriodButton
                        label={t("Next period")}
                        onClick={() => go(report.range, report.offset - 1)}
                        disabled={report.isCurrent}
                    >
                        <ChevronRight className="size-5" />
                    </PeriodButton>
                </div>
            </div>

            <SectionNav />

            <div className="flex flex-col gap-10">
                {/* 1. Overview: is the shop making money, and how. */}
                <Section id="overview">
                    <div className="grid grid-cols-1 gap-4 sm:gap-5 lg:grid-cols-3">
                        <GlassPanel gloss className="lg:row-span-2">
                            <div className="flex items-center gap-3">
                                <GlossIcon tone="green" size="lg">
                                    <Wallet />
                                </GlossIcon>
                                <div className="min-w-0">
                                    <p className="text-callout font-semibold text-fg-2">{t("Profit")}</p>
                                    <Delta current={summary.profit} previous={previous.profit} caption={previousLabel} />
                                </div>
                            </div>
                            <p
                                className={cn(
                                    "mt-5 text-[clamp(2.125rem,9vw,2.75rem)] leading-none font-bold tracking-[-0.03em] whitespace-nowrap tabular-nums xl:text-5xl",
                                    summary.profit < 0 ? "text-danger" : "text-fg",
                                )}
                            >
                                {gel(summary.profit)}
                            </p>

                            {margin !== null && <MarginRing percent={margin} className="mt-6" />}

                            {/* Pushes the breakdown to the bottom on tall layouts, but never closer than 1.25rem. */}
                            <div className="min-h-5 flex-1" aria-hidden="true" />
                            <RevenueSplit summary={summary} />
                        </GlassPanel>

                        <div className="grid grid-cols-2 gap-4 sm:gap-5 lg:col-span-2 xl:grid-cols-4">
                            <StatTile
                                gloss
                                tone="steel"
                                icon={<TrendingUp />}
                                label={t("Revenue")}
                                value={formatGel(summary.revenue, locale, { whole: true })}
                                spark={report.series.filter((point) => !point.isFuture).map((point) => point.revenue)}
                                footer={<Delta current={summary.revenue} previous={previous.revenue} compact />}
                            />
                            <StatTile
                                gloss
                                tone="blue"
                                icon={<ShoppingBag />}
                                label={t("Orders")}
                                value={String(summary.orders)}
                                footer={<Delta current={summary.orders} previous={previous.orders} compact />}
                            />
                            <StatTile
                                gloss
                                tone="amber"
                                icon={<Receipt />}
                                label={t("Average order")}
                                value={formatGel(summary.averageOrder, locale, { whole: true })}
                                footer={<p className="text-footnote text-fg-3">{t(":count delivered", { count: summary.delivered })}</p>}
                            />
                            <StatTile
                                gloss
                                tone="rose"
                                icon={<Undo2 />}
                                label={t("Returns")}
                                value={`${summary.returnRate.toLocaleString(locale === "ka" ? "ka-GE" : "en-US")}%`}
                                valueTone={summary.returnRate >= 15 ? "text-warning" : undefined}
                                footer={
                                    <p className="text-footnote text-fg-3">
                                        {t(":count returned, :cancelled cancelled", { count: summary.returned, cancelled: summary.cancelled })}
                                    </p>
                                }
                            />
                        </div>

                        <GlassPanel gloss className="lg:col-span-2">
                            <PanelHeader tone="steel" icon={<BarChart3 />} title={chartTitle} />
                            <div className="mt-4">
                                <RevenueChart key={`${report.range}-${report.offset}`} points={report.series} periodLabel={report.label} />
                            </div>
                        </GlassPanel>
                    </div>
                </Section>

                {/* 2. Cash and orders: what is happening right now and where the cash is. */}
                <Section id="cash">
                    <div className="grid grid-cols-1 gap-4 sm:gap-5 md:grid-cols-2 [&>*]:min-w-0">
                        <GlassPanel gloss>
                            <PanelHeader tone="blue" icon={<Zap />} title={t("Right now")} />
                            {report.isCurrent && (
                                <div className="mt-4 flex items-baseline justify-between gap-3">
                                    <p className="text-title text-fg tabular-nums">{gel(report.today.revenue)}</p>
                                    <p className="text-footnote text-fg-2">
                                        {t("Today")} · {t(":count new orders", { count: report.today.orders })}
                                    </p>
                                </div>
                            )}
                            <p className="mt-4 text-footnote text-fg-3">{t("Open orders")}</p>
                            <ul className="mt-3 grid grid-cols-2 gap-2.5 sm:grid-cols-4" aria-label={t("Open orders")}>
                                <PipelineChip status="new" label={t("New")} value={report.pipeline.new} />
                                <PipelineChip status="confirmed" label={t("Confirmed")} value={report.pipeline.confirmed} />
                                <PipelineChip status="packed" label={t("Packed")} value={report.pipeline.packed} />
                                <PipelineChip status="sent" label={t("With courier")} value={report.pipeline.sent} />
                            </ul>
                        </GlassPanel>

                        <GlassPanel gloss>
                            <PanelHeader tone="green" icon={<Truck />} title={t("Cash on delivery")} />
                            <p className="mt-4 text-footnote text-fg-3">{t("Still with couriers")}</p>
                            <p className="text-title text-fg tabular-nums">{gel(report.cod.withCouriers)}</p>
                            <p className="text-footnote text-fg-2">{t("from :count delivered orders", { count: report.cod.withCouriersOrders })}</p>
                            <div className="glass-well mt-4 grid grid-cols-2 gap-3 rounded-2xl p-3">
                                <div>
                                    <p className="text-footnote text-fg-3">{t("In parcels on the way")}</p>
                                    <p className="text-callout font-semibold text-fg tabular-nums">{gel(report.cod.inTransit)}</p>
                                </div>
                                <div>
                                    <p className="text-footnote text-fg-3">{t("Received this period")}</p>
                                    <p className="text-callout font-semibold text-fg tabular-nums">{gel(report.cod.receivedInPeriod)}</p>
                                </div>
                            </div>
                            {report.cod.withCouriersOrders > 0 && (
                                <Link prefetch
                                    href={route("orders.index", { status: "all", payment: "with_courier" })}
                                    className="hit-area mt-3 inline-flex items-center gap-1 self-start text-footnote font-semibold text-accent hover:underline"
                                >
                                    {t("See these orders")}
                                    <ChevronRight className="size-4" aria-hidden="true" />
                                </Link>
                            )}
                        </GlassPanel>
                    </div>
                </Section>

                {/* 3. Sales: where orders come from and what sells. */}
                <Section id="sales">
                    <div className="grid grid-cols-1 gap-4 sm:gap-5 md:grid-cols-2">
                        <GlassPanel gloss>
                            <PanelHeader tone="blue" icon={<PieChart />} title={t("Orders by channel")} />
                            <HBars
                                className="mt-5"
                                rows={report.channels.map((row) => ({
                                    key: row.channel,
                                    label: t(CHANNEL_LABELS[row.channel]),
                                    value: row.orders,
                                    display: String(row.orders),
                                    detail: gel(row.revenue),
                                }))}
                                empty={t("No orders in this period.")}
                            />
                        </GlassPanel>

                        <GlassPanel gloss>
                            <PanelHeader tone="amber" icon={<Trophy />} title={t("Best sellers by profit")} />
                            {report.topProducts.length === 0 ? (
                                <p className="mt-5 text-footnote text-fg-3">{t("Nothing delivered in this period.")}</p>
                            ) : (
                                <ol className="mt-3 flex flex-col">
                                    {report.topProducts.map((product, index) => (
                                        <li key={product.name} className="flex items-center gap-3 border-t border-separator py-2.5 first:border-t-0">
                                            <span className="glass-well flex size-7 shrink-0 items-center justify-center rounded-lg text-footnote font-semibold text-fg-2 tabular-nums">
                                                {index + 1}
                                            </span>
                                            <span className="min-w-0 flex-1">
                                                <span className="line-clamp-2 text-callout text-fg">{product.name}</span>
                                                <span className="text-footnote text-fg-3">
                                                    {t(":count sold · :amount revenue", { count: product.qty, amount: gel(product.revenue) })}
                                                </span>
                                            </span>
                                            <span className="text-callout font-semibold text-fg tabular-nums">{gel(product.profit)}</span>
                                        </li>
                                    ))}
                                </ol>
                            )}
                        </GlassPanel>
                    </div>
                </Section>

                {/* 4. Costs: what goes out every month and what was spent. */}
                <Section id="costs">
                    <div className="grid grid-cols-1 gap-4 sm:gap-5 md:grid-cols-2">
                        <GlassPanel gloss>
                            <PanelHeader
                                tone="amber"
                                icon={<Clock />}
                                title={t("Fixed costs")}
                                trailing={
                                    <Link prefetch href={route("money.expenses")} className="hit-area text-footnote font-medium text-accent hover:underline">
                                        {t("Manage")}
                                    </Link>
                                }
                            />
                            <p className="mt-4 text-title text-fg tabular-nums">
                                {gel(report.fixedCosts.monthly)}
                                <span className="text-callout font-normal text-fg-3"> / {t("month")}</span>
                            </p>
                            {report.fixedCosts.next ? (
                                <NextPayment next={report.fixedCosts.next} />
                            ) : (
                                <p className="mt-2 text-footnote text-fg-3">{t("Add rent, salaries or ads to see what is due next.")}</p>
                            )}
                        </GlassPanel>

                        <GlassPanel gloss>
                            <PanelHeader tone="rose" icon={<Landmark />} title={t("Where the money went")} />
                            <HBars
                                className="mt-5"
                                rows={report.expensesByCategory.map((row) => ({
                                    key: row.category,
                                    label: t(CATEGORIES[row.category].label),
                                    value: row.amount,
                                    display: gel(row.amount),
                                }))}
                                empty={t("No expenses in this period.")}
                            />
                        </GlassPanel>
                    </div>
                </Section>

                {/* 5. Tax: the yearly turnover limit of the 1% small-business status. */}
                <Section id="tax">
                    <TurnoverTile turnover={report.turnover} />
                </Section>
            </div>

            <p className="mt-8 px-1 text-footnote text-fg-3">
                {t(
                    "Revenue counts orders on the day they were delivered. Profit = revenue − product cost − delivery lost on returns − expenses.",
                )}
            </p>
        </div>
    );
}

export function StatTile({
    tone,
    icon,
    label,
    value,
    footer,
    valueTone,
    spark,
    gloss = false,
}: {
    tone: GlossTone;
    icon: ReactNode;
    label: string;
    value: string;
    footer?: ReactNode;
    valueTone?: string;
    /** Optional trend line drawn in the tile's corner (oldest first). */
    spark?: number[];
    gloss?: boolean;
}) {
    return (
        <GlassPanel gloss={gloss} compact className="gap-4">
            <div className="flex items-start justify-between gap-2">
                <GlossIcon tone={tone} size="md">
                    {icon}
                </GlossIcon>
                {spark && spark.length > 1 && <Sparkline values={spark} tone={tone} />}
            </div>
            <div className="min-w-0">
                {/* Its own line under the icon, wrapping only between words: a Georgian word is never cut in two. */}
                <h2 className="text-footnote leading-snug font-semibold text-pretty break-normal text-fg-2 [overflow-wrap:normal]">
                    {label}
                </h2>
                <p className={cn("mt-1 text-title leading-tight whitespace-nowrap text-fg tabular-nums xl:text-[1.625rem]", valueTone)}>
                    {value}
                </p>
                <div className="mt-1.5">{footer}</div>
            </div>
        </GlassPanel>
    );
}

/** A small trend line with a soft fill under it. Decorative: the tile's number says the same in text. */
function Sparkline({ values, tone }: { values: number[]; tone: GlossTone }) {
    const width = 76;
    const height = 30;
    const max = Math.max(...values, 1);
    const step = width / (values.length - 1);
    const points = values.map((value, index) => [index * step, height - 2 - (value / max) * (height - 4)] as const);
    const line = points.map(([x, y]) => `${x.toFixed(1)},${y.toFixed(1)}`).join(" ");
    const id = `spark-${tone}`;

    return (
        <svg viewBox={`0 0 ${width} ${height}`} className="h-[30px] w-[76px] shrink-0 overflow-visible" style={{ color: GLOSS[tone] }} aria-hidden="true">
            <defs>
                <linearGradient id={id} x1="0" x2="0" y1="0" y2="1">
                    <stop offset="0%" stopColor="currentColor" stopOpacity="0.28" />
                    <stop offset="100%" stopColor="currentColor" stopOpacity="0" />
                </linearGradient>
            </defs>
            <polygon points={`0,${height} ${line} ${width},${height}`} fill={`url(#${id})`} />
            <polyline points={line} fill="none" stroke="currentColor" strokeWidth="1.75" strokeLinejoin="round" strokeLinecap="round" />
        </svg>
    );
}

/** Profit margin as a ring: the share of revenue that is left as profit. */
function MarginRing({ percent, className }: { percent: number; className?: string }) {
    const t = useT();
    const radius = 26;
    const circumference = 2 * Math.PI * radius;
    const shown = Math.min(100, Math.max(0, percent));

    return (
        <div className={cn("glass-well flex items-center gap-4 rounded-2xl p-3 pr-4", className)}>
            <svg viewBox="0 0 64 64" className="size-16 shrink-0 -rotate-90" role="img" aria-label={`${t("Profit margin")}: ${percent}%`}>
                <circle cx="32" cy="32" r={radius} fill="none" stroke="currentColor" strokeWidth="7" className="text-fg/10" />
                <circle
                    cx="32"
                    cy="32"
                    r={radius}
                    fill="none"
                    stroke={percent < 0 ? "var(--danger)" : "var(--chart-profit)"}
                    strokeWidth="7"
                    strokeLinecap="round"
                    strokeDasharray={`${(shown / 100) * circumference} ${circumference}`}
                />
            </svg>
            <div className="min-w-0">
                <p className={cn("text-title leading-none font-bold tabular-nums", percent < 0 ? "text-danger" : "text-fg")}>{percent}%</p>
                <p className="mt-1 text-footnote text-fg-2">{t("Profit margin")}</p>
            </div>
        </div>
    );
}

/**
 * Where the revenue went: one bar split into product cost, lost delivery, expenses and what is left as profit,
 * with the same figures as a legend list (so nothing depends on color alone).
 */
function RevenueSplit({ summary }: { summary: Summary }) {
    const t = useT();
    const locale = useLocale();
    const gel = (tetri: number) => formatGel(tetri, locale);
    const parts = [
        { key: "cost", label: t("Product cost"), amount: summary.productCost, color: "var(--chart-revenue)" },
        { key: "returns", label: t("Returns (lost delivery)"), amount: summary.returns, color: GLOSS.amber },
        { key: "expenses", label: t("Expenses"), amount: summary.expenses, color: GLOSS.rose },
        { key: "profit", label: t("Profit"), amount: Math.max(0, summary.profit), color: "var(--chart-profit)" },
    ];
    const total = Math.max(summary.revenue, parts.reduce((sum, part) => sum + part.amount, 0), 1);

    return (
        <div className="glass-well rounded-2xl p-4">
            <div className="flex items-baseline justify-between gap-3">
                <p className="text-footnote font-semibold text-fg-2">{t("Where the revenue went")}</p>
                <p className="text-callout font-semibold whitespace-nowrap text-fg tabular-nums">{gel(summary.revenue)}</p>
            </div>
            <div className="mt-3 flex h-3 gap-0.5 overflow-hidden rounded-full" aria-hidden="true">
                {parts
                    .filter((part) => part.amount > 0)
                    .map((part) => (
                        <span key={part.key} className="h-full first:rounded-l-full last:rounded-r-full" style={{ width: `${(part.amount / total) * 100}%`, background: part.color }} />
                    ))}
            </div>
            <dl className="mt-4 flex flex-col gap-2.5 text-callout">
                {parts.slice(0, 3).map((part) => (
                    <BreakdownRow
                        key={part.key}
                        swatch={part.color}
                        label={
                            part.key === "expenses" ? (
                                <Link prefetch href={route("money.expenses")} className="hit-area text-accent hover:underline">
                                    {part.label}
                                </Link>
                            ) : (
                                part.label
                            )
                        }
                        value={`− ${gel(part.amount)}`}
                        muted
                    />
                ))}
                <div className="border-t border-separator pt-2.5">
                    <BreakdownRow
                        swatch="var(--chart-profit)"
                        label={<span className="font-semibold text-fg">{t("Profit")}</span>}
                        value={<span className={cn("font-semibold", summary.profit < 0 && "text-danger")}>{gel(summary.profit)}</span>}
                    />
                </div>
            </dl>
        </div>
    );
}

/** Change against the previous period. Arrow + sign + text, so it never relies on color alone. */
function Delta({
    current,
    previous,
    caption,
    compact = false,
}: {
    current: number;
    previous: number;
    caption?: string;
    compact?: boolean;
}) {
    const t = useT();

    if (previous === 0) {
        return compact ? (
            <p className="text-footnote text-fg-3">{t("No data before")}</p>
        ) : null;
    }

    const change = Math.round(
        ((current - previous) / Math.abs(previous)) * 100,
    );
    const up = change >= 0;
    const Icon = up ? ArrowUpRight : ArrowDownRight;

    return (
        <p className="flex flex-wrap items-center gap-x-1.5 gap-y-0.5 text-footnote">
            <span
                className={cn(
                    "inline-flex items-center gap-0.5 rounded-full py-0.5 pr-2 pl-1 font-semibold tabular-nums",
                    up ? "bg-success-soft text-success" : "bg-danger-soft text-danger",
                )}
            >
                <Icon className="size-3.5" aria-hidden="true" />
                {up ? "+" : "−"}
                {Math.abs(change)}%
            </span>
            {caption && <span className="text-fg-3">{caption}</span>}
        </p>
    );
}

function BreakdownRow({
    label,
    value,
    muted = false,
    swatch,
}: {
    label: ReactNode;
    value: ReactNode;
    muted?: boolean;
    swatch?: string;
}) {
    return (
        <div className="flex items-baseline justify-between gap-4">
            <dt className={cn("flex min-w-0 items-baseline gap-2", muted ? "text-fg-2" : "text-fg")}>
                {swatch && <span className="size-2.5 shrink-0 translate-y-[-1px] rounded-[3px]" style={{ background: swatch }} aria-hidden="true" />}
                <span className="min-w-0">{label}</span>
            </dt>
            <dd className={cn("whitespace-nowrap tabular-nums", muted ? "text-fg-2" : "text-fg")}>{value}</dd>
        </div>
    );
}

/** An open-order count that opens those orders. */
function PipelineChip({ status, label, value }: { status: "new" | "confirmed" | "packed" | "sent"; label: string; value: number }) {
    return (
        <li className="min-w-0">
            <Link prefetch
                href={route("orders.index", { status })}
                className="glass-well pressable flex flex-col rounded-xl px-3 py-2 transition-colors hover:bg-surface-2"
            >
                <span className="flex items-center gap-1.5">
                    <StatusDot status={status} />
                    <span className="text-headline text-fg tabular-nums">{value}</span>
                </span>
                <span className="truncate text-caption text-fg-2" title={label}>
                    {label}
                </span>
            </Link>
        </li>
    );
}

type SectionId = "overview" | "cash" | "sales" | "costs" | "tax";

/** The page's chapters, in reading order. Each has its own color so a glance tells where you are. */
const SECTIONS: { id: SectionId; label: string; hint: string; icon: LucideIcon; tone: GlossTone }[] = [
    { id: "overview", label: "Overview", hint: "Profit, revenue and orders for the period", icon: Wallet, tone: "green" },
    { id: "cash", label: "Cash & orders", hint: "Open orders and cash still with couriers", icon: Truck, tone: "teal" },
    { id: "sales", label: "Sales", hint: "Where orders come from and what sells", icon: TrendingUp, tone: "blue" },
    { id: "costs", label: "Costs", hint: "Fixed costs and where the money went", icon: Receipt, tone: "rose" },
    { id: "tax", label: "Tax", hint: "Yearly turnover against the 1% limit", icon: Landmark, tone: "steel" },
];

/** A chapter of the page: a colored heading, then its panels. */
function Section({ id, children }: { id: SectionId; children: ReactNode }) {
    const t = useT();
    const meta = SECTIONS.find((section) => section.id === id) ?? SECTIONS[0];

    return (
        <section id={`money-${id}`} aria-labelledby={`money-${id}-title`} className="scroll-mt-36 lg:scroll-mt-24">
            <div className="mb-3 flex items-center gap-3 px-1" style={{ "--tone": GLOSS[meta.tone] } as CSSProperties}>
                <span className="flex size-9 shrink-0 items-center justify-center rounded-xl bg-[color-mix(in_oklab,var(--tone)_15%,transparent)] text-(--tone)">
                    <meta.icon className="size-4.5" strokeWidth={2.2} aria-hidden="true" />
                </span>
                <div className="min-w-0">
                    <h2 id={`money-${id}-title`} className="text-headline text-fg">
                        {t(meta.label)}
                    </h2>
                    <p className="text-footnote text-fg-3">{t(meta.hint)}</p>
                </div>
            </div>
            {children}
        </section>
    );
}

/**
 * Jump between the chapters. Stays at the top while scrolling and marks the chapter on screen.
 * Five equal cells that never scroll sideways: icon over a short label on phones, side by side on wider screens.
 */
function SectionNav() {
    const t = useT();
    const reduceMotion = useReducedMotion();
    const [current, setCurrent] = useState<SectionId>("overview");

    useEffect(() => {
        const nodes = SECTIONS.map((section) => document.getElementById(`money-${section.id}`)).filter((node): node is HTMLElement => node !== null);

        const observer = new IntersectionObserver(
            (entries) => {
                const visible = entries.filter((entry) => entry.isIntersecting).sort((a, b) => a.boundingClientRect.top - b.boundingClientRect.top)[0];

                if (visible) {
                    setCurrent(visible.target.id.replace("money-", "") as SectionId);
                }
            },
            // The band just under the sticky bar decides which chapter counts as "on screen".
            { rootMargin: "-25% 0px -60% 0px" },
        );

        nodes.forEach((node) => observer.observe(node));

        return () => observer.disconnect();
    }, []);

    const strip = useRef<HTMLDivElement>(null);

    // Keep the current chapter's tab in view on phones, where the row scrolls sideways.
    useEffect(() => {
        const row = strip.current;
        const tab = row?.querySelector<HTMLElement>(`[data-section="${current}"]`);

        if (!row || !tab || row.scrollWidth <= row.clientWidth) {
            return;
        }

        const offset = tab.getBoundingClientRect().left - row.getBoundingClientRect().left + row.scrollLeft;
        row.scrollTo({ left: offset - (row.clientWidth - tab.offsetWidth) / 2, behavior: reduceMotion ? "auto" : "smooth" });
    }, [current, reduceMotion]);

    const jump = (id: SectionId) => {
        setCurrent(id);
        document.getElementById(`money-${id}`)?.scrollIntoView({ behavior: reduceMotion ? "auto" : "smooth", block: "start" });
    };

    return (
        <nav aria-label={t("Sections")} className="sticky top-[calc(var(--safe-top,0px)+3rem)] z-20 mb-6 lg:top-4">
            {/* Phones: one scrollable row with full labels (five columns would cut Georgian words). Wider: five equal columns. */}
            <div ref={strip} className="material no-scrollbar flex gap-1 overflow-x-auto rounded-2xl border border-line p-1 shadow-card sm:grid sm:grid-cols-5 sm:overflow-visible">
                {SECTIONS.map((section) => {
                    const active = section.id === current;

                    return (
                        <button
                            key={section.id}
                            data-section={section.id}
                            type="button"
                            onClick={() => jump(section.id)}
                            aria-current={active ? "true" : undefined}
                            style={{ "--tone": GLOSS[section.tone] } as CSSProperties}
                            className={cn(
                                "pressable flex shrink-0 items-center justify-center gap-1.5 rounded-xl px-3 py-2.5 text-footnote font-semibold whitespace-nowrap transition-colors duration-150 sm:min-w-0 sm:shrink sm:gap-2 sm:px-1",
                                active ? "bg-surface text-fg shadow-[0_1px_3px_rgb(0_0_0/0.12)] dark:bg-surface-3" : "text-fg-2 hover:bg-surface-2/70 hover:text-fg",
                            )}
                        >
                            <section.icon className={cn("size-4.5 shrink-0", active ? "text-(--tone)" : "text-fg-3")} strokeWidth={2.2} aria-hidden="true" />
                            <span className="max-w-full truncate">{t(section.label)}</span>
                        </button>
                    );
                })}
            </div>
        </nav>
    );
}

function PeriodButton({
    label,
    onClick,
    disabled,
    children,
}: {
    label: string;
    onClick: () => void;
    disabled?: boolean;
    children: ReactNode;
}) {
    return (
        <button
            type="button"
            onClick={onClick}
            disabled={disabled}
            aria-label={label}
            className="pressable flex size-10 items-center justify-center rounded-xl text-fg-2 hover:bg-surface-2 hover:text-fg disabled:opacity-30 disabled:hover:bg-transparent"
        >
            {children}
        </button>
    );
}

/** Single-series horizontal bars: magnitude in one hue, values in text ink. */
export function HBars({
    rows,
    empty,
    className,
}: {
    rows: {
        key: string;
        label: string;
        value: number;
        display: string;
        detail?: string;
    }[];
    empty: string;
    className?: string;
}) {
    const max = Math.max(...rows.map((row) => row.value), 1);

    if (rows.length === 0) {
        return (
            <p className={cn("text-footnote text-fg-3", className)}>{empty}</p>
        );
    }

    return (
        <ul className={cn("flex flex-col gap-3", className)}>
            {rows.map((row) => (
                <li key={row.key} className="flex flex-col gap-1.5">
                    <div className="flex items-baseline justify-between gap-3 text-footnote">
                        <span className="text-fg">{row.label}</span>
                        <span className="text-fg tabular-nums">
                            <span className="font-semibold">{row.display}</span>
                            {row.detail && (
                                <span className="ml-2 text-fg-3">
                                    {row.detail}
                                </span>
                            )}
                        </span>
                    </div>
                    <div className="glass-well h-2 overflow-hidden rounded-full">
                        <div
                            className="h-full rounded-full bg-chart-revenue bg-[linear-gradient(180deg,rgb(255_255_255/0.35),transparent_60%)] shadow-[inset_0_-1px_0_rgb(0_0_0/0.08)]"
                            style={{
                                width: `${Math.max(2, (row.value / max) * 100)}%`,
                            }}
                        />
                    </div>
                </li>
            ))}
        </ul>
    );
}

function TurnoverTile({
    turnover,
    className,
}: {
    turnover: Report["turnover"];
    className?: string;
}) {
    const t = useT();
    const locale = useLocale();
    const gel = (tetri: number) => formatGel(tetri, locale);
    const projectedPercent =
        turnover.limit > 0 ? (turnover.projected / turnover.limit) * 100 : 0;
    const warn = turnover.percent >= 80 || projectedPercent >= 100;

    return (
        <GlassPanel gloss className={cn("col-span-2", className)}>
            <PanelHeader
                tone="steel"
                icon={<Landmark />}
                title={t("Turnover :year (1% tax limit)", {
                    year: turnover.year,
                })}
            />
            <p className="mt-4 text-title text-fg tabular-nums">
                {gel(turnover.amount)}
                <span className="text-callout font-normal text-fg-3">
                    {" "}
                    / {gel(turnover.limit)}
                </span>
            </p>
            <div
                className="glass-well mt-3 h-2.5 overflow-hidden rounded-full"
                role="progressbar"
                aria-valuemin={0}
                aria-valuemax={100}
                aria-valuenow={Math.round(turnover.percent)}
                aria-label={t("Share of the yearly limit used")}
            >
                <div
                    className={cn(
                        "h-full rounded-full",
                        warn ? "bg-warning" : "bg-success",
                    )}
                    style={{
                        width: `${Math.min(100, Math.max(1, turnover.percent))}%`,
                    }}
                />
            </div>
            <p className="mt-2 text-footnote text-fg-2">
                {t(
                    ":percent% used. At this pace about :amount by the end of the year.",
                    {
                        percent: turnover.percent,
                        amount: gel(turnover.projected),
                    },
                )}
            </p>
            {warn && (
                <p className="mt-2 flex items-start gap-1.5 text-footnote font-medium text-warning">
                    <CircleAlert
                        className="mt-0.5 size-4 shrink-0"
                        aria-hidden="true"
                    />
                    {t(
                        "You are getting close to the limit. Talk to your accountant.",
                    )}
                </p>
            )}
        </GlassPanel>
    );
}

function NextPayment({
    next,
}: {
    next: NonNullable<Report["fixedCosts"]["next"]>;
}) {
    const t = useT();
    const locale = useLocale();
    const overdue = next.daysLeft < 0;

    return (
        <div
            className={cn(
                "mt-4 flex items-center justify-between gap-3 rounded-2xl p-3",
                overdue ? "bg-danger-soft" : "glass-well",
            )}
        >
            <div className="min-w-0">
                <p className="text-footnote text-fg-3">{t("Next payment")}</p>
                <p className="truncate text-callout font-medium text-fg">
                    {next.name}
                </p>
                <p
                    className={cn(
                        "text-footnote",
                        overdue ? "font-semibold text-danger" : "text-fg-2",
                    )}
                >
                    {dueText(t, next.daysLeft, next.date)}
                </p>
            </div>
            <span className="text-headline text-fg tabular-nums">
                {formatGel(next.amount, locale)}
            </span>
        </div>
    );
}

export function dueText(
    t: (key: string, replacements?: Record<string, string | number>) => string,
    daysLeft: number,
    date: string,
): string {
    if (daysLeft < 0) {
        return t("Overdue by :count days · :date", {
            count: Math.abs(daysLeft),
            date,
        });
    }

    if (daysLeft === 0) {
        return t("Due today");
    }

    if (daysLeft === 1) {
        return t("Due tomorrow");
    }

    return t("In :count days · :date", { count: daysLeft, date });
}
