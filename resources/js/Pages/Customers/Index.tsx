import { InfiniteScroll, Link, router } from "@inertiajs/react";
import {
    ChevronDown,
    ChevronRight,
    Plus,
    SearchX,
    TriangleAlert,
    Users,
} from "lucide-react";
import { PageHeader } from "@/Components/PageHeader";
import { SearchField } from "@/Components/SearchField";
import { Button, LinkButton } from "@/Components/ui/Button";
import { EmptyState } from "@/Components/ui/EmptyState";
import { SegmentedControl } from "@/Components/ui/SegmentedControl";
import { useT } from "@/lib/i18n";

interface CustomerListItem {
    id: number;
    name: string;
    phone: string | null;
    instagram: string | null;
    city: string | null;
    refusedCount: number;
    isRisky: boolean;
    /** Wrote to the shop (saved from a chat) but has not bought yet. */
    isLead: boolean;
    lastContact: string | null;
}

type Show = "all" | "leads" | "risky";

interface Props {
    customers: { data: CustomerListItem[] };
    filters: { q: string; risky: boolean; leads: boolean };
    /** Everyone matching the current filter; the list holds the first pages of them. */
    total: number;
    leadCount: number;
    hasAnyCustomers: boolean;
}

export default function CustomersIndex({
    customers,
    filters,
    total,
    leadCount,
    hasAnyCustomers,
}: Props) {
    const t = useT();
    const show: Show = filters.risky ? "risky" : filters.leads ? "leads" : "all";

    const visit = (next: { q?: string; show?: Show }) => {
        const params = {
            q: next.q ?? filters.q,
            show: next.show ?? show,
        };

        router.get(
            route("customers.index"),
            {
                ...(params.q ? { q: params.q } : {}),
                ...(params.show === "risky" ? { risky: 1 } : {}),
                ...(params.show === "leads" ? { stage: "lead" } : {}),
            },
            {
                preserveState: true,
                preserveScroll: true,
                replace: true,
                // `reset` alone would reload only the list and leave `filters` stale.
                only: ["customers", "filters", "total", "leadCount", "hasAnyCustomers"],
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
            <>
                <PageHeader back={{ href: route("more"), label: t("More"), mobileOnly: true }} title={t("Customers")} />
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
            </>
        );
    }

    return (
        <>
            <PageHeader back={{ href: route("more"), label: t("More"), mobileOnly: true }} title={t("Customers")} actions={addButton} />

            <div className="mb-5 flex flex-col gap-3 sm:flex-row sm:items-center">
                <SearchField
                    value={filters.q}
                    onSearch={(q) => visit({ q })}
                    placeholder={t("Search by phone, name or Instagram")}
                    className="sm:flex-1"
                />
                <SegmentedControl<Show>
                    label={t("Show")}
                    value={show}
                    onChange={(value) => visit({ show: value })}
                    options={[
                        { value: "all", label: t("All") },
                        {
                            value: "leads",
                            label: (
                                <span className="flex items-center gap-1.5">
                                    <span className="truncate">{t("Potential")}</span>
                                    {leadCount > 0 && (
                                        <span className="shrink-0 rounded-full bg-accent px-1.5 text-caption text-accent-fg tabular-nums">
                                            {leadCount}
                                        </span>
                                    )}
                                </span>
                            ),
                        },
                        { value: "risky", label: t("Often refuse") },
                    ]}
                    className="h-11 sm:w-auto sm:shrink-0 sm:[&>button]:flex-auto sm:[&>button]:px-4"
                />
            </div>

            {customers.data.length === 0 ? (
                <EmptyState
                    icon={<SearchX />}
                    title={t("Nothing found")}
                    description={
                        filters.q
                            ? t("No customers match “:q”.", { q: filters.q })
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
                    <ul
                        id="customer-rows"
                        className="overflow-hidden rounded-2xl bg-surface shadow-card [&>*+*]:border-t [&>*+*]:border-separator lg:grid lg:grid-cols-2 lg:gap-3 lg:overflow-visible lg:rounded-none lg:bg-transparent lg:shadow-none lg:[&>*+*]:border-t-0 2xl:grid-cols-3"
                    >
                        {customers.data.map((customer) => (
                            <li
                                key={customer.id}
                                className="lg:overflow-hidden lg:rounded-2xl lg:bg-surface lg:shadow-card"
                            >
                                <Link
                                    href={route("customers.show", customer.id)}
                                    className="flex min-h-16 items-center gap-3 px-4 py-2.5 lg:min-h-20 lg:px-5 transition-colors duration-100 hover:bg-surface-2/60 active:bg-surface-2"
                                >
                                    <Avatar name={customer.name} />
                                    <span className="flex min-w-0 flex-1 flex-col">
                                        <span className="flex items-center gap-2">
                                            <span className="truncate text-callout font-medium text-fg">
                                                {customer.name}
                                            </span>
                                            {customer.isLead && <LeadBadge />}
                                            {customer.isRisky && (
                                                <RiskBadge
                                                    count={
                                                        customer.refusedCount
                                                    }
                                                />
                                            )}
                                        </span>
                                        <span className="truncate text-footnote text-fg-3 tabular-nums">
                                            {[
                                                customer.isLead && customer.lastContact
                                                    ? t("Wrote :when", { when: customer.lastContact })
                                                    : null,
                                                customer.phone,
                                                customer.city,
                                                customer.instagram
                                                    ? `@${customer.instagram}`
                                                    : null,
                                            ]
                                                .filter(Boolean)
                                                .join("  ·  ")}
                                        </span>
                                    </span>
                                    <ChevronRight
                                        className="size-5 shrink-0 text-fg-3"
                                        aria-hidden="true"
                                    />
                                </Link>
                            </li>
                        ))}
                    </ul>
                </InfiniteScroll>
            )}
        </>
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
            <p className="text-footnote text-fg-3 tabular-nums" aria-live="polite">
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
            <span className="size-1.5 rounded-full bg-[#7088b0]" aria-hidden="true" />
            {t("Potential")}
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
