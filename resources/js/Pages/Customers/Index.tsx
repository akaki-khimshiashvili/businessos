import { InfiniteScroll, Link, router } from "@inertiajs/react";
import {
    ArrowDownUp,
    Ban,
    ChevronDown,
    Flame,
    Heart,
    MessageCircle,
    Phone,
    Plus,
    Repeat,
    SearchX,
    ShoppingBag,
    Sparkles,
    Sun,
    TrendingDown,
    TriangleAlert,
    UserPlus,
    UserX,
    Users,
    type LucideIcon,
} from "lucide-react";
import { Page } from "@/Components/Page";
import { PageHeader } from "@/Components/PageHeader";
import { SectionTabs } from "@/Components/SectionTabs";
import { LeadStatusBadge, type LeadStatus } from "@/Components/inbox/leads";
import { SearchField } from "@/Components/SearchField";
import { Button, LinkButton } from "@/Components/ui/Button";
import { EmptyState } from "@/Components/ui/EmptyState";
import { FilterMenu } from "@/Components/ui/FilterMenu";
import { ChannelMark } from "@/Components/icons/ChannelMark";
import { SEGMENTS, type Segment } from "@/Components/insights/Reports";
import { cn } from "@/lib/cn";
import { useLocale, useT } from "@/lib/i18n";
import { formatMoney } from "@/lib/money";

interface CustomerListItem {
    id: number;
    name: string;
    phone: string | null;
    instagram: string | null;
    /** Where they came from: instagram, facebook, whatsapp, shopify… or "manual". */
    channel: string;
    channelLabel: string;
    city: string | null;
    refusedCount: number;
    isRisky: boolean;
    /** Wrote to the shop (saved from a chat) but has not bought yet. */
    isLead: boolean;
    /** A hot or warm lead, or already a customer. */
    leadStatus: LeadStatus | null;
    /** What a lead wants, in a few words. */
    leadReason: string | null;
    /** On the shop's blacklist: the AI assistant never answers them. */
    isBlacklisted: boolean;
    blacklistReason: string | null;
    ordersCount: number;
    /** Money from delivered orders; null for people who may not see money. */
    spent: number | null;
    /** When they last wrote or ordered. */
    lastActivity: string | null;
    /** Their latest chat. */
    chatUrl: string | null;
}

type LeadFilter = "hot" | "warm" | "write";
type Show = "all" | "buyers" | "leads" | "risky" | "blacklist" | LeadFilter;
type Sort = "recent" | "name";

interface Props {
    customers: { data: CustomerListItem[] };
    /** segment: a buyer group from Insights (new, returning, loyal, slipping away, lost). */
    filters: {
        q: string;
        lead: LeadFilter | null;
        risky: boolean;
        leads: boolean;
        buyers: boolean;
        blacklisted: boolean;
        segment: Segment | null;
        channel: string | null;
        sort: Sort;
    };
    /** Everyone matching the current filter; the list holds the first pages of them. */
    total: number;
    allCount: number;
    buyerCount: number;
    leadCount: number;
    riskyCount: number;
    blacklistCount: number;
    hotCount: number;
    warmCount: number;
    writeCount: number;
    /** The places customers came from, most first. */
    channels: { value: string; label: string; count: number }[];
    hasAnyCustomers: boolean;
}

const SEGMENT_ICONS: Record<Segment, LucideIcon> = {
    new: Sparkles,
    returning: Repeat,
    loyal: Heart,
    slipping: TrendingDown,
    lost: UserX,
};

export default function CustomersIndex({
    customers,
    filters,
    total,
    allCount,
    buyerCount,
    leadCount,
    riskyCount,
    blacklistCount,
    hotCount,
    warmCount,
    writeCount,
    channels,
    hasAnyCustomers,
}: Props) {
    const t = useT();
    const show: Show = filters.lead
        ? filters.lead
        : filters.blacklisted
          ? "blacklist"
          : filters.risky
            ? "risky"
            : filters.leads
              ? "leads"
              : filters.buyers
                ? "buyers"
                : "all";
    const segments = Object.keys(SEGMENTS) as Segment[];

    const visit = (next: {
        q?: string;
        show?: Show;
        segment?: Segment | null;
        channel?: string | null;
        sort?: Sort;
    }) => {
        const params = {
            q: next.q ?? filters.q,
            show: next.show ?? show,
            channel: next.channel !== undefined ? next.channel : filters.channel,
            sort: next.sort ?? filters.sort,
            // A group goes with search and channel only: picking one of the totals drops it.
            segment:
                next.segment !== undefined
                    ? next.segment
                    : next.show !== undefined
                      ? null
                      : filters.segment,
        };

        router.get(
            route("customers.index"),
            {
                ...(params.q ? { q: params.q } : {}),
                ...(params.show === "risky" ? { risky: 1 } : {}),
                ...(params.show === "leads" ? { stage: "lead" } : {}),
                ...(params.show === "buyers" ? { stage: "customer" } : {}),
                ...(params.show === "blacklist" ? { blacklisted: 1 } : {}),
                ...(params.show === "hot" || params.show === "warm" || params.show === "write"
                    ? { lead: params.show }
                    : {}),
                ...(params.segment ? { segment: params.segment } : {}),
                ...(params.channel ? { channel: params.channel } : {}),
                ...(params.sort === "name" ? { sort: "name" } : {}),
            },
            {
                preserveState: true,
                preserveScroll: true,
                replace: true,
                // `reset` alone would reload only the list and leave `filters` stale.
                only: ["customers", "filters", "total"],
                reset: ["customers"],
            },
        );
    };

    const addButton = (
        <LinkButton
            href={route("customers.create")}
            size="sm"
            icon={<Plus className="size-4" strokeWidth={2.5} />}
        >
            {t("Add")}
        </LinkButton>
    );

    if (!hasAnyCustomers) {
        return (
            <Page>
                <PageHeader title={t("Customers")} />
                <SectionTabs section="customers" />
                <EmptyState
                    icon={<Users />}
                    title={t("No customers yet")}
                    description={t(
                        "Customers are saved automatically when you create orders. You can also add them by hand.",
                    )}
                    action={
                        <LinkButton
                            href={route("customers.create")}
                            icon={<Plus className="size-4.5" />}
                        >
                            {t("Add customer")}
                        </LinkButton>
                    }
                />
            </Page>
        );
    }

    const totals: { value: Show; label: string; count: number; icon: LucideIcon }[] = [
        { value: "all", label: t("All customers"), count: allCount, icon: Users },
        { value: "buyers", label: t("Have bought"), count: buyerCount, icon: ShoppingBag },
        { value: "leads", label: t("Potential"), count: leadCount, icon: UserPlus },
        { value: "risky", label: t("Often refuse"), count: riskyCount, icon: TriangleAlert },
        { value: "blacklist", label: t("Blacklist"), count: blacklistCount, icon: Ban },
    ];

    return (
        <Page>
            <PageHeader title={t("Customers")} actions={addButton} />
            <SectionTabs section="customers" />

            <div
                role="group"
                aria-label={t("Show")}
                className="mb-4 stat-strip grid-cols-2 sm:grid-cols-3 lg:grid-cols-5"
            >
                {totals.map((option) => {
                    const active = show === option.value && !filters.segment;

                    return (
                        <button
                            key={option.value}
                            type="button"
                            aria-pressed={active}
                            onClick={() => visit({ show: option.value })}
                            className={cn(
                                "group relative flex min-h-20 flex-col items-start justify-center gap-0.5 px-4 py-3 text-left outline-none focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-accent",
                                // The first cell fills its row where five do not fit in one.
                                option.value === "all" &&
                                    "col-span-2 lg:col-span-1",
                            )}
                        >
                            <span
                                className={cn(
                                    "text-title tabular-nums",
                                    active ? "text-fg" : "text-fg-2",
                                )}
                            >
                                {option.count}
                            </span>
                            <span
                                className={cn(
                                    "flex items-center gap-1.5 text-footnote text-pretty group-hover:text-fg",
                                    active
                                        ? "font-semibold text-fg"
                                        : "text-fg-2",
                                )}
                            >
                                <option.icon className="size-4 shrink-0" aria-hidden="true" />
                                {option.label}
                            </span>
                            <span
                                aria-hidden="true"
                                className={cn(
                                    "absolute inset-x-0 bottom-0 h-0.5 bg-fg transition-opacity duration-150",
                                    active ? "opacity-100" : "opacity-0",
                                )}
                            />
                        </button>
                    );
                })}
            </div>

            <div role="group" aria-label={t("Leads")} className="mb-4 flex flex-wrap gap-1.5">
                {(
                    [
                        { value: "hot", label: t("Hot"), count: hotCount, icon: Flame },
                        { value: "warm", label: t("Warm"), count: warmCount, icon: Sun },
                        { value: "write", label: t("Write to them"), count: writeCount, icon: MessageCircle },
                    ] as { value: LeadFilter; label: string; count: number; icon: LucideIcon }[]
                ).map((option) => (
                    <button
                        key={option.value}
                        type="button"
                        aria-pressed={show === option.value}
                        onClick={() => visit({ show: show === option.value ? "all" : option.value })}
                        className={cn(
                            "pressable inline-flex h-9 max-w-full items-center gap-1.5 rounded-full px-3 text-footnote font-semibold ring-1 transition-[background-color,color,box-shadow] duration-150 ring-inset",
                            show === option.value
                                ? "bg-fg text-canvas ring-transparent"
                                : "bg-surface text-fg-2 ring-separator hover:text-fg",
                        )}
                    >
                        <option.icon className="size-4 shrink-0" aria-hidden="true" />
                        <span className="truncate">{option.label}</span>
                        <span className="tabular-nums opacity-70">{option.count}</span>
                    </button>
                ))}
            </div>

            <div className="mb-4 flex flex-col gap-3 lg:flex-row lg:items-center">
                <SearchField
                    value={filters.q}
                    onSearch={(q) => visit({ q })}
                    placeholder={t("Search by name, phone or username")}
                    className="lg:flex-1"
                />
                <div className="flex flex-wrap gap-2">
                    <FilterMenu<string>
                        label={t("Channel")}
                        anyLabel={t("All channels")}
                        value={filters.channel}
                        onChange={(channel) => visit({ channel })}
                        options={channels.map((channel) => ({
                            value: channel.value,
                            label: channel.label,
                            mark: <ChannelMark channel={channel.value} />,
                            trailing: (
                                <span className="text-footnote text-fg-3 tabular-nums">
                                    {channel.count}
                                </span>
                            ),
                        }))}
                    />
                    <FilterMenu<Segment>
                        label={t("Group")}
                        anyLabel={t("All groups")}
                        value={filters.segment}
                        active={filters.segment !== null}
                        onChange={(segment) => visit({ show: "all", segment })}
                        options={segments.map((segment) => {
                            const Icon = SEGMENT_ICONS[segment];

                            return {
                                value: segment,
                                label: t(SEGMENTS[segment].label),
                                mark: <Icon className="size-4 shrink-0 text-fg-2" aria-hidden="true" />,
                            };
                        })}
                    />
                    <FilterMenu<Sort>
                        quiet
                        label={t("Sort")}
                        value={filters.sort}
                        display={
                            <span className="inline-flex items-center gap-1.5">
                                <ArrowDownUp
                                    className="size-3.5"
                                    aria-hidden="true"
                                />
                                {filters.sort === "name"
                                    ? t("Name")
                                    : t("Latest activity")}
                            </span>
                        }
                        onChange={(sort) => visit({ sort: sort ?? "recent" })}
                        options={[
                            { value: "recent", label: t("Latest activity") },
                            { value: "name", label: t("Name") },
                        ]}
                    />
                </div>
            </div>

            <p className="sr-only" aria-live="polite">
                {t("Showing :shown of :total", {
                    shown: customers.data.length,
                    total,
                })}
            </p>

            {customers.data.length === 0 ? (
                <EmptyState
                    icon={<SearchX />}
                    title={t("Nothing found")}
                    description={
                        filters.q
                            ? t("No customers match “:q”.", { q: filters.q })
                            : t("No customers match these filters.")
                    }
                />
            ) : (
                /* Loads a page at a time, the next one as the end of the list comes near. The button is for when that does not fire. */
                <InfiniteScroll
                    data="customers"
                    buffer={400}
                    onlyNext
                    className="flex flex-col gap-4"
                    itemsElement="#customer-rows"
                    next={({ fetch, hasMore, loadingNext }) =>
                        hasMore ? (
                            <LoadMore
                                shown={customers.data.length}
                                total={total}
                                loading={loadingNext}
                                onClick={fetch}
                            />
                        ) : null
                    }
                >
                    <div className="overflow-hidden rounded-xl bg-surface shadow-card">
                        <table className="w-full border-collapse text-left md:table-fixed">
                            <caption className="sr-only">
                                {t("Customers")}
                            </caption>
                            <thead className="max-md:sr-only">
                                <tr className="table-head">
                                    <th scope="col" className="px-5 py-3">
                                        {t("Customer")}
                                    </th>
                                    <th
                                        scope="col"
                                        className="w-[22%] px-3 py-3 max-md:hidden"
                                    >
                                        {t("Channel")}
                                    </th>
                                    <th
                                        scope="col"
                                        className="w-44 px-3 py-3 max-md:hidden"
                                    >
                                        {t("Phone")}
                                    </th>
                                    <th
                                        scope="col"
                                        className="w-32 px-3 py-3 max-lg:hidden"
                                    >
                                        {t("Orders")}
                                    </th>
                                    <th
                                        scope="col"
                                        className="w-36 px-3 py-3 max-xl:hidden"
                                    >
                                        {t("Latest activity")}
                                    </th>
                                    <th
                                        scope="col"
                                        className="w-19 px-3 py-3 max-md:w-17"
                                    >
                                        <span className="sr-only">
                                            {t("Chat")}
                                        </span>
                                    </th>
                                </tr>
                            </thead>
                            <tbody
                                id="customer-rows"
                                className="[&>tr+tr]:border-t [&>tr+tr]:border-separator"
                            >
                                {customers.data.map((customer) => (
                                    <Row
                                        key={customer.id}
                                        customer={customer}
                                    />
                                ))}
                            </tbody>
                        </table>
                    </div>
                </InfiniteScroll>
            )}
        </Page>
    );
}

/** The whole row opens the customer; the phone number and the chat button on it work on their own. */
function Row({ customer }: { customer: CustomerListItem }) {
    const t = useT();
    const locale = useLocale();
    const handle = customer.instagram ? `@${customer.instagram}` : null;
    const orders =
        customer.ordersCount === 0
            ? null
            : customer.ordersCount === 1
              ? t("1 order")
              : t(":count orders", { count: customer.ordersCount });
    const details = [
        customer.city,
        customer.isBlacklisted ? customer.blacklistReason : null,
    ]
        .filter(Boolean)
        .join("  ·  ");

    return (
        <tr className="enter-fade relative transition-colors duration-100 focus-within:bg-surface-2/60 hover:bg-surface-2/60">
            <th scope="row" className="px-4 py-3 font-normal max-md:w-full md:px-5">
                <span className="flex min-w-0 items-center gap-3">
                    <Avatar name={customer.name} />
                    <span className="flex min-w-0 flex-col items-start gap-1">
                        <Link
                            prefetch
                            href={route("customers.show", customer.id)}
                            className="max-w-full text-callout font-semibold wrap-break-word text-fg outline-none after:absolute after:inset-0 focus-visible:underline"
                        >
                            {customer.name}
                        </Link>
                        {(customer.isLead ||
                            customer.isRisky ||
                            customer.isBlacklisted) && (
                            <span className="flex flex-wrap gap-1.5">
                                {customer.isLead && (customer.leadStatus ? <LeadStatusBadge status={customer.leadStatus} /> : <LeadBadge />)}
                                {customer.isRisky && (
                                    <RiskBadge count={customer.refusedCount} />
                                )}
                                {customer.isBlacklisted && <BlacklistBadge />}
                            </span>
                        )}
                        {/* Phones: the other columns, in a line under the name. */}
                        <span className="flex flex-wrap items-center gap-x-1.5 text-footnote text-fg-2 md:hidden">
                            <ChannelMark channel={customer.channel} />
                            {customer.channelLabel}
                            {customer.phone && (
                                <span className="tabular-nums">
                                    · {customer.phone}
                                </span>
                            )}
                        </span>
                        {details && (
                            <span className="text-footnote text-pretty text-fg-3">
                                {details}
                            </span>
                        )}
                    </span>
                </span>
            </th>
            <td className="px-3 py-3 max-md:hidden">
                <span className="flex items-center gap-2 text-callout text-fg">
                    <ChannelMark channel={customer.channel} />
                    <span className="min-w-0 text-pretty">
                        {customer.channelLabel}
                    </span>
                </span>
                {handle && (
                    <span className="block truncate pl-6 text-footnote text-fg-3">
                        {handle}
                    </span>
                )}
            </td>
            <td className="px-3 py-3 max-md:hidden">
                {customer.phone ? (
                    <a
                        href={`tel:${customer.phone.replace(/\s/g, "")}`}
                        className="relative z-10 inline-flex items-center gap-1.5 rounded-lg py-1.5 text-callout whitespace-nowrap text-fg-2 tabular-nums hover:text-fg"
                    >
                        <Phone
                            className="size-3.5 text-fg-3"
                            aria-hidden="true"
                        />
                        {customer.phone}
                    </a>
                ) : (
                    <Missing />
                )}
            </td>
            <td className="px-3 py-3 max-lg:hidden">
                {orders ? (
                    <>
                        <span className="block text-callout text-fg tabular-nums">
                            {orders}
                        </span>
                        {customer.spent !== null && customer.spent > 0 && (
                            <span className="block text-footnote text-fg-3 tabular-nums">
                                {formatMoney(customer.spent, locale)}
                            </span>
                        )}
                    </>
                ) : (
                    <Missing />
                )}
            </td>
            <td className="px-3 py-3 text-footnote text-fg-2 max-xl:hidden">
                {customer.lastActivity}
            </td>
            <td className="px-3 py-3 max-md:w-17">
                {customer.chatUrl && (
                    <Link
                        href={customer.chatUrl}
                        aria-label={t("Open chat with :name", {
                            name: customer.name,
                        })}
                        title={t("Chat")}
                        className="pressable relative z-10 flex size-11 items-center justify-center rounded-lg text-fg-2 shadow-[inset_0_0_0_1px_var(--separator)] hover:bg-surface hover:text-fg"
                    >
                        <MessageCircle
                            className="size-4.5"
                            aria-hidden="true"
                        />
                    </Link>
                )}
            </td>
        </tr>
    );
}

/** An empty cell: a dash to see, words to hear. */
function Missing() {
    const t = useT();

    return (
        <span className="text-fg-3">
            <span aria-hidden="true">—</span>
            <span className="sr-only">{t("None")}</span>
        </span>
    );
}

/** "Showing 20 of 54" with a button for the next page. */
export function LoadMore({
    shown,
    total,
    loading,
    onClick,
}: {
    shown: number;
    total: number;
    loading: boolean;
    onClick: () => void;
}) {
    const t = useT();

    return (
        <div className="flex flex-col items-center gap-2 pt-1">
            <Button
                variant="secondary"
                onClick={onClick}
                loading={loading}
                icon={<ChevronDown className="size-4.5" />}
                className="w-full sm:w-auto sm:min-w-56"
            >
                {t("Load more")}
            </Button>
            <p className="text-footnote text-fg-3 tabular-nums">
                {t("Showing :shown of :total", { shown, total })}
            </p>
        </div>
    );
}

/** A potential customer: wrote in, has not bought yet. */
export function LeadBadge() {
    const t = useT();

    return (
        <span className="inline-flex h-6 shrink-0 items-center gap-1 rounded-full px-2 text-caption font-semibold text-fg-2 ring-1 ring-separator ring-inset">
            <UserPlus className="size-3.5" aria-hidden="true" />
            {t("Potential")}
        </span>
    );
}

/** On the shop's blacklist: the AI assistant does not answer them. */
export function BlacklistBadge() {
    const t = useT();

    return (
        <span className="inline-flex h-6 shrink-0 items-center gap-1 rounded-full bg-danger-soft px-2 text-caption font-semibold text-danger">
            <Ban className="size-3.5" aria-hidden="true" />
            {t("Blacklisted")}
        </span>
    );
}

export function RiskBadge({ count }: { count: number }) {
    const t = useT();

    return (
        <span
            className="inline-flex h-6 shrink-0 items-center gap-1 rounded-full bg-warning-soft px-2 text-caption font-semibold text-warning"
            title={t("This buyer sent back :count orders", { count })}
        >
            <TriangleAlert className="size-3.5" aria-hidden="true" />
            <span>{t("Returned :count×", { count })}</span>
        </span>
    );
}

export function Avatar({
    name,
    size = "md",
}: {
    name: string;
    size?: "md" | "lg";
}) {
    const initials = name
        .split(/\s+/)
        .map((part) => part.replace(/[^\p{L}\p{N}]/gu, ""))
        .filter(Boolean)
        .map((part) => part[0])
        .slice(0, 2)
        .join("")
        .toUpperCase();

    return (
        <span
            className={
                size === "lg"
                    ? "flex size-16 shrink-0 items-center justify-center rounded-full bg-accent-soft text-title text-accent"
                    : "flex size-10 shrink-0 items-center justify-center rounded-full icon-tile text-footnote font-semibold"
            }
            aria-hidden="true"
        >
            {initials}
        </span>
    );
}
