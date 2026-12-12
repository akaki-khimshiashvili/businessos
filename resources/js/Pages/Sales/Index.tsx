import { Link, router } from "@inertiajs/react";
import {
    BadgePercent,
    CalendarClock,
    ChevronRight,
    Pause,
    Play,
    Plus,
} from "lucide-react";
import { useState } from "react";
import { Page } from "@/Components/Page";
import { PageHeader } from "@/Components/PageHeader";
import { SectionTabs } from "@/Components/SectionTabs";
import {
    DescribeSale,
    saleType,
    type PromotionType,
} from "@/Components/sales/shared";
import { LinkButton } from "@/Components/ui/Button";
import { EmptyState } from "@/Components/ui/EmptyState";
import { GlossIcon } from "@/Components/ui/Glass";
import { cn } from "@/lib/cn";
import { useT } from "@/lib/i18n";
import { localizeCurrency } from "@/lib/money";

type SaleState = "running" | "scheduled" | "paused" | "ended";

interface Sale {
    id: number;
    name: string;
    type: PromotionType;
    typeLabel: string;
    /** The headline: "−20%", "1+1", "3 for 100 ₾". */
    rule: string;
    state: SaleState;
    startsOn: string | null;
    endsOn: string | null;
    daysLeft: number | null;
    allProducts: boolean;
    productCount: number;
    productNames: string[];
    note: string | null;
}

interface Props {
    promotions: Sale[];
    counts: Record<SaleState, number>;
    canManage: boolean;
}

const STATE_STYLE: Record<SaleState, { label: string; className: string }> = {
    running: { label: "Running", className: "bg-success-soft text-success" },
    scheduled: {
        label: "Starts later",
        className: "bg-accent-soft text-accent",
    },
    paused: { label: "Paused", className: "bg-surface-2 text-fg-2" },
    ended: { label: "Ended", className: "bg-surface-2 text-fg-3" },
};

export default function SalesIndex({ promotions, counts, canManage }: Props) {
    const t = useT();
    const running = promotions.filter((sale) => sale.state === "running");
    const others = promotions.filter((sale) => sale.state !== "running");

    return (
        <Page>
            <PageHeader
                back={{
                    href: route("more"),
                    label: t("More"),
                    mobileOnly: true,
                }}
                title={t("Marketing")}
                subtitle={
                    counts.running > 0
                        ? t(
                              ":count running now. The AI assistant quotes these prices.",
                              { count: counts.running },
                          )
                        : t(
                              "No sale is running. The AI assistant quotes regular prices.",
                          )
                }
                actions={
                    canManage && (
                        <LinkButton
                            href={route("sales.create")}
                            icon={<Plus className="size-4.5" />}
                        >
                            {t("New sale")}
                        </LinkButton>
                    )
                }
            />
            <SectionTabs section="marketing" />

            <div className="flex flex-col gap-6">
                {canManage && (
                    <div className="grid grid-cols-1 gap-4 lg:grid-cols-[minmax(0,1.7fr)_minmax(16rem,1fr)]">
                        <DescribeSale />
                        <AtAGlance counts={counts} />
                    </div>
                )}

                {promotions.length === 0 ? (
                    <EmptyState
                        icon={<BadgePercent />}
                        title={t("No sales yet")}
                        description={localizeCurrency(
                            t(
                                "Create a sale (−20%, 1+1, 3 for 100 ₾, free delivery…) and the AI assistant will tell buyers the new prices and count them in every total.",
                            )
                        )}
                    />
                ) : (
                    <>
                        {running.length > 0 && (
                            <SaleGroup
                                title={t("Running now")}
                                sales={running}
                                canManage={canManage}
                            />
                        )}
                        {others.length > 0 && (
                            <SaleGroup
                                title={t("Other sales")}
                                sales={others}
                                canManage={canManage}
                            />
                        )}
                    </>
                )}
            </div>
        </Page>
    );
}

/** The bento tile next to the AI box: how many sales are on, coming, or paused, and what that means for buyers. */
function AtAGlance({ counts }: { counts: Record<SaleState, number> }) {
    const t = useT();
    const rows: { state: SaleState; label: string; dot: string }[] = [
        { state: "running", label: "Running now", dot: "bg-success" },
        { state: "scheduled", label: "Starts later", dot: "bg-accent" },
        { state: "paused", label: "Paused", dot: "bg-fg-3" },
    ];

    return (
        <section className="flex flex-col gap-4 rounded-xl bg-surface p-5 shadow-card sm:p-6">
            <div className="flex items-baseline justify-between gap-3">
                <h2 className="text-headline text-fg">{t("At a glance")}</h2>
                <span className="text-large-title leading-none text-fg tabular-nums">
                    {counts.running}
                </span>
            </div>
            <ul className="flex flex-col gap-2.5">
                {rows.map((row) => (
                    <li
                        key={row.state}
                        className="flex items-center gap-2.5 text-callout text-fg-2"
                    >
                        <span
                            className={cn(
                                "size-2 shrink-0 rounded-full",
                                row.dot,
                            )}
                            aria-hidden="true"
                        />
                        <span className="flex-1">{t(row.label)}</span>
                        <span className="font-semibold text-fg tabular-nums">
                            {counts[row.state]}
                        </span>
                    </li>
                ))}
            </ul>
            <p className="mt-auto rounded-xl bg-surface-2 px-4 py-3 text-footnote text-fg-2">
                {counts.running > 0
                    ? t(
                          "The AI assistant quotes the sale prices in chats and counts them in every total.",
                      )
                    : t(
                          "Nothing is on sale: the AI assistant quotes regular prices.",
                      )}
            </p>
        </section>
    );
}

function SaleGroup({
    title,
    sales,
    canManage,
}: {
    title: string;
    sales: Sale[];
    canManage: boolean;
}) {
    return (
        <section className="flex flex-col gap-3">
            <h2 className="text-headline text-fg">{title}</h2>
            <ul className="grid grid-cols-1 gap-3 md:grid-cols-2 2xl:grid-cols-3">
                {sales.map((sale) => (
                    <li key={sale.id}>
                        <SaleCard sale={sale} canManage={canManage} />
                    </li>
                ))}
            </ul>
        </section>
    );
}

function SaleCard({ sale, canManage }: { sale: Sale; canManage: boolean }) {
    const t = useT();
    const meta = saleType(sale.type);
    const state = STATE_STYLE[sale.state];
    const [toggling, setToggling] = useState(false);
    const inactive = sale.state === "paused" || sale.state === "ended";

    const products = sale.allProducts
        ? t("All products")
        : sale.productNames.join(", ") +
          (sale.productCount > sale.productNames.length
              ? " " +
                t("and :count more", {
                    count: sale.productCount - sale.productNames.length,
                })
              : "");

    const dates =
        sale.startsOn && sale.endsOn
            ? t(":from – :to", { from: sale.startsOn, to: sale.endsOn })
            : sale.endsOn
              ? t("Until :date", { date: sale.endsOn })
              : sale.startsOn
                ? t("From :date", { date: sale.startsOn })
                : t("No end date");

    const body = (
        <>
            <div className="flex items-start gap-3">
                <GlossIcon tone={meta.tone} size="md">
                    <meta.icon />
                </GlossIcon>
                <div className="min-w-0 flex-1">
                    <div className="flex flex-wrap items-center gap-2">
                        <span
                            className={cn(
                                "rounded-full px-2 py-0.5 text-caption font-semibold",
                                state.className,
                            )}
                        >
                            {t(state.label)}
                        </span>
                        <span className="text-footnote text-fg-3">
                            {sale.typeLabel}
                        </span>
                    </div>
                    <h3 className="mt-1 text-headline text-pretty text-fg">
                        {sale.name}
                    </h3>
                </div>
            </div>
            {/* Its own line: the offer can be a whole sentence ("Free delivery from 100 ₾"). Not repeated when the
                sale is named after it. */}
            {sale.rule !== sale.name && (
                <p
                    className={cn(
                        "text-title text-pretty text-fg tabular-nums",
                        inactive && "text-fg-3",
                    )}
                >
                    {sale.rule}
                </p>
            )}
            <p className="line-clamp-2 text-footnote text-fg-2">{products}</p>
            <p className="flex items-center gap-1.5 text-footnote text-fg-3">
                <CalendarClock className="size-3.5" aria-hidden="true" />
                {dates}
                {sale.daysLeft !== null && sale.daysLeft <= 3 && (
                    <span className="font-semibold text-warning">
                        ·{" "}
                        {sale.daysLeft === 0
                            ? t("last day")
                            : t(":count days left", { count: sale.daysLeft })}
                    </span>
                )}
            </p>
        </>
    );

    return (
        <div
            className={cn(
                "flex h-full flex-col gap-3 rounded-xl bg-surface p-5 shadow-card",
                inactive && "opacity-80",
            )}
        >
            {canManage ? (
                <Link
                    href={route("sales.edit", sale.id)}
                    className="pressable flex flex-col gap-3 rounded-xl outline-none focus-visible:ring-2 focus-visible:ring-accent"
                >
                    {body}
                </Link>
            ) : (
                body
            )}
            {canManage && sale.state !== "ended" && (
                <div className="mt-auto flex items-center justify-between gap-2 border-t border-separator pt-3">
                    <button
                        type="button"
                        disabled={toggling}
                        onClick={() =>
                            router.patch(
                                route("sales.toggle", sale.id),
                                {},
                                {
                                    preserveScroll: true,
                                    onStart: () => setToggling(true),
                                    onFinish: () => setToggling(false),
                                },
                            )
                        }
                        className="pressable inline-flex h-9 items-center gap-1.5 rounded-lg px-3 text-footnote font-semibold text-fg-2 hover:bg-fg/5 disabled:opacity-50"
                    >
                        {sale.state === "paused" ? (
                            <Play className="size-4" aria-hidden="true" />
                        ) : (
                            <Pause className="size-4" aria-hidden="true" />
                        )}
                        {sale.state === "paused" ? t("Turn on") : t("Pause")}
                    </button>
                    <Link
                        href={route("sales.edit", sale.id)}
                        className="inline-flex items-center gap-1 text-footnote font-semibold text-accent"
                    >
                        {t("Edit")}
                        <ChevronRight className="size-4" aria-hidden="true" />
                    </Link>
                </div>
            )}
        </div>
    );
}
