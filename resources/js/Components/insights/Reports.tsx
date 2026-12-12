import { Link, router } from "@inertiajs/react";
import {
    CalendarClock,
    ChevronRight,
    Eye,
    Hourglass,
    MapPin,
    Medal,
    MessageCircle,
    Package,
    PackageMinus,
    Percent,
    Repeat,
    ShoppingBag,
    Sparkles,
    Tags,
    TrendingUp,
    Trophy,
    Undo2,
    UserPlus,
    Users,
    Wallet,
} from "lucide-react";
import type { ReactNode } from "react";
import {
    GlassPanel,
    PanelHeader,
    ToneDot,
    type GlossTone,
} from "@/Components/ui/Glass";
import { SegmentedControl } from "@/Components/ui/SegmentedControl";
import { cn } from "@/lib/cn";
import { useLocale, useT } from "@/lib/i18n";
import { formatMoney } from "@/lib/money";
import { HBars, StatTile } from "@/Pages/Money/Index";
import { ProductThumb } from "@/Pages/Products/Index";

/*
 * The analytics reports, each shown inside its own section: products (Products → Analytics), buyers
 * (Customers → Analytics). Money is only in the props for people who may see it.
 */

export type Segment = "new" | "returning" | "loyal" | "slipping" | "lost";

export interface ProductRef {
    id: number | null;
    name: string;
    category: string | null;
    imageUrl: string | null;
    /** False when the product was deleted: its old sales show by name only. */
    exists: boolean;
}

export interface ProductReport {
    days: number;
    summary: {
        unitsSold: number;
        productsSold: number;
        revenue: number | null;
        profit: number | null;
        returnRate: number;
    };
    bestSellers: (ProductRef & {
        qty: number;
        orders: number;
        revenue: number | null;
        profit: number | null;
    })[];
    margins:
        (ProductRef & { qty: number; profit: number; margin: number })[] | null;
    noCostCount: number | null;
    interest: (ProductRef & {
        views: number;
        chats: number;
        orders: number;
        sold: number;
        conversion: number;
    })[];
    hasWebsiteViews: boolean;
    returns: (ProductRef & { returned: number; sold: number; rate: number })[];
    lowStock: (ProductRef & {
        variantId: number;
        variant: string;
        stock: number;
        soldRecently: number;
        daysLeft: number | null;
    })[];
    unsold: {
        days: number;
        count: number;
        stockValue: number | null;
        items: (ProductRef & {
            stock: number;
            daysSinceSale: number | null;
            stockValue: number | null;
        })[];
    };
    categories: {
        category: string | null;
        qty: number;
        revenue: number | null;
    }[];
}

export interface CustomerReport {
    days: number;
    summary: {
        buyers: number;
        newBuyers: number;
        returningBuyers: number;
        repeatRate: number;
        spentPerBuyer: number | null;
        potential: number;
    };
    segments: { segment: Segment; count: number }[];
    topBuyers: {
        id: number;
        name: string;
        city: string | null;
        orders: number;
        spent: number | null;
    }[];
    months: { key: string; label: string; new: number; returning: number }[];
    cities: { city: string; buyers: number }[];
    rules: { activeDays: number; lostAfterDays: number; loyalOrders: number };
}

/** The period of a report: a page visit, so the numbers come from the server; the default period keeps a clean URL. */
export function PeriodSwitch({
    routeName,
    days,
    options,
    fallback = 30,
}: {
    routeName: string;
    days: number;
    options: { value: number; label: string }[];
    fallback?: number;
}) {
    const t = useT();

    return (
        <div className="glass w-full rounded-xl p-1 sm:w-96">
            <SegmentedControl<string>
                label={t("Period")}
                value={String(days)}
                onChange={(next) =>
                    router.get(
                        route(routeName),
                        Number(next) === fallback ? {} : { days: next },
                        {
                            preserveScroll: true,
                            preserveState: true,
                            replace: true,
                        },
                    )
                }
                options={options.map((option) => ({
                    value: String(option.value),
                    label: option.label,
                }))}
                className="h-10"
            />
        </div>
    );
}

/* Products ------------------------------------------------------------------------------------------------------ */

export function ProductAnalytics({ report }: { report: ProductReport }) {
    const t = useT();
    const locale = useLocale();
    const gel = (tetri: number) => formatMoney(tetri, locale);
    const withMoney = report.summary.revenue !== null;
    const percent = (value: number) =>
        `${value.toLocaleString(locale === "ka" ? "ka-GE" : "en-US")}%`;

    return (
        <div className="flex flex-col gap-4 sm:gap-5">
            <div
                className={cn(
                    "stat-strip grid-cols-2",
                    withMoney ? "lg:grid-cols-4" : "lg:grid-cols-3",
                )}
            >
                <StatTile
                    tone="blue"
                    icon={<ShoppingBag />}
                    label={t("Items sold")}
                    value={String(report.summary.unitsSold)}
                    footer={
                        <Hint>
                            {t(":count different products", {
                                count: report.summary.productsSold,
                            })}
                        </Hint>
                    }
                />
                {withMoney && (
                    <StatTile
                        tone="steel"
                        icon={<TrendingUp />}
                        label={t("Revenue from items")}
                        value={formatMoney(report.summary.revenue ?? 0, locale, {
                            whole: true,
                        })}
                        footer={<Hint>{t("Before order discounts")}</Hint>}
                    />
                )}
                {withMoney && (
                    <StatTile
                        tone="green"
                        icon={<Wallet />}
                        label={t("Profit on items")}
                        value={formatMoney(report.summary.profit ?? 0, locale, {
                            whole: true,
                        })}
                        footer={<Hint>{t("Price minus cost price")}</Hint>}
                    />
                )}
                {!withMoney && (
                    <StatTile
                        tone="green"
                        icon={<Package />}
                        label={t("Products sold")}
                        value={String(report.summary.productsSold)}
                    />
                )}
                <StatTile
                    tone="rose"
                    icon={<Undo2 />}
                    label={t("Items returned")}
                    value={percent(report.summary.returnRate)}
                    valueTone={
                        report.summary.returnRate >= 15
                            ? "text-warning"
                            : undefined
                    }
                    footer={<Hint>{t("of items sent")}</Hint>}
                />
            </div>

            <div className="grid grid-cols-1 gap-4 sm:gap-5 md:grid-cols-2 md:items-start [&>*]:min-w-0">
                <GlassPanel>
                    <PanelHeader
                        tone="amber"
                        icon={<Trophy />}
                        title={t("Best sellers")}
                    />
                    <ProductList
                        empty={t("Nothing sold in this period.")}
                        rows={report.bestSellers.map((row, index) => ({
                            key: `${row.id ?? row.name}`,
                            product: row,
                            rank: index + 1,
                            detail: [
                                t(":count sold", { count: row.qty }),
                                row.revenue !== null ? gel(row.revenue) : null,
                            ]
                                .filter(Boolean)
                                .join(" · "),
                            value:
                                row.profit !== null
                                    ? gel(row.profit)
                                    : String(row.qty),
                            valueHint:
                                row.profit !== null ? t("profit") : t("sold"),
                        }))}
                    />
                </GlassPanel>

                <GlassPanel>
                    <PanelHeader
                        tone="blue"
                        icon={<Tags />}
                        title={t("Sales by category")}
                    />
                    <HBars
                        className="mt-5"
                        rows={report.categories.map((row) => ({
                            key: row.category ?? "-",
                            label: row.category ?? t("No category"),
                            value: row.revenue ?? row.qty,
                            display:
                                row.revenue !== null
                                    ? gel(row.revenue)
                                    : t(":count sold", { count: row.qty }),
                            detail:
                                row.revenue !== null
                                    ? t(":count sold", { count: row.qty })
                                    : undefined,
                        }))}
                        empty={t("Nothing sold in this period.")}
                    />
                </GlassPanel>

                {report.margins && (
                    <GlassPanel>
                        <PanelHeader
                            tone="green"
                            icon={<Percent />}
                            title={t("Highest profit margins")}
                        />
                        <ProductList
                            empty={t(
                                "Nothing sold with a cost price in this period.",
                            )}
                            rows={report.margins.map((row) => ({
                                key: `${row.id ?? row.name}`,
                                product: row,
                                detail: t(":count sold · :amount profit", {
                                    count: row.qty,
                                    amount: gel(row.profit),
                                }),
                                value: percent(row.margin),
                                valueHint: t("margin"),
                            }))}
                        />
                        {(report.noCostCount ?? 0) > 0 && (
                            <Note>
                                {t(
                                    ":count products have no cost price, so their margin is unknown.",
                                    { count: report.noCostCount ?? 0 },
                                )}{" "}
                                <Link
                                    prefetch
                                    href={route("products.index")}
                                    className="hit-area font-semibold text-accent hover:underline"
                                >
                                    {t("Add cost prices")}
                                </Link>
                            </Note>
                        )}
                    </GlassPanel>
                )}

                {/* Empty, it keeps its own height instead of stretching to the panel beside it. */}
                <GlassPanel
                    className={cn(
                        report.interest.length === 0 && "md:self-start",
                    )}
                >
                    <PanelHeader
                        tone="teal"
                        icon={<Eye />}
                        title={t("Lots of interest, few sales")}
                    />
                    <ProductList
                        empty={t(
                            "No product stands out: what people look at, they also buy.",
                        )}
                        rows={report.interest.map((row) => ({
                            key: `${row.id}`,
                            product: row,
                            detail: (
                                <span className="inline-flex flex-wrap items-center gap-x-2.5">
                                    {row.views > 0 && (
                                        <span className="inline-flex items-center gap-1">
                                            <Eye
                                                className="size-3.5"
                                                aria-hidden="true"
                                            />
                                            {t(":count views", {
                                                count: row.views,
                                            })}
                                        </span>
                                    )}
                                    {row.chats > 0 && (
                                        <span className="inline-flex items-center gap-1">
                                            <MessageCircle
                                                className="size-3.5"
                                                aria-hidden="true"
                                            />
                                            {t(":count chats", {
                                                count: row.chats,
                                            })}
                                        </span>
                                    )}
                                </span>
                            ),
                            value: String(row.orders),
                            valueHint: t("Orders"),
                        }))}
                    />
                    <Note>
                        {report.hasWebsiteViews
                            ? t(
                                  "Views on your website and chats that asked about the product. Often a better photo, price or answer helps.",
                              )
                            : t(
                                  "Counts chats that asked about the product. Website views are added once your website has visitors.",
                              )}
                    </Note>
                </GlassPanel>

                <GlassPanel className={cn(!report.margins && "md:col-span-2")}>
                    <PanelHeader
                        tone="amber"
                        icon={<PackageMinus />}
                        title={t("Running low")}
                    />
                    <ProductList
                        empty={t("Nothing is running low.")}
                        rows={report.lowStock.map((row) => ({
                            key: `${row.variantId}`,
                            product: row,
                            detail: [
                                row.variant || null,
                                row.soldRecently > 0
                                    ? t(":count sold in 30 days", {
                                          count: row.soldRecently,
                                      })
                                    : t("No recent sales"),
                            ]
                                .filter(Boolean)
                                .join(" · "),
                            value:
                                row.stock === 0
                                    ? t("Sold out")
                                    : t(":count left", { count: row.stock }),
                            valueTone:
                                row.stock === 0
                                    ? "text-danger"
                                    : row.daysLeft !== null && row.daysLeft <= 7
                                      ? "text-warning"
                                      : undefined,
                            valueHint:
                                row.daysLeft !== null
                                    ? t("≈ :count days", {
                                          count: row.daysLeft,
                                      })
                                    : undefined,
                        }))}
                    />
                </GlassPanel>

                <GlassPanel>
                    <PanelHeader
                        tone="rose"
                        icon={<Undo2 />}
                        title={t("Returned most")}
                    />
                    <ProductList
                        empty={t("No returns in this period.")}
                        rows={report.returns.map((row) => ({
                            key: `${row.id}`,
                            product: row,
                            detail: t(":returned returned of :total sent", {
                                returned: row.returned,
                                total: row.returned + row.sold,
                            }),
                            value: percent(row.rate),
                            valueTone:
                                row.rate >= 20 ? "text-warning" : undefined,
                            valueHint: t("returned"),
                        }))}
                    />
                </GlassPanel>

                <GlassPanel className="md:col-span-2">
                    <PanelHeader
                        tone="slate"
                        icon={<Hourglass />}
                        title={t("Not sold in :count days", {
                            count: report.unsold.days,
                        })}
                        trailing={
                            report.unsold.stockValue !== null &&
                            report.unsold.count > 0 ? (
                                <span className="text-footnote text-fg-2">
                                    {t(":amount in stock at cost", {
                                        amount: gel(report.unsold.stockValue),
                                    })}
                                </span>
                            ) : undefined
                        }
                    />
                    <ProductList
                        columns
                        empty={t("Everything in stock sold lately.")}
                        rows={report.unsold.items.map((row) => ({
                            key: `${row.id}`,
                            product: row,
                            detail:
                                row.daysSinceSale !== null
                                    ? t("Last sold :count days ago", {
                                          count: row.daysSinceSale,
                                      })
                                    : t("Never sold"),
                            value: t(":count in stock", { count: row.stock }),
                            valueHint:
                                row.stockValue !== null
                                    ? gel(row.stockValue)
                                    : undefined,
                        }))}
                    />
                    {report.unsold.count > report.unsold.items.length && (
                        <Note>
                            {t("And :count more.", {
                                count:
                                    report.unsold.count -
                                    report.unsold.items.length,
                            })}
                        </Note>
                    )}
                    {report.unsold.count > 0 && (
                        <Note>
                            {t(
                                "A promotion or a new post can move them, or skip them in your next purchase.",
                            )}
                        </Note>
                    )}
                </GlassPanel>
            </div>

            <p className="mt-3 px-1 text-footnote text-pretty text-fg-3">
                {t(
                    "Sold counts orders taken in the period, except cancelled and returned ones. Open orders count too.",
                )}
            </p>
        </div>
    );
}

interface ProductRow {
    key: string;
    product: ProductRef;
    rank?: number;
    detail: ReactNode;
    value: string;
    valueHint?: string;
    valueTone?: string;
}

/** A ranked or plain list of products: photo, name (a link while the product exists), a detail line and one number. */
function ProductList({
    rows,
    empty,
    columns = false,
}: {
    rows: ProductRow[];
    empty: string;
    columns?: boolean;
}) {
    if (rows.length === 0) {
        return <p className="mt-5 text-footnote text-fg-3">{empty}</p>;
    }

    return (
        <ol
            className={cn(
                "mt-3 grid grid-cols-1",
                columns && "md:grid-cols-2 md:gap-x-8",
            )}
        >
            {rows.map((row) => {
                const name = (
                    <span className="line-clamp-2 text-callout text-fg">
                        {row.product.name}
                    </span>
                );

                return (
                    <li
                        key={row.key}
                        className={cn(
                            "flex items-center gap-3 border-t border-separator py-2.5 first:border-t-0",
                            columns && "md:[&:nth-child(2)]:border-t-0",
                        )}
                    >
                        {row.rank !== undefined && (
                            <span className="glass-well flex size-7 shrink-0 items-center justify-center rounded-lg text-footnote font-semibold text-fg-2 tabular-nums">
                                {row.rank}
                            </span>
                        )}
                        <ProductThumb
                            url={row.product.imageUrl}
                            name={row.product.name}
                            className="size-10 rounded-lg"
                        />
                        <span className="min-w-0 flex-1">
                            {row.product.exists && row.product.id !== null ? (
                                <Link
                                    prefetch
                                    href={route(
                                        "products.edit",
                                        row.product.id,
                                    )}
                                    className="hover:underline"
                                >
                                    {name}
                                </Link>
                            ) : (
                                name
                            )}
                            <span className="block text-footnote text-fg-3">
                                {row.detail}
                            </span>
                        </span>
                        <span className="flex shrink-0 flex-col items-end">
                            <span
                                className={cn(
                                    "text-callout font-semibold text-fg tabular-nums",
                                    row.valueTone,
                                )}
                            >
                                {row.value}
                            </span>
                            {row.valueHint && (
                                <span className="text-caption text-fg-3">
                                    {row.valueHint}
                                </span>
                            )}
                        </span>
                    </li>
                );
            })}
        </ol>
    );
}

/* Customers ----------------------------------------------------------------------------------------------------- */

export const SEGMENTS: Record<Segment, { label: string; tone: GlossTone }> = {
    new: { label: "New", tone: "blue" },
    returning: { label: "Returning", tone: "teal" },
    loyal: { label: "Loyal", tone: "green" },
    slipping: { label: "Slipping away", tone: "amber" },
    lost: { label: "Lost", tone: "slate" },
};

export function CustomerAnalytics({ report }: { report: CustomerReport }) {
    const t = useT();
    const locale = useLocale();
    const gel = (tetri: number) => formatMoney(tetri, locale);
    const { rules } = report;

    const hints: Record<Segment, string> = {
        new: t("One order in the last :days days", { days: rules.activeDays }),
        returning: t("Came back for another order lately"),
        loyal: t(":count+ orders, the last one recent", {
            count: rules.loyalOrders,
        }),
        slipping: t("No order for :from–:to days: a good time to remind them", {
            from: rules.activeDays,
            to: rules.lostAfterDays,
        }),
        lost: t("No order for over :days days", { days: rules.lostAfterDays }),
    };

    return (
        <div className="flex flex-col gap-4 sm:gap-5">
            <div className="stat-strip grid-cols-2 lg:grid-cols-4">
                <StatTile
                    tone="blue"
                    icon={<Users />}
                    label={t("Buyers")}
                    value={String(report.summary.buyers)}
                    footer={<Hint>{t("Ordered in this period")}</Hint>}
                />
                <StatTile
                    tone="green"
                    icon={<UserPlus />}
                    label={t("First-time buyers")}
                    value={String(report.summary.newBuyers)}
                    footer={
                        <Hint>
                            {t(":count bought before", {
                                count: report.summary.returningBuyers,
                            })}
                        </Hint>
                    }
                />
                <StatTile
                    tone="teal"
                    icon={<Repeat />}
                    label={t("Buy again")}
                    value={`${report.summary.repeatRate.toLocaleString(locale === "ka" ? "ka-GE" : "en-US")}%`}
                    footer={
                        <Hint>{t("of all buyers ordered twice or more")}</Hint>
                    }
                />
                {report.summary.spentPerBuyer !== null ? (
                    <StatTile
                        tone="steel"
                        icon={<Wallet />}
                        label={t("Spent per buyer")}
                        value={formatMoney(report.summary.spentPerBuyer, locale, {
                            whole: true,
                        })}
                        footer={<Hint>{t("In this period")}</Hint>}
                    />
                ) : (
                    <StatTile
                        tone="amber"
                        icon={<Sparkles />}
                        label={t("Potential customers")}
                        value={String(report.summary.potential)}
                        footer={<Hint>{t("Wrote but haven't bought")}</Hint>}
                    />
                )}
            </div>

            <div className="grid grid-cols-1 gap-4 sm:gap-5 md:grid-cols-2 md:items-start [&>*]:min-w-0">
                <GlassPanel>
                    <PanelHeader
                        tone="green"
                        icon={<Users />}
                        title={t("Customer groups")}
                    />
                    <ul className="mt-4 flex flex-col gap-2">
                        {report.segments.map((row) => (
                            <li key={row.segment}>
                                <Link
                                    prefetch
                                    href={route("customers.index", {
                                        segment: row.segment,
                                    })}
                                    className="glass-well pressable group flex items-center gap-3 rounded-xl px-3.5 py-3 transition-colors duration-150 hover:bg-surface-2"
                                >
                                    <ToneDot
                                        tone={SEGMENTS[row.segment].tone}
                                        className="size-2.5"
                                    />
                                    <span className="min-w-0 flex-1">
                                        <span className="block text-callout font-semibold text-fg">
                                            {t(SEGMENTS[row.segment].label)}
                                        </span>
                                        <span className="block text-footnote text-pretty text-fg-3">
                                            {hints[row.segment]}
                                        </span>
                                    </span>
                                    <span className="text-headline text-fg tabular-nums">
                                        {row.count}
                                    </span>
                                    <ChevronRight
                                        className="size-4 shrink-0 text-fg-3 transition-transform duration-150 group-hover:translate-x-0.5"
                                        aria-hidden="true"
                                    />
                                </Link>
                            </li>
                        ))}
                    </ul>
                </GlassPanel>

                <div className="flex flex-col gap-4 sm:gap-5">
                    <GlassPanel>
                        <PanelHeader
                            tone="blue"
                            icon={<CalendarClock />}
                            title={t("Buyers by month")}
                        />
                        <MonthBars months={report.months} />
                    </GlassPanel>

                    <GlassPanel>
                        <PanelHeader
                            tone="rose"
                            icon={<MapPin />}
                            title={t("Where buyers live")}
                        />
                        <HBars
                            className="mt-5"
                            rows={report.cities.map((row) => ({
                                key: row.city,
                                label: row.city,
                                value: row.buyers,
                                display: String(row.buyers),
                            }))}
                            empty={t("No cities on orders in this period.")}
                        />
                    </GlassPanel>
                </div>

                <GlassPanel className="md:col-span-2">
                    <PanelHeader
                        tone="amber"
                        icon={<Medal />}
                        title={t("Top buyers")}
                    />
                    {report.topBuyers.length === 0 ? (
                        <p className="mt-5 text-footnote text-fg-3">
                            {t("No orders in this period.")}
                        </p>
                    ) : (
                        <ol className="mt-3 grid grid-cols-1 md:grid-cols-2 md:gap-x-8">
                            {report.topBuyers.map((buyer, index) => (
                                <li
                                    key={buyer.id}
                                    className="border-t border-separator first:border-t-0 md:[&:nth-child(2)]:border-t-0"
                                >
                                    <Link
                                        prefetch
                                        href={route("customers.show", buyer.id)}
                                        className="group flex items-center gap-3 py-2.5"
                                    >
                                        <span className="glass-well flex size-7 shrink-0 items-center justify-center rounded-lg text-footnote font-semibold text-fg-2 tabular-nums">
                                            {index + 1}
                                        </span>
                                        <span className="min-w-0 flex-1">
                                            <span className="block truncate text-callout text-fg group-hover:underline">
                                                {buyer.name}
                                            </span>
                                            <span className="block text-footnote text-fg-3">
                                                {[
                                                    t(":count orders", {
                                                        count: buyer.orders,
                                                    }),
                                                    buyer.city,
                                                ]
                                                    .filter(Boolean)
                                                    .join(" · ")}
                                            </span>
                                        </span>
                                        {buyer.spent !== null && (
                                            <span className="text-callout font-semibold text-fg tabular-nums">
                                                {gel(buyer.spent)}
                                            </span>
                                        )}
                                    </Link>
                                </li>
                            ))}
                        </ol>
                    )}
                </GlassPanel>
            </div>

            <p className="mt-3 px-1 text-footnote text-pretty text-fg-3">
                {t(
                    "A purchase is an order that was not cancelled or returned. Groups look at every order a buyer ever made.",
                )}
            </p>
        </div>
    );
}

/** First-time and returning buyers per month as stacked columns; numbers are written out, never color alone. */
function MonthBars({ months }: { months: CustomerReport["months"] }) {
    const t = useT();
    const max = Math.max(
        1,
        ...months.map((month) => month.new + month.returning),
    );

    return (
        <div className="mt-4">
            <div
                className="flex h-36 items-end gap-2 sm:gap-3"
                role="img"
                aria-label={months
                    .map(
                        (month) =>
                            `${month.label}: ${month.new} + ${month.returning}`,
                    )
                    .join(", ")}
            >
                {months.map((month) => {
                    const total = month.new + month.returning;

                    return (
                        <div
                            key={month.key}
                            className="flex h-full min-w-0 flex-1 flex-col items-center justify-end gap-1"
                        >
                            <span className="text-caption font-semibold text-fg-2 tabular-nums">
                                {total}
                            </span>
                            <div
                                className="flex w-full max-w-10 flex-col-reverse overflow-hidden rounded-lg"
                                style={{
                                    height: `${Math.max(3, (total / max) * 100)}%`,
                                }}
                            >
                                <div
                                    className="bg-chart-profit"
                                    style={{ flexGrow: month.new }}
                                />
                                <div
                                    className="bg-chart-revenue"
                                    style={{ flexGrow: month.returning }}
                                />
                            </div>
                        </div>
                    );
                })}
            </div>
            <div className="mt-1.5 flex gap-2 sm:gap-3">
                {months.map((month) => (
                    <span
                        key={month.key}
                        className="min-w-0 flex-1 truncate text-center text-caption text-fg-3"
                    >
                        {month.label}
                    </span>
                ))}
            </div>
            <div className="mt-3 flex flex-wrap gap-x-4 gap-y-1 text-footnote text-fg-2">
                <span className="inline-flex items-center gap-1.5">
                    <span
                        className="size-2.5 rounded-sm bg-chart-profit"
                        aria-hidden="true"
                    />
                    {t("First-time")}
                </span>
                <span className="inline-flex items-center gap-1.5">
                    <span
                        className="size-2.5 rounded-sm bg-chart-revenue"
                        aria-hidden="true"
                    />
                    {t("Bought before")}
                </span>
            </div>
        </div>
    );
}

/* Shared -------------------------------------------------------------------------------------------------------- */

function Hint({ children }: { children: ReactNode }) {
    return <p className="text-footnote text-fg-3">{children}</p>;
}

function Note({ children }: { children: ReactNode }) {
    return (
        <p className="mt-3 text-footnote text-pretty text-fg-3">{children}</p>
    );
}
