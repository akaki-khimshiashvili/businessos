import { InfiniteScroll, Link, router } from "@inertiajs/react";
import {
    Ban,
    ChevronDown,
    ChevronRight,
    Plus,
    SearchX,
    TriangleAlert,
    Users,
} from "lucide-react";
import { ChannelLabel, type ChatChannel } from "@/Components/inbox/shared";
import { Page } from "@/Components/Page";
import { PageHeader } from "@/Components/PageHeader";
import { SectionTabs } from "@/Components/SectionTabs";
import { SearchField } from "@/Components/SearchField";
import { Button, LinkButton } from "@/Components/ui/Button";
import { EmptyState } from "@/Components/ui/EmptyState";
import { FilterMenu } from "@/Components/ui/FilterMenu";
import { ToneDot } from "@/Components/ui/Glass";
import { SEGMENTS, type Segment } from "@/Components/insights/Reports";
import { cn } from "@/lib/cn";
import { useT } from "@/lib/i18n";

interface CustomerListItem {
    id: number;
    name: string;
    phone: string | null;
    instagram: string | null;
    /** Where they first wrote from (Instagram, Facebook…); null for people added by hand. */
    sourceChannel: ChatChannel | null;
    city: string | null;
    refusedCount: number;
    isRisky: boolean;
    /** Wrote to the shop (saved from a chat) but has not bought yet. */
    isLead: boolean;
    /** On the shop's blacklist: the AI assistant never answers them. */
    isBlacklisted: boolean;
    blacklistReason: string | null;
    lastContact: string | null;
}

type Show = "all" | "leads" | "risky" | "blacklist";

interface Props {
    customers: { data: CustomerListItem[] };
    /** segment: a buyer group from Insights (new, returning, loyal, slipping away, lost). */
    filters: {
        q: string;
        risky: boolean;
        leads: boolean;
        blacklisted: boolean;
        segment: Segment | null;
    };
    /** Everyone matching the current filter; the list holds the first pages of them. */
    total: number;
    leadCount: number;
    blacklistCount: number;
    hasAnyCustomers: boolean;
}

export default function CustomersIndex({
    customers,
    filters,
    total,
    leadCount,
    blacklistCount,
    hasAnyCustomers,
}: Props) {
    const t = useT();
    const show: Show = filters.blacklisted
        ? "blacklist"
        : filters.risky
          ? "risky"
          : filters.leads
            ? "leads"
            : "all";
    const segments = Object.keys(SEGMENTS) as Segment[];

    const visit = (next: {
        q?: string;
        show?: Show;
        segment?: Segment | null;
    }) => {
        const params = {
            q: next.q ?? filters.q,
            show: next.show ?? show,
            // A group goes with search only: picking another filter drops it.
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
                ...(params.show === "blacklist" ? { blacklisted: 1 } : {}),
                ...(params.segment ? { segment: params.segment } : {}),
            },
            {
                preserveState: true,
                preserveScroll: true,
                replace: true,
                // `reset` alone would reload only the list and leave `filters` stale.
                only: [
                    "customers",
                    "filters",
                    "total",
                    "leadCount",
                    "blacklistCount",
                    "hasAnyCustomers",
                ],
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

    return (
        <Page>
            <PageHeader title={t("Customers")} actions={addButton} />
            <SectionTabs section="customers" />

            <div className="mb-5 flex flex-col gap-3 sm:flex-row sm:items-center">
                <SearchField
                    value={filters.q}
                    onSearch={(q) => visit({ q })}
                    placeholder={t("Search by phone, name or Instagram")}
                    className="sm:flex-1 lg:max-w-md"
                />
                <div
                    role="radiogroup"
                    aria-label={t("Show")}
                    className="flex flex-wrap gap-2 sm:shrink-0"
                >
                    {(
                        [
                            { value: "all", label: t("All"), count: 0 },
                            {
                                value: "leads",
                                label: t("Potential"),
                                count: leadCount,
                            },
                            {
                                value: "risky",
                                label: t("Often refuse"),
                                count: 0,
                            },
                            {
                                value: "blacklist",
                                label: t("Blacklist"),
                                count: blacklistCount,
                            },
                        ] satisfies {
                            value: Show;
                            label: string;
                            count: number;
                        }[]
                    ).map((option) => {
                        const active =
                            show === option.value &&
                            !(option.value === "all" && filters.segment);

                        return (
                            <button
                                key={option.value}
                                type="button"
                                role="radio"
                                aria-checked={active}
                                onClick={() => visit({ show: option.value })}
                                className={cn(
                                    "pressable inline-flex h-10 items-center gap-1.5 rounded-full px-4 text-footnote font-semibold transition-colors duration-150",
                                    active
                                        ? "bg-fg text-canvas"
                                        : "bg-surface text-fg-2 shadow-card hover:text-fg",
                                )}
                            >
                                {option.value === "blacklist" && (
                                    <Ban
                                        className="size-3.5"
                                        aria-hidden="true"
                                    />
                                )}
                                {option.label}
                                {option.count > 0 && (
                                    <span
                                        className={cn(
                                            "rounded-full px-1.5 text-caption tabular-nums",
                                            active
                                                ? "bg-canvas/20"
                                                : option.value === "blacklist"
                                                  ? "bg-surface-2 text-fg-2"
                                                  : "bg-accent text-accent-fg",
                                        )}
                                    >
                                        {option.count}
                                    </span>
                                )}
                            </button>
                        );
                    })}
                    <FilterMenu<Segment>
                        label={t("Group")}
                        anyLabel={t("All groups")}
                        value={filters.segment}
                        active={filters.segment !== null}
                        onChange={(segment) => visit({ show: "all", segment })}
                        options={segments.map((segment) => ({
                            value: segment,
                            label: t(SEGMENTS[segment].label),
                            mark: <ToneDot tone={SEGMENTS[segment].tone} />,
                        }))}
                    />
                </div>
            </div>

            {customers.data.length === 0 ? (
                <EmptyState
                    icon={<SearchX />}
                    title={t("Nothing found")}
                    description={
                        filters.q
                            ? t("No customers match “:q”.", { q: filters.q })
                            : filters.segment
                              ? t("No customers in this group right now.")
                              : show === "leads"
                                ? t(
                                      "People who write to you but have not bought yet show up here when you paste their chat.",
                                  )
                                : t(
                                      "No customers have refused 2 or more deliveries.",
                                  )
                    }
                />
            ) : (
                /* Loads a page at a time: the next one only when asked for, so a long list never floods the screen. */
                <InfiniteScroll
                    data="customers"
                    manual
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
                    {/* One list in one card. Wide screens line the details up in columns, like a table. */}
                    <div className="overflow-hidden rounded-xl bg-surface shadow-card">
                        <div
                            aria-hidden="true"
                            className="hidden grid-cols-[minmax(0,1.6fr)_10rem_minmax(0,1fr)_minmax(0,1fr)_1.25rem] gap-4 table-head px-5 py-3 md:grid"
                        >
                            <span className="pl-13">{t("Name")}</span>
                            <span>{t("Phone")}</span>
                            <span>{t("City")}</span>
                            <span>Instagram</span>
                            <span />
                        </div>
                        <ul
                            id="customer-rows"
                            className="[&>*+*]:border-t [&>*+*]:border-separator"
                        >
                            {customers.data.map((customer) => (
                                <li key={customer.id} className="enter-fade">
                                    <Link
                                        prefetch
                                        href={route(
                                            "customers.show",
                                            customer.id,
                                        )}
                                        className="flex min-h-16 items-center gap-3 px-4 py-3 transition-colors duration-100 hover:bg-surface-2/60 active:bg-surface-2 md:grid md:grid-cols-[minmax(0,1.6fr)_10rem_minmax(0,1fr)_minmax(0,1fr)_1.25rem] md:gap-4 md:px-5"
                                    >
                                        <span className="flex min-w-0 flex-1 items-center gap-3">
                                            <Avatar name={customer.name} />
                                            <span className="flex min-w-0 flex-col gap-0.5">
                                                {/* The badge drops under the name when both do not fit, so the name is never squeezed. */}
                                                <span className="flex min-w-0 flex-wrap items-center gap-x-2 gap-y-1">
                                                    <span className="max-w-full truncate text-callout font-semibold text-fg">
                                                        {customer.name}
                                                    </span>
                                                    {customer.sourceChannel && (
                                                        <ChannelLabel
                                                            channel={
                                                                customer.sourceChannel
                                                            }
                                                            compact
                                                        />
                                                    )}
                                                    {customer.isLead && (
                                                        <LeadBadge />
                                                    )}
                                                    {customer.isRisky && (
                                                        <RiskBadge
                                                            count={
                                                                customer.refusedCount
                                                            }
                                                        />
                                                    )}
                                                    {customer.isBlacklisted && (
                                                        <BlacklistBadge />
                                                    )}
                                                </span>
                                                {/* Phones: the details on one line under the name. */}
                                                <span className="text-footnote text-pretty text-fg-3 tabular-nums md:hidden">
                                                    {[
                                                        customer.phone,
                                                        customer.city,
                                                        customer.instagram
                                                            ? `@${customer.instagram}`
                                                            : null,
                                                    ]
                                                        .filter(Boolean)
                                                        .join("  ·  ")}
                                                </span>
                                                {customer.isLead &&
                                                    customer.lastContact && (
                                                        <span className="truncate text-caption text-fg-3">
                                                            {t("Wrote :when", {
                                                                when: customer.lastContact,
                                                            })}
                                                        </span>
                                                    )}
                                            </span>
                                        </span>
                                        <Cell
                                            value={customer.phone}
                                            className="tabular-nums"
                                        />
                                        <Cell value={customer.city} />
                                        <Cell
                                            value={
                                                customer.instagram
                                                    ? `@${customer.instagram}`
                                                    : null
                                            }
                                        />
                                        <ChevronRight
                                            className="size-5 shrink-0 text-fg-3"
                                            aria-hidden="true"
                                        />
                                    </Link>
                                </li>
                            ))}
                        </ul>
                    </div>
                </InfiniteScroll>
            )}
        </Page>
    );
}

/** A column of the wide-screen row; a dash when there is nothing to show. */
function Cell({
    value,
    className,
}: {
    value: string | null;
    className?: string;
}) {
    return (
        <span
            className={`hidden truncate text-callout md:block ${value ? "text-fg-2" : "text-fg-3"} ${className ?? ""}`}
        >
            {value ?? "—"}
        </span>
    );
}

/** "Showing 20 of 54" with a button for the next page. */
function LoadMore({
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
            <p
                className="text-footnote text-fg-3 tabular-nums"
                aria-live="polite"
            >
                {t("Showing :shown of :total", { shown, total })}
            </p>
        </div>
    );
}

/** A potential customer: wrote in, has not bought yet. */
export function LeadBadge() {
    const t = useT();

    return (
        <span className="inline-flex h-6 shrink-0 items-center gap-1.5 rounded-full px-2 text-caption font-semibold text-fg-2 ring-1 ring-separator ring-inset">
            <span
                className="size-1.5 rounded-full bg-[#7088b0]"
                aria-hidden="true"
            />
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
            title={t("Refused :count deliveries", { count })}
        >
            <TriangleAlert className="size-3.5" aria-hidden="true" />
            <span>{t("Refused :count×", { count })}</span>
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
        .map((part) => part[0])
        .slice(0, 2)
        .join("")
        .toUpperCase();

    return (
        <span
            className={
                size === "lg"
                    ? "flex size-16 shrink-0 items-center justify-center rounded-full bg-accent-soft text-title text-accent"
                    : "flex size-10 shrink-0 items-center justify-center rounded-full bg-accent-soft text-footnote font-semibold text-accent"
            }
            aria-hidden="true"
        >
            {initials}
        </span>
    );
}
