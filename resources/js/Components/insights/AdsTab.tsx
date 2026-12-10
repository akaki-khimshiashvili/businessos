import { Link, router } from "@inertiajs/react";
import {
    ArrowRight,
    ArrowUpRight,
    Ban,
    ChartColumn,
    ChevronDown,
    Clapperboard,
    CircleAlert,
    CircleCheck,
    Coins,
    Flame,
    Languages,
    Lightbulb,
    ListChecks,
    Megaphone,
    MessageCircle,
    MousePointerClick,
    RefreshCw,
    ShoppingBag,
    Share2,
    Sparkles,
    Tag,
    TrendingUp,
    Trophy,
    Unplug,
    Users,
} from "lucide-react";
import { useEffect, useRef, useState, type ReactNode } from "react";
import { Button } from "@/Components/ui/Button";
import { EmptyState } from "@/Components/ui/EmptyState";
import { SegmentedControl } from "@/Components/ui/SegmentedControl";
import {
    GlassPanel,
    PanelHeader,
    ToneDot,
    type GlossTone,
} from "@/Components/ui/Glass";
import { cn } from "@/lib/cn";
import { useLocale, useT } from "@/lib/i18n";
import { formatMoney, localizeCurrency } from "@/lib/money";
import {
    AdvisorGoal,
    CampaignPlans,
    ContentPlan,
    PageSection,
    WorkedCards,
    type AdviceItem,
    type AdviceKind,
    type AdvisorSettings,
    type CampaignPlan,
    type ContentIdea,
} from "@/Components/insights/MarketingAdvisor";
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
    /** The advice talks about profit and margins: hidden from staff without money access. */
    adviceHidden?: boolean;
    advice: {
        /** The main diagnosis: where the shop loses the most sales right now (AI only). */
        summary: string | null;
        /** The language the advice is shown in: the page's, or the one it was written in while it is translated. */
        locale: string;
        /** It is being put into the page's language in the background; the page looks again until it is. */
        translating: boolean;
        items: AdviceItem[];
        worked?: { title: string; evidence: string }[];
        notWorking?: { title: string; evidence: string; fix: string }[];
        campaigns?: CampaignPlan[];
        contentPlan?: ContentIdea[];
        source: "ai" | "rules";
        generatedAt: string;
        canRefresh: boolean;
        /** AI advice the owner may still ask for this month. */
        left: number;
        limit: number;
    } | null;
    advisorSettings?: AdvisorSettings | null;
}

const KINDS: Record<AdviceKind, { label: string; icon: ReactNode }> = {
    ads: { label: "Ads", icon: <Megaphone /> },
    content: { label: "Posts", icon: <Clapperboard /> },
    offer: { label: "Offers", icon: <Tag /> },
    sell: { label: "Selling", icon: <MessageCircle /> },
    customers: { label: "Buyers", icon: <Users /> },
    channel: { label: "Channels", icon: <Share2 /> },
};

type AdsView = "overview" | "advice" | "plans" | "ads";

/** The view in the address (`#advice`), so a refresh or a shared link opens the same view. */
function viewFromHash(views: AdsView[], fallback: AdsView): AdsView {
    if (typeof window === "undefined") {
        return fallback;
    }
    const hash = window.location.hash.replace(/^#/, "");

    return views.find((view) => view === hash) ?? fallback;
}

/**
 * The shop's Meta ads: what they cost and what they brought (messages, then orders from those chats), the ads worth a
 * look, and the AI's advice on what to do next, in views. Without an ad account: connect one, or try it with demo ads.
 */
export function AdsTab({ data }: { data: AdsPageProps }) {
    const t = useT();
    const locale = useLocale();
    const { report } = data;
    const advice = useAdviceWriting(data.advice, report !== null);
    const switcher = useRef<HTMLDivElement>(null);

    const views: AdsView[] = [
        ...(report ? (["overview"] as const) : []),
        ...(data.adviceHidden ? [] : (["advice", "plans"] as const)),
        ...(report ? (["ads"] as const) : []),
    ];
    const fallback: AdsView = views[0] ?? "overview";
    const [chosen, setChosen] = useState<AdsView>(() =>
        viewFromHash(views, fallback),
    );
    const view = views.includes(chosen) ? chosen : fallback;

    const show = (next: AdsView) => {
        setChosen(next);
        window.history.replaceState(
            window.history.state,
            "",
            `${window.location.pathname}${window.location.search}${next === "overview" ? "" : `#${next}`}`,
        );
        const top = switcher.current?.getBoundingClientRect().top ?? 0;
        if (top < 0) {
            switcher.current?.scrollIntoView({ block: "start" });
        }
    };

    const labels: Record<AdsView, string> = {
        overview: t("Overview"),
        advice: t("Advice"),
        plans: t("Plans"),
        ads: t("Your ads"),
    };

    return (
        <div className="flex flex-col">
            <div className="flex flex-col gap-4 sm:gap-5">
                {data.choose && <ChooseAccount accounts={data.choose} />}
                {!report && !data.choose && (
                    <ConnectAds configured={data.configured} />
                )}
            </div>

            {views.length > 1 && (
                <div ref={switcher} className="mt-5 scroll-mt-4">
                    <SegmentedControl
                        className="mb-5 w-full sm:w-auto"
                        label={t("View")}
                        value={view}
                        onChange={show}
                        options={views.map((value) => ({
                            value,
                            label: labels[value],
                        }))}
                    />
                </div>
            )}

            {data.advice && view !== "ads" && (
                <AdviceLanguageNote
                    translating={advice.translating}
                    otherLanguage={data.advice.locale !== locale}
                />
            )}

            <div
                key={view}
                className={cn("enter-fade", views.length <= 1 && "mt-5")}
            >
                {view === "overview" && report && (
                    <>
                        <ViewHeading
                            title={t("Overview")}
                            description={t(
                                "How your ads did in this period, at a glance.",
                            )}
                        />
                        <div className="flex flex-col gap-10 sm:gap-12">
                            <PageSection
                                icon={<ChartColumn />}
                                title={t("Results")}
                            >
                                <AdReportView report={report} />
                            </PageSection>
                            <AdHighlights report={report} />
                            {!data.adviceHidden && (
                                <OverviewAdvice
                                    advice={data.advice}
                                    writing={advice.writing}
                                    onOpenAdvice={() => show("advice")}
                                />
                            )}
                        </div>
                    </>
                )}
                {view === "advice" && (
                    <AdviceView
                        advice={data.advice}
                        settings={data.advisorSettings ?? null}
                        state={advice}
                    />
                )}
                {view === "plans" && (
                    <PlansView
                        advice={data.advice}
                        writing={advice.writing}
                        onOpenAdvice={() => show("advice")}
                    />
                )}
                {view === "ads" && report && (
                    <>
                        <ViewHeading
                            title={t("Your ads")}
                            description={t(
                                "Every ad and campaign, with what it cost and what it brought.",
                            )}
                        />
                        <div className="flex flex-col gap-10 sm:gap-12">
                            <AdLists report={report} />
                        </div>
                    </>
                )}
            </div>
        </div>
    );
}

/* Connecting ---------------------------------------------------------------------------------------------------- */

function ConnectAds({ configured }: { configured: boolean }) {
    const t = useT();
    const [busy, setBusy] = useState<"connect" | "demo" | null>(null);

    return (
        <GlassPanel className="gap-4">
            <PanelHeader
                tone="blue"
                icon={<Megaphone />}
                title={t("See which ads bring buyers")}
            />
            <ul className="flex flex-col gap-2 text-callout text-pretty text-fg-2">
                <li className="flex gap-2.5">
                    <ToneDot tone="blue" className="mt-2 size-2" />
                    {t(
                        "What each Facebook and Instagram ad cost, and how many people wrote to you from it.",
                    )}
                </li>
                <li className="flex gap-2.5">
                    <ToneDot tone="green" className="mt-2 size-2" />
                    {t(
                        "Which ads led to real orders: the app follows the chats an ad started.",
                    )}
                </li>
                <li className="flex gap-2.5">
                    <ToneDot tone="amber" className="mt-2 size-2" />
                    {t(
                        "Advice on which ads to stop, which to give more money, and what to advertise next.",
                    )}
                </li>
            </ul>
            <p className="text-footnote text-pretty text-fg-3">
                {t(
                    "The app only reads your ads. It never changes them or spends money.",
                )}
            </p>
            <div className="flex flex-col gap-2 sm:flex-row">
                {configured && (
                    <Button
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
                    variant="secondary"
                    icon={<Sparkles />}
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
        </GlassPanel>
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
                        onClick={() => {
                            if (
                                !window.confirm(
                                    account.isDemo
                                        ? t("Remove the demo ads?")
                                        : t(
                                              "Disconnect :name? Its numbers are removed from the app.",
                                              { name: account.name },
                                          ),
                                )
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

function AdHighlights({ report }: { report: AdReport }) {
    const t = useT();
    const locale = useLocale();
    const money = useMoney(report.account.currency);
    const byId = new Map(report.ads.map((ad) => [ad.id, ad]));

    const highlights: {
        key: string;
        ad: AdRow | undefined;
        tone: GlossTone;
        icon: ReactNode;
        title: string;
        detail: (ad: AdRow) => string;
    }[] = [
        {
            key: "orders",
            ad: byId.get(report.highlights.mostOrders ?? -1),
            tone: "green",
            icon: <Trophy />,
            title: t("Most orders"),
            detail: (ad) =>
                t(":count orders · :amount", {
                    count: ad.orders,
                    amount: formatMoney(ad.revenue, locale, { whole: true }),
                }),
        },
        {
            key: "cheap",
            ad: byId.get(report.highlights.cheapestMessages ?? -1),
            tone: "blue",
            icon: <MessageCircle />,
            title: t("Cheapest messages"),
            detail: (ad) =>
                t(":amount per message", {
                    amount: money(ad.costPerMessage ?? 0),
                }),
        },
        {
            key: "busy",
            ad: byId.get(report.highlights.mostInteractions ?? -1),
            tone: "teal",
            icon: <Flame />,
            title: t("Most interactions"),
            detail: (ad) =>
                t(":count likes, comments and taps", {
                    count: (
                        ad.engagements +
                        ad.clicks +
                        ad.messages
                    ).toLocaleString(),
                }),
        },
        {
            key: "waste",
            ad: byId.get(report.highlights.wasteful ?? -1),
            tone: "rose",
            icon: <Ban />,
            title: t("Spending without orders"),
            detail: (ad) =>
                t(":amount spent, no orders", {
                    amount: money(ad.spend, true),
                }),
        },
    ];

    if (!highlights.some((item) => item.ad)) {
        return null;
    }

    return (
        <PageSection icon={<Trophy />} title={t("Standout ads")}>
            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 sm:gap-5 lg:grid-cols-4">
                {highlights.map(
                    (item) =>
                        item.ad && (
                            <GlassPanel key={item.key} className="gap-3">
                                <PanelHeader
                                    tone={item.tone}
                                    icon={item.icon}
                                    title={item.title}
                                />
                                <div className="flex items-center gap-3">
                                    <ProductThumb
                                        url={item.ad.imageUrl}
                                        name={item.ad.name}
                                        className="size-12 rounded-lg"
                                    />
                                    <span className="min-w-0 flex-1">
                                        <span className="line-clamp-2 text-callout font-semibold text-fg">
                                            {item.ad.name}
                                        </span>
                                        <span className="block text-footnote text-fg-3">
                                            {item.detail(item.ad)}
                                        </span>
                                    </span>
                                </div>
                            </GlassPanel>
                        ),
                )}
            </div>
        </PageSection>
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
                                                : t("orders")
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

/* Advice -------------------------------------------------------------------------------------------------------- */

/** Writing new advice happens in the background: lives in AdsTab so it survives switching views. */
function useAdviceWriting(advice: AdsPageProps["advice"], expected: boolean) {
    const [waitingSince, setWaitingSince] = useState<string | null>(null);
    const [gaveUp, setGaveUp] = useState(false);
    const [busy, setBusy] = useState(false);
    // Ads were just added and their first advice is still being written: wait for it like after pressing "New advice".
    const awaitingFirst = expected && advice === null && !gaveUp;
    const writing =
        awaitingFirst ||
        (waitingSince !== null && (advice?.generatedAt ?? "") === waitingSince);

    // New advice is written in the background: look again every few seconds until it is there (at most a minute).
    useEffect(() => {
        if (!writing) {
            return;
        }
        const poll = window.setInterval(
            () => router.reload({ only: ["ads"] }),
            4000,
        );
        const giveUp = window.setTimeout(() => {
            window.clearInterval(poll);
            setWaitingSince(null);
            setGaveUp(true);
        }, 60000);

        return () => {
            window.clearInterval(poll);
            window.clearTimeout(giveUp);
        };
    }, [writing]);

    // Advice written in the other language is translated in the background: look again until it is (at most 2.5 minutes).
    const translating = !writing && (advice?.translating ?? false);

    useEffect(() => {
        if (!translating) {
            return;
        }
        const poll = window.setInterval(
            () => router.reload({ only: ["ads"] }),
            4000,
        );
        const giveUp = window.setTimeout(
            () => window.clearInterval(poll),
            150000,
        );

        return () => {
            window.clearInterval(poll);
            window.clearTimeout(giveUp);
        };
    }, [translating]);

    const refresh = () => {
        setBusy(true);
        router.post(
            route("marketing.advice"),
            {},
            {
                preserveScroll: true,
                onSuccess: () => setWaitingSince(advice?.generatedAt ?? ""),
                onFinish: () => setBusy(false),
            },
        );
    };

    return { writing, translating, busy, refresh };
}

type AdviceState = ReturnType<typeof useAdviceWriting>;

/** Shown while the advice is put into the page's language, or when it could not be. */
function AdviceLanguageNote({
    translating,
    otherLanguage,
}: {
    translating: boolean;
    otherLanguage: boolean;
}) {
    const t = useT();

    if (!translating && !otherLanguage) {
        return null;
    }

    return (
        <p
            role="status"
            className="mb-5 flex gap-2 rounded-xl glass-well px-4 py-3 text-footnote text-pretty text-fg-2"
        >
            {translating ? (
                <Languages className="mt-px size-4 shrink-0 animate-pulse text-fg-3" />
            ) : (
                <CircleAlert className="mt-px size-4 shrink-0 text-fg-3" />
            )}
            {translating
                ? t("Translating the advice into your language…")
                : t(
                      "This advice was written in another language. Ask for new advice to get it in yours.",
                  )}
        </p>
    );
}

/** The title of a view, what it shows, and (right) what can be done on it. */
function ViewHeading({
    title,
    description,
    actions,
}: {
    title: string;
    description: string;
    actions?: ReactNode;
}) {
    return (
        <header className="mb-8 flex flex-wrap items-end justify-between gap-x-4 gap-y-3 sm:mb-10">
            <div className="min-w-0">
                <h2 className="text-large-title text-pretty text-fg">
                    {title}
                </h2>
                <p className="mt-2 max-w-[60ch] text-body text-pretty text-fg-3">
                    {description}
                </p>
            </div>
            {actions}
        </header>
    );
}

/** The advisor's summary, set larger than anything else in the view: it is the one thing to read first. */
function MainFinding({
    summary,
    action,
}: {
    summary: string;
    action?: ReactNode;
}) {
    const t = useT();

    return (
        <PageSection
            icon={<Lightbulb />}
            title={t("The main finding")}
            trailing={action}
        >
            <GlassPanel as="div">
                <p className="max-w-[62ch] text-[clamp(1.0625rem,1rem+0.35vw,1.25rem)] leading-[1.65] text-pretty text-fg">
                    {summary}
                </p>
            </GlassPanel>
        </PageSection>
    );
}

/** Overview: the advice in one card, so the owner sees the main point without leaving the numbers. */
function OverviewAdvice({
    advice,
    writing,
    onOpenAdvice,
}: {
    advice: AdsPageProps["advice"];
    writing: boolean;
    onOpenAdvice: () => void;
}) {
    const t = useT();

    if (writing) {
        return (
            <PageSection icon={<Lightbulb />} title={t("Marketing advisor")}>
                <GlassPanel as="div">
                    <AdviceSkeleton />
                </GlassPanel>
            </PageSection>
        );
    }

    if (advice?.summary) {
        return (
            <MainFinding
                summary={advice.summary}
                action={
                    <Button
                        size="sm"
                        variant="secondary"
                        icon={<ArrowRight />}
                        onClick={onOpenAdvice}
                    >
                        {t("See the advice")}
                    </Button>
                }
            />
        );
    }

    if (advice) {
        return null;
    }

    return (
        <PageSection icon={<Lightbulb />} title={t("Marketing advisor")}>
            <GlassPanel as="div" className="gap-4">
                <p className="max-w-[68ch] text-body text-pretty text-fg-2">
                    {t("Ask the AI advisor what to do next.")}
                </p>
                <Button
                    size="sm"
                    variant="secondary"
                    icon={<ArrowRight />}
                    className="self-start"
                    onClick={onOpenAdvice}
                >
                    {t("Get advice")}
                </Button>
            </GlassPanel>
        </PageSection>
    );
}

function AdviceView({
    advice,
    settings,
    state,
}: {
    advice: AdsPageProps["advice"];
    settings: AdvisorSettings | null;
    state: AdviceState;
}) {
    const t = useT();
    const locale = useLocale();
    const { writing, busy, refresh } = state;

    const generated = advice
        ? new Date(advice.generatedAt).toLocaleString(
              locale === "ka" ? "ka-GE" : "en-GB",
              {
                  day: "numeric",
                  month: "short",
                  hour: "2-digit",
                  minute: "2-digit",
              },
          )
        : null;
    const worked = advice?.worked ?? [];
    const notWorking = advice?.notWorking ?? [];
    const campaigns = advice?.campaigns ?? [];
    const contentPlan = advice?.contentPlan ?? [];
    const hasItems =
        advice !== null &&
        (advice.items.length > 0 ||
            campaigns.length > 0 ||
            contentPlan.length > 0 ||
            worked.length > 0 ||
            notWorking.length > 0);

    return (
        <>
            <ViewHeading
                title={t("Marketing advisor")}
                description={
                    advice
                        ? advice.source === "ai"
                            ? t("Written by AI from the last 30 days · :time", {
                                  time: generated ?? "",
                              })
                            : t("From the last 30 days · :time", {
                                  time: generated ?? "",
                              })
                        : t(
                              "The AI reads your sales, chats, posts, offers and ads, and tells you what worked, what didn't, and what to do next.",
                          )
                }
                actions={
                    <div className="flex flex-col items-start gap-1 sm:items-end">
                        <Button
                            size="sm"
                            variant="secondary"
                            icon={<Sparkles />}
                            loading={busy || writing}
                            disabled={
                                busy ||
                                writing ||
                                (advice !== null && !advice.canRefresh)
                            }
                            onClick={refresh}
                        >
                            {advice ? t("New advice") : t("Get advice")}
                        </Button>
                        {advice && (
                            <span className="text-caption text-fg-3 tabular-nums sm:text-right">
                                {advice.left > 0
                                    ? t(
                                          ":left of :limit AI advice left this month",
                                          {
                                              left: advice.left,
                                              limit: advice.limit,
                                          },
                                      )
                                    : t(
                                          "All :limit AI advice used this month, more on the 1st",
                                          { limit: advice.limit },
                                      )}
                            </span>
                        )}
                    </div>
                }
            />

            <div className="flex flex-col gap-10 sm:gap-12">
                {settings && <AdvisorGoal settings={settings} />}

                {writing ? (
                    <GlassPanel>
                        <AdviceSkeleton />
                    </GlassPanel>
                ) : !hasItems ? (
                    <GlassPanel>
                        <p className="max-w-[68ch] text-callout text-pretty text-fg-3">
                            {advice
                                ? t(
                                      "Nothing stands out right now. Ask again after a few more sales.",
                                  )
                                : t("Ask the AI advisor what to do next.")}
                        </p>
                    </GlassPanel>
                ) : (
                    <>
                        {advice.summary && (
                            <MainFinding summary={advice.summary} />
                        )}

                        <WorkedCards worked={worked} notWorking={notWorking} />

                        {advice.items.length > 0 && (
                            <PageSection
                                icon={<ListChecks />}
                                title={t("What to do next")}
                                count={advice.items.length}
                            >
                                <GlassPanel as="div">
                                    <ol
                                        key={advice.generatedAt}
                                        className="flex flex-col divide-y divide-separator"
                                    >
                                        {advice.items.map((item, index) => (
                                            <AdviceStep
                                                key={index}
                                                item={item}
                                                number={index + 1}
                                                first={index === 0}
                                            />
                                        ))}
                                    </ol>
                                </GlassPanel>
                            </PageSection>
                        )}
                    </>
                )}
            </div>
        </>
    );
}

function PlansView({
    advice,
    writing,
    onOpenAdvice,
}: {
    advice: AdsPageProps["advice"];
    writing: boolean;
    onOpenAdvice: () => void;
}) {
    const t = useT();
    const campaigns = advice?.campaigns ?? [];
    const contentPlan = advice?.contentPlan ?? [];

    return (
        <>
            <ViewHeading
                title={t("Plans")}
                description={t(
                    "Ready-made ad campaigns and a week of posts from the advisor.",
                )}
            />

            <div className="flex flex-col gap-10 sm:gap-12">
                {writing ? (
                    <GlassPanel>
                        <AdviceSkeleton />
                    </GlassPanel>
                ) : campaigns.length === 0 && contentPlan.length === 0 ? (
                    <GlassPanel>
                        <EmptyState
                            icon={<Lightbulb />}
                            title={t("Plans")}
                            description={t(
                                "Ask the advisor for advice first: it writes the plans.",
                            )}
                            action={
                                <Button
                                    variant="secondary"
                                    icon={<ArrowRight />}
                                    onClick={onOpenAdvice}
                                >
                                    {t("Go to advice")}
                                </Button>
                            }
                        />
                    </GlassPanel>
                ) : (
                    <>
                        <CampaignPlans campaigns={campaigns} />
                        <ContentPlan ideas={contentPlan} />
                    </>
                )}
            </div>
        </>
    );
}

/**
 * One step of the advice: what to do, why (with the numbers), what it should bring, and, on demand, how to do it.
 * The first step opens with its how-to showing: it is the one to do first.
 */
function AdviceStep({
    item,
    number,
    first,
}: {
    item: AdviceItem;
    number: number;
    first: boolean;
}) {
    const t = useT();
    const kind = KINDS[item.kind] ?? KINDS.sell;
    const [open, setOpen] = useState(first);
    const stepsId = `advice-steps-${number}`;

    return (
        <li className="grid grid-cols-[auto_minmax(0,1fr)] gap-x-3.5 py-6 first:pt-0 last:pb-0 sm:gap-x-5">
            <span
                className={cn(
                    "flex size-9 items-center justify-center rounded-full text-callout font-semibold tabular-nums",
                    first ? "text-white" : "glass-well text-fg-2",
                )}
                style={first ? { background: GLOSS_FIRST } : undefined}
                aria-hidden="true"
            >
                {number}
            </span>

            <div className="flex min-w-0 flex-col">
                <p className="flex flex-wrap items-center gap-x-3 gap-y-1 text-footnote text-fg-3">
                    <span className="inline-flex items-center gap-1.5">
                        <span
                            className="flex text-fg-3 [&_svg]:size-4"
                            aria-hidden="true"
                        >
                            {kind.icon}
                        </span>
                        {t(kind.label)}
                    </span>
                    {first && (
                        <span className="font-semibold text-fg-2">
                            {t("Do this first")}
                        </span>
                    )}
                </p>

                <h4 className="mt-1 text-[clamp(1.0625rem,1rem+0.3vw,1.25rem)] leading-snug font-semibold tracking-[-0.01em] text-pretty text-fg">
                    {item.title}
                </h4>

                <p className="mt-2 max-w-[68ch] text-callout leading-relaxed text-pretty text-fg-2">
                    {item.detail}
                </p>

                {item.impact && (
                    <p className="mt-3 inline-flex items-start gap-1.5 self-start rounded-full bg-[color-mix(in_oklab,#16a36b_14%,transparent)] px-3 py-1 text-footnote font-medium text-pretty text-[#0f8a59] dark:text-[#4fd39b]">
                        <TrendingUp className="mt-px size-4 shrink-0" />
                        {item.impact}
                    </p>
                )}

                {(item.steps.length > 0 || item.productUrl) && (
                    <div className="mt-3 flex flex-wrap items-center gap-x-1 gap-y-1">
                        {item.steps.length > 0 && (
                            <button
                                type="button"
                                aria-expanded={open}
                                aria-controls={stepsId}
                                onClick={() => setOpen((value) => !value)}
                                className="pressable -ml-2 inline-flex items-center gap-1.5 rounded-full px-2 py-1.5 text-footnote font-semibold text-accent transition-colors duration-150 hover:bg-surface-2"
                            >
                                <ChevronDown
                                    className={cn(
                                        "size-4 transition-transform duration-200 ease-(--ease-out)",
                                        open ? "rotate-0" : "-rotate-90",
                                    )}
                                />
                                {t("How to do it")}
                                <span className="font-normal text-fg-3 tabular-nums">
                                    {item.steps.length}
                                </span>
                            </button>
                        )}
                        {item.productUrl && (
                            <Link
                                prefetch
                                href={item.productUrl}
                                className="pressable inline-flex items-center gap-1 rounded-full px-2 py-1.5 text-footnote font-medium text-fg-2 transition-colors duration-150 hover:bg-surface-2 hover:text-fg"
                            >
                                {t("Open product")}
                                <ArrowUpRight className="size-4" />
                            </Link>
                        )}
                    </div>
                )}

                {open && item.steps.length > 0 && (
                    <ol
                        id={stepsId}
                        className="enter-fade mt-2 flex max-w-[68ch] flex-col gap-2.5"
                    >
                        {item.steps.map((step, index) => (
                            <li
                                key={index}
                                className="flex gap-2.5 text-callout leading-relaxed text-pretty text-fg"
                            >
                                <CircleCheck className="mt-[0.2em] size-4 shrink-0 text-fg-3" />
                                {step}
                            </li>
                        ))}
                    </ol>
                )}
            </div>
        </li>
    );
}

/** The amber of "do this first", the same as the panel's light bulb. */
const GLOSS_FIRST = "#b45309";

/** While new advice is written: the shape of the steps, pulsing. */
function AdviceSkeleton() {
    const t = useT();

    return (
        <div className="flex flex-col gap-5" aria-busy="true">
            <div className="h-20 animate-pulse rounded-xl glass-well" />
            {[0, 1, 2].map((index) => (
                <div key={index} className="flex gap-3.5 sm:gap-5">
                    <div className="size-8 shrink-0 animate-pulse rounded-full glass-well" />
                    <div className="flex flex-1 flex-col gap-2">
                        <div className="h-3 w-20 animate-pulse rounded-full glass-well" />
                        <div className="h-4 w-2/3 animate-pulse rounded-full glass-well" />
                        <div className="h-3 w-full max-w-[68ch] animate-pulse rounded-full glass-well" />
                    </div>
                </div>
            ))}
            <p className="text-footnote text-fg-3">
                {t("The AI is reading your sales, chats, posts and ads…")}
            </p>
        </div>
    );
}

function Hint({ children }: { children: ReactNode }) {
    return <p className="text-footnote text-fg-3">{children}</p>;
}
