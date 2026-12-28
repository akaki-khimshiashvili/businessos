import { InfiniteScroll, Link, router } from "@inertiajs/react";
import {
    Flame,
    Hourglass,
    MessageCircle,
    Repeat,
    SearchX,
    Snowflake,
    Sun,
    UserPlus,
    type LucideIcon,
} from "lucide-react";
import { Page } from "@/Components/Page";
import { PageHeader } from "@/Components/PageHeader";
import { SectionTabs } from "@/Components/SectionTabs";
import { LeadStatusBadge } from "@/Components/inbox/leads";
import { EmptyState } from "@/Components/ui/EmptyState";
import { SegmentedControl } from "@/Components/ui/SegmentedControl";
import { ChannelMark } from "@/Components/icons/ChannelMark";
import { cn } from "@/lib/cn";
import { useT } from "@/lib/i18n";
import { Avatar, LoadMore, RiskBadge } from "./Index";

type List = "new" | "returning" | "quiet";
type Level = "hot" | "warm" | "cold";

interface LeadItem {
    /** The customer. */
    id: number;
    name: string;
    phone: string | null;
    channel: string;
    channelLabel: string;
    /** Null: a returning buyer who has not written, only due. */
    level: Level | null;
    trend: "up" | "down" | null;
    stage: string | null;
    /** What they want or did. */
    reason: string | null;
    stopReason: string | null;
    /** How long the buyer has been waiting for the shop's answer, e.g. "2 hours". */
    waiting: string | null;
    /** e.g. "Usually orders every 5 weeks". */
    due: string | null;
    lastActivity: string | null;
    isRisky: boolean;
    refusedCount: number;
    chatUrl: string | null;
}

interface Props {
    list: List;
    level: Level | null;
    counts: Record<List, number>;
    levelCounts: Record<Level, number>;
    /** Already sorted by how likely they are to order. */
    leads: { data: LeadItem[] };
    total: number;
}

const EMPTY: Record<List, { title: string; description: string }> = {
    new: {
        title: "No leads yet",
        description: "When someone writes to your shop, they appear here with how likely they are to order.",
    },
    returning: {
        title: "No returning buyers right now",
        description: "Past buyers show up here when they write again or are due to order again.",
    },
    quiet: {
        title: "Nobody went quiet",
        description: "People who were interested and stopped replying appear here.",
    },
};

export default function Leads({ list, level, counts, levelCounts, leads, total }: Props) {
    const t = useT();

    const visit = (nextList: List, nextLevel: Level | null) =>
        router.get(
            route("customers.leads"),
            {
                ...(nextList !== "new" ? { list: nextList } : {}),
                ...(nextLevel ? { level: nextLevel } : {}),
            },
            { preserveState: true, preserveScroll: true, replace: true, reset: ["leads"] },
        );

    const levels: { value: Level; label: string; icon: LucideIcon }[] = [
        { value: "hot", label: t("Hot"), icon: Flame },
        { value: "warm", label: t("Warm"), icon: Sun },
        { value: "cold", label: t("Cold"), icon: Snowflake },
    ];

    return (
        <Page>
            <PageHeader title={t("Customers")} />
            <SectionTabs section="customers" />

            <p className="mb-5 max-w-2xl text-callout text-pretty text-fg-2">
                {t("Who is most likely to order, from what they write. The most likely buyers come first.")}
            </p>

            <SegmentedControl<List>
                className="mb-3"
                label={t("Show")}
                value={list}
                // Another list starts with every level.
                onChange={(next) => visit(next, null)}
                options={[
                    { value: "new", label: `${t("New leads")} · ${counts.new}` },
                    { value: "returning", label: `${t("Returning buyers")} · ${counts.returning}` },
                    { value: "quiet", label: `${t("Went quiet")} · ${counts.quiet}` },
                ]}
            />

            <div role="group" aria-label={t("How interested")} className="mb-4 flex flex-wrap gap-1.5">
                {levels.map((option) => (
                    <button
                        key={option.value}
                        type="button"
                        aria-pressed={level === option.value}
                        onClick={() => visit(list, level === option.value ? null : option.value)}
                        className={cn(
                            "pressable inline-flex h-9 max-w-full items-center gap-1.5 rounded-full px-3 text-footnote font-semibold ring-1 transition-[background-color,color,box-shadow] duration-150 ring-inset",
                            level === option.value
                                ? "bg-fg text-canvas ring-transparent"
                                : "bg-surface text-fg-2 ring-separator hover:text-fg",
                        )}
                    >
                        <option.icon className="size-4 shrink-0" aria-hidden="true" />
                        <span className="truncate">{option.label}</span>
                        <span className="tabular-nums opacity-70">{levelCounts[option.value]}</span>
                    </button>
                ))}
            </div>

            <p className="sr-only" aria-live="polite">
                {t("Showing :shown of :total", { shown: leads.data.length, total })}
            </p>

            {leads.data.length === 0 ? (
                level ? (
                    <EmptyState
                        icon={<SearchX />}
                        title={t("Nothing found")}
                        description={t("No customers match these filters.")}
                    />
                ) : (
                    <EmptyState
                        icon={<UserPlus />}
                        title={t(EMPTY[list].title)}
                        description={t(EMPTY[list].description)}
                    />
                )
            ) : (
                <InfiniteScroll
                    data="leads"
                    buffer={400}
                    onlyNext
                    className="flex flex-col gap-4"
                    itemsElement="#lead-rows"
                    next={({ fetch, hasMore, loadingNext }) =>
                        hasMore ? (
                            <LoadMore shown={leads.data.length} total={total} loading={loadingNext} onClick={fetch} />
                        ) : null
                    }
                >
                    <div className="overflow-hidden rounded-xl bg-surface shadow-card">
                        <ul id="lead-rows" className="[&>li+li]:border-t [&>li+li]:border-separator">
                            {leads.data.map((lead) => (
                                <Row key={lead.id} lead={lead} />
                            ))}
                        </ul>
                    </div>
                </InfiniteScroll>
            )}
        </Page>
    );
}

/** The whole row opens the customer; the chat button on it works on its own. */
function Row({ lead }: { lead: LeadItem }) {
    const t = useT();
    const details = [
        lead.stage && { key: "stage", content: lead.stage },
        lead.stopReason && { key: "stop", content: t("Stopped because: :reason", { reason: lead.stopReason }) },
        lead.due && {
            key: "due",
            content: (
                <>
                    <Repeat className="mr-1 inline size-3.5 align-[-0.125em]" aria-hidden="true" />
                    {lead.due}
                </>
            ),
        },
    ].filter((detail) => !!detail);

    return (
        <li className="enter-fade relative flex items-center gap-3 px-4 py-3 transition-colors duration-100 focus-within:bg-surface-2/60 hover:bg-surface-2/60 md:px-5">
            <Avatar name={lead.name} />
            <div className="flex min-w-0 flex-1 flex-col items-start gap-1">
                <Link
                    prefetch
                    href={route("customers.show", lead.id)}
                    className="max-w-full text-callout font-semibold wrap-break-word text-fg outline-none after:absolute after:inset-0 focus-visible:underline"
                >
                    {lead.name}
                </Link>
                {(lead.level || lead.waiting || lead.isRisky) && (
                    <span className="flex max-w-full flex-wrap gap-1.5">
                        <LeadStatusBadge status={lead.level} trend={lead.trend} />
                        {lead.waiting && (
                            <span className="inline-flex min-h-6 max-w-full items-center gap-1 rounded-full bg-warning-soft px-2 py-0.5 text-caption font-semibold text-warning">
                                <Hourglass className="size-3.5 shrink-0" aria-hidden="true" />
                                <span className="min-w-0 wrap-break-word">
                                    {t("Waiting for you")} · {lead.waiting}
                                </span>
                            </span>
                        )}
                        {lead.isRisky && <RiskBadge count={lead.refusedCount} />}
                    </span>
                )}
                {lead.reason && (
                    <p className="max-w-full text-footnote text-pretty wrap-break-word text-fg-2">{lead.reason}</p>
                )}
                <p
                    className={cn(
                        "max-w-full text-footnote text-pretty wrap-break-word text-fg-3",
                        // Without other details the line only holds the channel, which has its own column on wider screens.
                        details.length === 0 && "md:hidden",
                    )}
                >
                    {details.map((detail, index) => (
                        <span key={detail.key}>
                            {index > 0 && " · "}
                            {detail.content}
                        </span>
                    ))}
                    <span className="md:hidden">
                        {details.length > 0 && " · "}
                        <ChannelMark channel={lead.channel} className="mr-1 inline-block align-[-0.125em]" />
                        {lead.channelLabel}
                    </span>
                </p>
            </div>
            <span className="flex w-40 shrink-0 items-center gap-2 text-callout text-fg max-md:hidden">
                <ChannelMark channel={lead.channel} />
                <span className="min-w-0 text-pretty wrap-break-word">{lead.channelLabel}</span>
            </span>
            <span className="w-32 shrink-0 text-footnote text-pretty text-fg-2 max-md:hidden">{lead.lastActivity}</span>
            {/* The space is kept without a chat, so the columns stay lined up. */}
            <span className={cn("size-11 shrink-0", !lead.chatUrl && "max-md:hidden")}>
                {lead.chatUrl && (
                    <Link
                        href={lead.chatUrl}
                        aria-label={t("Open chat with :name", { name: lead.name })}
                        title={t("Chat")}
                        className="pressable relative z-10 flex size-11 items-center justify-center rounded-lg text-fg-2 shadow-[inset_0_0_0_1px_var(--separator)] hover:bg-surface hover:text-fg"
                    >
                        <MessageCircle className="size-4.5" aria-hidden="true" />
                    </Link>
                )}
            </span>
        </li>
    );
}
