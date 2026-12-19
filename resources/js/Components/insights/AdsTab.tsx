import { confirmDialog } from "@/Components/ui/Dialogs";
import { router } from "@inertiajs/react";
import {
    ArrowLeft,
    ChevronRight,
    CircleAlert,
    Coins,
    Megaphone,
    MessageCircle,
    MousePointerClick,
    RefreshCw,
    ShoppingBag,
    TrendingUp,
    Unplug,
} from "lucide-react";
import { useId, useState, type ReactNode } from "react";
import { PeriodSwitch } from "@/Components/insights/Reports";
import { GoalPlan, type GoalPlanData } from "@/Components/insights/GoalPlan";
import { ShopTips, type Tips } from "@/Components/insights/ShopTips";
import { Button } from "@/Components/ui/Button";
import {
    GlassPanel,
    PanelHeader,
    ToneDot,
} from "@/Components/ui/Glass";
import { cn } from "@/lib/cn";
import { useLocale, useT } from "@/lib/i18n";
import { formatMoney, localizeCurrency } from "@/lib/money";
import { StatTile } from "@/Pages/Money/Index";
import { ProductThumb } from "@/Pages/Products/Index";

interface AdRow {
    id: number;
    name: string;
    campaign: string | null;
    status: string | null;
    imageUrl: string | null;
    product: { id: number; name: string } | null;
    spend: number;
    impressions: number;
    clicks: number;
    clickRate: number | null;
    engagements: number;
    messages: number;
    costPerMessage: number | null;
    chats: number;
    orders: number;
    revenue: number;
    returnOnSpend: number | null;
}

interface AdReport {
    days: number;
    account: {
        name: string;
        currency: string;
        isDemo: boolean;
        status: string;
        lastError: string | null;
        missingPermissions: string[];
        syncedAt: string | null;
    };
    summary: Omit<
        AdRow,
        "id" | "name" | "campaign" | "status" | "imageUrl" | "product"
    >;
    ads: AdRow[];
    highlights: {
        cheapestMessages: number | null;
        mostInteractions: number | null;
        mostOrders: number | null;
        wasteful: number | null;
    };
    campaigns: {
        name: string;
        ads: number;
        running: boolean;
        spend: number;
        messages: number;
        costPerMessage: number | null;
        orders: number;
        revenue: number;
    }[];
    daily: { date: string; spend: number; messages: number }[];
}

export interface AdsPageProps {
    configured: boolean;
    report: AdReport | null;
    ranges: number[];
    days: number;
    choose: { external_id: string; name: string; currency: string }[] | null;
    tips: Tips;
    plan: GoalPlanData;
}

/**
 * Marketing → Ads: what to do about the shop's products and buyers, with the ads' results in one line above. The full
 * ad numbers, and connecting or disconnecting the account, are behind that line (`#ads`).
 */
export function AdsTab({ data }: { data: AdsPageProps }) {
    const t = useT();
    const { report } = data;
    const [details, setDetails] = useState(
        () => typeof window !== "undefined" && window.location.hash === "#ads",
    );

    const show = (next: boolean) => {
        setDetails(next);
        window.history.replaceState(
            window.history.state,
            "",
            `${window.location.pathname}${window.location.search}${next ? "#ads" : ""}`,
        );
        window.scrollTo({ top: 0 });
    };

    if (details && report) {
        return (
            <div className="enter-fade mt-5 flex flex-col gap-6">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <Button
                        size="sm"
                        variant="ghost"
                        icon={<ArrowLeft />}
                        onClick={() => show(false)}
                    >
                        {t("Back to tips")}
                    </Button>
                    <PeriodSwitch
                        routeName="marketing.ads"
                        days={data.days}
                        options={data.ranges.map((range) => ({
                            value: range,
                            label: t(":count days", { count: range }),
                        }))}
                    />
                </div>
                <AdReportView report={report} />
                <AdLists report={report} />
            </div>
        );
    }

    return (
        <div className="mt-5 flex flex-col gap-6">
            {data.choose && <ChooseAccount accounts={data.choose} />}
            {report && <AdLine report={report} onOpen={() => show(true)} />}
            <GoalPlan plan={data.plan} />
            <ShopTips tips={data.tips} />
            {!report && !data.choose && (
                <ConnectAds configured={data.configured} />
            )}
        </div>
    );
}

/** The ads at a glance: spent, messages, orders. Pressing it opens the rest. */
function AdLine({
    report,
    onOpen,
}: {
    report: AdReport;
    onOpen: () => void;
}) {
    const t = useT();
    const money = useMoney(report.account.currency);
    const { summary, account } = report;
    const broken =
        account.status === "error" || account.missingPermissions.length > 0;

    return (
        <button
            type="button"
            onClick={onOpen}
            className="pressable flex min-h-12 w-full items-center gap-3 rounded-xl bg-surface px-4 py-2.5 text-left shadow-card transition-colors duration-150 hover:bg-surface-2"
        >
            {broken ? (
                <CircleAlert
                    className="size-4.5 shrink-0 text-warning"
                    aria-hidden="true"
                />
            ) : (
                <Megaphone
                    className="size-4.5 shrink-0 text-fg-3"
                    aria-hidden="true"
                />
            )}
            <span className="min-w-0 flex-1 text-footnote text-pretty text-fg-2">
                {broken
                    ? t("Your ad account needs attention.")
                    : t(
                          "Ads, :days days: :spent spent, :messages messages, :orders orders",
                          {
                              days: report.days,
                              spent: money(summary.spend, true),
                              messages: summary.messages,
                              orders: summary.orders,
                          },
                      )}
                {account.isDemo && ` · ${t("Demo numbers")}`}
            </span>
            <ChevronRight
                className="size-4 shrink-0 text-fg-3"
                aria-hidden="true"
            />
        </button>
    );
}

/**
 * One area of a marketing view: a large heading above its panels, so each area reads as its own part of the page.
 * The count shows how many things the area holds; trailing holds an action for the whole area.
 */
function PageSection({
    icon,
    title,
    count,
    description,
    trailing,
    children,
    className,
}: {
    icon: ReactNode;
    title: string;
    count?: number;
    description?: string;
    trailing?: ReactNode;
    children: ReactNode;
    className?: string;
}) {
    const headingId = useId();

    return (
        <section
            aria-labelledby={headingId}
            className={cn("flex min-w-0 flex-col gap-3 sm:gap-4", className)}
        >
            <div className="flex flex-wrap items-end justify-between gap-x-4 gap-y-2">
                <div className="flex min-w-0 items-start gap-3">
                    <span
                        className="glass-well mt-0.5 flex size-9 shrink-0 items-center justify-center rounded-lg text-fg-2 [&_svg]:size-4.5"
                        aria-hidden="true"
                    >
                        {icon}
                    </span>
                    <div className="min-w-0">
                        <h3
                            id={headingId}
                            className="flex flex-wrap items-baseline gap-x-2.5 text-title text-pretty text-fg"
                        >
                            {title}
                            {count !== undefined && (
                                <span className="font-sans text-callout font-semibold text-fg-3 tabular-nums">
                                    {count}
                                </span>
                            )}
                        </h3>
                        {description && (
                            <p className="mt-0.5 max-w-[60ch] text-callout text-pretty text-fg-3">
                                {description}
                            </p>
                        )}
                    </div>
                </div>
                {trailing}
            </div>
            {children}
        </section>
    );
}

/* Connecting ---------------------------------------------------------------------------------------------------- */

function ConnectAds({ configured }: { configured: boolean }) {
    const t = useT();
    const [busy, setBusy] = useState<"connect" | "demo" | null>(null);

    return (
        <section className="flex flex-col gap-3 rounded-xl bg-surface p-4 shadow-card sm:flex-row sm:items-center sm:justify-between sm:p-5">
            <div className="min-w-0">
                <h2 className="text-headline text-pretty text-fg">
                    {t("See which ads bring buyers")}
                </h2>
                <p className="text-footnote text-pretty text-fg-2">
                    {t(
                        "The app only reads your ads. It never changes them or spends money.",
                    )}
                </p>
            </div>
            <div className="flex shrink-0 flex-col gap-2 sm:flex-row">
                {configured && (
                    <Button
                        size="sm"
                        variant="secondary"
                        icon={<Megaphone />}
                        loading={busy === "connect"}
                        disabled={busy !== null}
                        onClick={() => {
                            setBusy("connect");
                            router.post(
                                route("marketing.ads.connect"),
                                {},
                                { onFinish: () => setBusy(null) },
                            );
                        }}
                    >
                        {t("Connect Meta ads")}
                    </Button>
                )}
                <Button
                    size="sm"
                    variant="ghost"
                    loading={busy === "demo"}
                    disabled={busy !== null}
                    onClick={() => {
                        setBusy("demo");
                        router.post(
                            route("marketing.ads.demo"),
                            {},
                            {
                                preserveScroll: true,
                                onFinish: () => setBusy(null),
                            },
                        );
                    }}
                >
                    {t("Try with demo ads")}
                </Button>
            </div>
        </section>
    );
}

function ChooseAccount({
    accounts,
}: {
    accounts: NonNullable<AdsPageProps["choose"]>;
}) {
    const t = useT();
    const [busy, setBusy] = useState<string | null>(null);

    return (
        <GlassPanel className="gap-3">
            <PanelHeader
                tone="blue"
                icon={<Megaphone />}
                title={t("Which ad account is the shop’s?")}
            />
            <ul className="flex flex-col gap-2">
                {accounts.map((account) => (
                    <li key={account.external_id}>
                        <button
                            type="button"
                            disabled={busy !== null}
                            onClick={() => {
                                setBusy(account.external_id);
                                router.post(
                                    route("marketing.ads.choose"),
                                    { account: account.external_id },
                                    { onFinish: () => setBusy(null) },
                                );
                            }}
                            className="glass-well pressable flex w-full items-center gap-3 rounded-xl px-3.5 py-3 text-left transition-colors duration-150 hover:bg-surface-2 disabled:opacity-60"
                        >
                            <span className="min-w-0 flex-1 truncate text-callout font-semibold text-fg">
                                {account.name}
                            </span>
                            <span className="text-footnote text-fg-3">
                                {account.currency}
                            </span>
                        </button>
                    </li>
                ))}
            </ul>
        </GlassPanel>
    );
}

/* Report -------------------------------------------------------------------------------------------------------- */

function useMoney(currency: string) {
    const locale = useLocale();

    return (minor: number, whole = false) =>
        currency === "GEL"
            ? formatMoney(minor, locale, { whole })
            : `${(whole ? Math.round(minor / 100) : minor / 100).toLocaleString(locale === "ka" ? "ka-GE" : "en-US", { maximumFractionDigits: whole ? 0 : 2 })} ${currency}`;
}

/** What each Facebook permission the Ads page asks for is needed for, said plainly. */
const PERMISSION_NEEDS: Record<string, string> = {
    ads_read: "Your ads and their results",
    business_management: "Ad accounts that belong to a Business portfolio",
    pages_show_list: "The Pages your ads run from",
    pages_read_engagement: "Pictures and text of ads that promote a Page post",
};

/** A warning about the connection, with the way to fix it: logging in with Facebook again. */
function Notice({ message, detail }: { message: string; detail?: ReactNode }) {
    const t = useT();
    const [busy, setBusy] = useState(false);

    return (
        <div
            role="status"
            className="flex flex-col gap-3 rounded-xl bg-warning-soft px-4 py-3 text-callout text-pretty text-fg sm:flex-row sm:items-center"
        >
            <span className="flex flex-1 gap-3">
                <CircleAlert
                    className="mt-0.5 size-5 shrink-0 text-warning"
                    aria-hidden="true"
                />
                <span>
                    {message}
                    {detail && (
                        <span className="block text-footnote text-fg-3">
                            {detail}
                        </span>
                    )}
                </span>
            </span>
            <Button
                size="sm"
                variant="secondary"
                icon={<Megaphone />}
                loading={busy}
                className="shrink-0 self-start sm:self-center"
                onClick={() => {
                    setBusy(true);
                    router.post(
                        route("marketing.ads.connect"),
                        {},
                        { onFinish: () => setBusy(false) },
                    );
                }}
            >
                {t("Connect again")}
            </Button>
        </div>
    );
}

function AdReportView({ report }: { report: AdReport }) {
    const t = useT();
    const locale = useLocale();
    const money = useMoney(report.account.currency);
    const gel = (tetri: number) => formatMoney(tetri, locale, { whole: true });
    const { summary, account } = report;
    const [busy, setBusy] = useState<"sync" | "disconnect" | null>(null);

    const synced = account.syncedAt
        ? new Date(account.syncedAt).toLocaleString(
              locale === "ka" ? "ka-GE" : "en-GB",
              {
                  day: "numeric",
                  month: "short",
                  hour: "2-digit",
                  minute: "2-digit",
              },
          )
        : null;

    return (
        <>
            <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <p className="flex flex-wrap items-center gap-x-2 gap-y-1 text-footnote text-fg-3">
                    <span className="font-semibold text-fg-2">
                        {account.name}
                    </span>
                    {account.isDemo && (
                        <span className="rounded-full bg-accent-soft px-2 py-0.5 text-caption font-semibold text-accent">
                            {t("Demo numbers")}
                        </span>
                    )}
                    {synced && (
                        <span>{t("Updated :time", { time: synced })}</span>
                    )}
                </p>
                <div className="flex gap-2">
                    {!account.isDemo && (
                        <Button
                            size="sm"
                            variant="secondary"
                            icon={<RefreshCw />}
                            loading={busy === "sync"}
                            disabled={busy !== null}
                            onClick={() => {
                                setBusy("sync");
                                router.post(
                                    route("marketing.ads.sync"),
                                    {},
                                    {
                                        preserveScroll: true,
                                        onFinish: () => setBusy(null),
                                    },
                                );
                            }}
                        >
                            {t("Update now")}
                        </Button>
                    )}
                    <Button
                        size="sm"
                        variant="ghost"
                        icon={<Unplug />}
                        loading={busy === "disconnect"}
                        disabled={busy !== null}
                        onClick={async () => {
                            if (
                                !(await confirmDialog({
                                    message: account.isDemo
                                        ? t("Remove the demo ads?")
                                        : t(
                                              "Disconnect :name? Its numbers are removed from the app.",
                                              { name: account.name },
                                          ),
                                    confirmLabel: account.isDemo
                                        ? t("Remove demo")
                                        : t("Disconnect"),
                                }))
                            ) {
                                return;
                            }
                            setBusy("disconnect");
                            router.delete(route("marketing.ads.destroy"), {
                                preserveScroll: true,
                                onFinish: () => setBusy(null),
                            });
                        }}
                    >
                        {account.isDemo ? t("Remove demo") : t("Disconnect")}
                    </Button>
                </div>
            </div>

            {account.status === "error" ? (
                <Notice
                    message={t(
                        "Meta stopped sharing the numbers. Connect again to continue.",
                    )}
                    detail={account.lastError}
                />
            ) : (
                account.missingPermissions.length > 0 && (
                    <Notice
                        message={t(
                            "Some permissions were switched off in the Facebook login, so part of your ads cannot be read.",
                        )}
                        detail={
                            <ul className="mt-1 flex flex-col gap-0.5">
                                {account.missingPermissions.map(
                                    (permission) => (
                                        <li key={permission}>
                                            {t(
                                                PERMISSION_NEEDS[permission] ??
                                                    permission,
                                            )}
                                        </li>
                                    ),
                                )}
                            </ul>
                        }
                    />
                )
            )}

            <div className="stat-strip grid-cols-2 lg:grid-cols-4">
                <StatTile
                    tone="steel"
                    icon={<Coins />}
                    label={t("Spent on ads")}
                    value={money(summary.spend, true)}
                    footer={
                        <Hint>
                            {t("Shown :count times", {
                                count: summary.impressions.toLocaleString(),
                            })}
                        </Hint>
                    }
                />
                <StatTile
                    tone="blue"
                    icon={<MessageCircle />}
                    label={t("Messages from ads")}
                    value={String(summary.messages)}
                    footer={
                        <Hint>
                            {summary.costPerMessage !== null
                                ? t(":amount per message", {
                                      amount: money(summary.costPerMessage),
                                  })
                                : t("No messages yet")}
                        </Hint>
                    }
                />
                <StatTile
                    tone="green"
                    icon={<ShoppingBag />}
                    label={t("Orders from ads")}
                    value={String(summary.orders)}
                    footer={
                        <Hint>
                            {t(":amount in sales", {
                                amount: gel(summary.revenue),
                            })}
                        </Hint>
                    }
                />
                <StatTile
                    tone="amber"
                    icon={<TrendingUp />}
                    label={t("Back per 1 spent")}
                    value={
                        summary.returnOnSpend !== null
                            ? formatMoney(
                                  Math.round(summary.returnOnSpend * 100),
                                  locale,
                              )
                            : "—"
                    }
                    valueTone={
                        summary.returnOnSpend !== null &&
                        summary.returnOnSpend < 1
                            ? "text-warning"
                            : undefined
                    }
                    footer={
                        <Hint>
                            {summary.returnOnSpend !== null
                                ? localizeCurrency(
                                      t("Sales for every 1 ₾ of ads"),
                                  )
                                : t(
                                      "Shown when ads are paid in your shop's currency",
                                  )}
                        </Hint>
                    }
                />
            </div>
        </>
    );
}

function AdLists({ report }: { report: AdReport }) {
    const t = useT();
    const locale = useLocale();
    const money = useMoney(report.account.currency);

    return (
        <>
            <PageSection
                icon={<Megaphone />}
                title={t("Ads, best first")}
                count={report.ads.length}
            >
                <GlassPanel as="div">
                    {report.ads.length === 0 ? (
                        <p className="text-footnote text-fg-3">
                            {t("No ads ran in this period.")}
                        </p>
                    ) : (
                        <ol className="-my-3">
                            {report.ads.map((ad, index) => (
                                <li
                                    key={ad.id}
                                    className="flex items-center gap-3 border-t border-separator py-3 first:border-t-0"
                                >
                                    <span className="glass-well flex size-7 shrink-0 items-center justify-center rounded-lg text-footnote font-semibold text-fg-2 tabular-nums">
                                        {index + 1}
                                    </span>
                                    <ProductThumb
                                        url={ad.imageUrl}
                                        name={ad.name}
                                        className="size-11 rounded-lg"
                                    />
                                    <span className="min-w-0 flex-1">
                                        <span className="flex items-center gap-2">
                                            <span className="line-clamp-1 text-callout text-fg">
                                                {ad.name}
                                            </span>
                                            {ad.status === "ACTIVE" && (
                                                <ToneDot
                                                    tone="green"
                                                    className="size-2 shrink-0"
                                                />
                                            )}
                                        </span>
                                        <span className="block truncate text-footnote text-fg-3">
                                            {[ad.campaign, ad.product?.name]
                                                .filter(Boolean)
                                                .join(" · ")}
                                        </span>
                                        <span className="mt-1 flex flex-wrap gap-x-3 gap-y-0.5 text-footnote text-fg-2 tabular-nums md:hidden">
                                            <span>{money(ad.spend, true)}</span>
                                            <span>
                                                {t(":count messages", {
                                                    count: ad.messages,
                                                })}
                                            </span>
                                            <span>
                                                {t(":count orders", {
                                                    count: ad.orders,
                                                })}
                                            </span>
                                        </span>
                                    </span>
                                    <Stat
                                        value={money(ad.spend, true)}
                                        hint={t("spent")}
                                    />
                                    <Stat
                                        value={String(ad.messages)}
                                        hint={
                                            ad.costPerMessage !== null
                                                ? t(":amount each", {
                                                      amount: money(
                                                          ad.costPerMessage,
                                                      ),
                                                  })
                                                : t("messages")
                                        }
                                    />
                                    <Stat
                                        value={String(
                                            ad.clicks.toLocaleString(),
                                        )}
                                        hint={
                                            ad.clickRate !== null
                                                ? t(":rate% tapped", {
                                                      rate: ad.clickRate,
                                                  })
                                                : t("taps")
                                        }
                                    />
                                    <Stat
                                        value={String(ad.orders)}
                                        hint={
                                            ad.orders > 0
                                                ? formatMoney(
                                                      ad.revenue,
                                                      locale,
                                                      {
                                                          whole: true,
                                                      },
                                                  )
                                                : t("Orders")
                                        }
                                        strong={ad.orders > 0}
                                    />
                                </li>
                            ))}
                        </ol>
                    )}
                </GlassPanel>
            </PageSection>

            <div className="grid grid-cols-1 items-start gap-10 sm:gap-12 lg:grid-cols-2 lg:gap-5 *:min-w-0">
                <PageSection
                    icon={<MousePointerClick />}
                    title={t("Spending and messages by day")}
                >
                    <GlassPanel as="div">
                        <DailyBars days={report.daily} money={money} />
                    </GlassPanel>
                </PageSection>

                <PageSection
                    icon={<Megaphone />}
                    title={t("Campaigns")}
                    count={report.campaigns.length}
                >
                    <GlassPanel as="div">
                        {report.campaigns.length === 0 ? (
                            <p className="text-footnote text-fg-3">
                                {t("No ads ran in this period.")}
                            </p>
                        ) : (
                            <ul className="-my-2.5">
                                {report.campaigns.map((campaign) => (
                                    <li
                                        key={campaign.name}
                                        className="flex items-center gap-3 border-t border-separator py-2.5 first:border-t-0"
                                    >
                                        <ToneDot
                                            tone={
                                                campaign.running
                                                    ? "green"
                                                    : "slate"
                                            }
                                            className="size-2 shrink-0"
                                        />
                                        <span className="min-w-0 flex-1">
                                            <span className="line-clamp-1 text-callout text-fg">
                                                {campaign.name}
                                            </span>
                                            <span className="block text-footnote text-fg-3">
                                                {[
                                                    t(":count ads", {
                                                        count: campaign.ads,
                                                    }),
                                                    t(":count messages", {
                                                        count: campaign.messages,
                                                    }),
                                                    t(":count orders", {
                                                        count: campaign.orders,
                                                    }),
                                                ].join(" · ")}
                                            </span>
                                        </span>
                                        <span className="text-callout font-semibold text-fg tabular-nums">
                                            {money(campaign.spend, true)}
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </GlassPanel>
                </PageSection>
            </div>

            <p className="px-1 text-footnote text-pretty text-fg-3">
                {t(
                    "Orders count for an ad when they were placed in a chat the ad started, or by the same buyer within 30 days. Spend and reach come from Meta.",
                )}
            </p>
        </>
    );
}

function Stat({
    value,
    hint,
    strong = false,
}: {
    value: string;
    hint: string;
    strong?: boolean;
}) {
    return (
        <span className="hidden w-24 shrink-0 flex-col items-end md:flex">
            <span
                className={cn(
                    "text-callout font-semibold tabular-nums",
                    strong ? "text-success" : "text-fg",
                )}
            >
                {value}
            </span>
            <span className="truncate text-caption text-fg-3">{hint}</span>
        </span>
    );
}

/** Spend per day as columns, with the day's messages written above; numbers are in the label, never color alone. */
function DailyBars({
    days,
    money,
}: {
    days: AdReport["daily"];
    money: (minor: number, whole?: boolean) => string;
}) {
    const t = useT();
    const max = Math.max(1, ...days.map((day) => day.spend));
    const totalMessages = days.reduce((sum, day) => sum + day.messages, 0);

    return (
        <div className="mt-4">
            <div
                className="flex h-36 items-end gap-px"
                role="img"
                aria-label={days
                    .map(
                        (day) =>
                            `${day.date}: ${money(day.spend)}, ${day.messages}`,
                    )
                    .join("; ")}
            >
                {days.map((day) => (
                    <div
                        key={day.date}
                        title={`${day.date} · ${money(day.spend)} · ${t(":count messages", { count: day.messages })}`}
                        className="min-w-0 flex-1 rounded-t-sm bg-chart-revenue"
                        style={{
                            height: `${Math.max(day.spend > 0 ? 3 : 0, (day.spend / max) * 100)}%`,
                        }}
                    />
                ))}
            </div>
            <div className="mt-1.5 flex justify-between text-caption text-fg-3 tabular-nums">
                <span>{days[0]?.date.slice(5)}</span>
                <span>{days[days.length - 1]?.date.slice(5)}</span>
            </div>
            <p className="mt-3 text-footnote text-fg-2">
                {t(":count messages in this period", { count: totalMessages })}
            </p>
        </div>
    );
}

function Hint({ children }: { children: ReactNode }) {
    return <p className="text-footnote text-fg-3">{children}</p>;
}
