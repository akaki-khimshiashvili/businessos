import { InfiniteScroll, Link, router } from "@inertiajs/react";
import { ChevronDown, MessageCircle, Phone, Plus, SearchX, Users } from "lucide-react";
import { LeadStatusBadge, type LeadStatus } from "@/Components/inbox/leads";
import { ChannelMark } from "@/Components/icons/ChannelMark";
import { Page } from "@/Components/Page";
import { PageHeader } from "@/Components/PageHeader";
import { SearchField } from "@/Components/SearchField";
import { Button, LinkButton } from "@/Components/ui/Button";
import { EmptyState } from "@/Components/ui/EmptyState";
import { FilterMenu } from "@/Components/ui/FilterMenu";
import { cn } from "@/lib/cn";
import { useT } from "@/lib/i18n";
import { Avatar, BlacklistBadge } from "./Index";

interface Person {
    id: number;
    name: string;
    phone: string | null;
    channel: string;
    channelLabel: string;
    leadStatus: LeadStatus | null;
    leadReason: string | null;
    /** How good a lead they were at their best, when they are not that now (they became a client, say). */
    wasLead: "hot" | "warm" | null;
    isBlacklisted: boolean;
    blacklistReason: string | null;
    /** When they last wrote. */
    lastActivity: string | null;
    chatUrl: string | null;
}

type Show = "all" | "hot" | "warm" | "write" | "clients" | "blacklist";

interface Props {
    customers: { data: Person[] };
    filters: {
        q: string;
        lead: "hot" | "warm" | "write" | null;
        leads: boolean;
        buyers: boolean;
        blacklisted: boolean;
        channel: string | null;
    };
    total: number;
    allCount: number;
    buyerCount: number;
    blacklistCount: number;
    hotCount: number;
    warmCount: number;
    writeCount: number;
    /** This month, in the business's time zone. */
    thisMonth: { leads: number; clients: number };
    channels: { value: string; label: string; count: number }[];
    hasAnyCustomers: boolean;
}

/** Everyone who wrote to an AI responder's accounts: hot and warm leads first, and who became a client. */
export default function ClientsIndex({
    customers,
    filters,
    total,
    allCount,
    buyerCount,
    blacklistCount,
    hotCount,
    warmCount,
    writeCount,
    thisMonth,
    channels,
    hasAnyCustomers,
}: Props) {
    const t = useT();
    const show: Show = filters.lead
        ? filters.lead
        : filters.blacklisted
          ? "blacklist"
          : filters.buyers
            ? "clients"
            : "all";

    const visit = (next: { q?: string; show?: Show; channel?: string | null }) => {
        const params = {
            q: next.q ?? filters.q,
            show: next.show ?? show,
            channel: next.channel !== undefined ? next.channel : filters.channel,
        };

        router.get(
            route("customers.index"),
            {
                ...(params.q ? { q: params.q } : {}),
                ...(params.show === "hot" || params.show === "warm" || params.show === "write"
                    ? { lead: params.show }
                    : {}),
                ...(params.show === "clients" ? { stage: "customer" } : {}),
                ...(params.show === "blacklist" ? { blacklisted: 1 } : {}),
                ...(params.channel ? { channel: params.channel } : {}),
            },
            {
                preserveState: true,
                preserveScroll: true,
                replace: true,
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
                <PageHeader title={t("Customers")} actions={addButton} />
                <EmptyState
                    icon={<Users />}
                    title={t("No customers yet")}
                    description={t(
                        "Everyone who writes to your Instagram, Facebook or WhatsApp is saved here, with who looks ready to book or buy.",
                    )}
                />
            </Page>
        );
    }

    const pills: { value: Show; label: string; count: number }[] = [
        { value: "all", label: t("All"), count: allCount },
        { value: "hot", label: t("Hot"), count: hotCount },
        { value: "warm", label: t("Warm"), count: warmCount },
        { value: "write", label: t("Write to them"), count: writeCount },
        { value: "clients", label: t("Clients"), count: buyerCount },
        { value: "blacklist", label: t("Blacklist"), count: blacklistCount },
    ];

    return (
        <Page>
            <PageHeader
                title={t("Customers")}
                subtitle={t(":leads leads this month, :clients became clients", {
                    leads: thisMonth.leads,
                    clients: thisMonth.clients,
                })}
                actions={addButton}
            />

            <div role="group" aria-label={t("Show")} className="mb-4 flex flex-wrap gap-1.5">
                {pills.map((option) => {
                    const active = show === option.value;

                    return (
                        <button
                            key={option.value}
                            type="button"
                            aria-pressed={active}
                            onClick={() => visit({ show: option.value })}
                            className={cn(
                                "pressable inline-flex h-10 max-w-full items-center gap-1.5 rounded-full px-3.5 text-footnote font-semibold ring-1 transition-[background-color,color,box-shadow] duration-150 ring-inset",
                                active
                                    ? "bg-fg text-canvas ring-transparent"
                                    : "bg-surface text-fg-2 ring-separator hover:text-fg",
                            )}
                        >
                            <span className="truncate">{option.label}</span>
                            <span className="tabular-nums opacity-70">{option.count}</span>
                        </button>
                    );
                })}
            </div>

            <div className="mb-4 flex flex-col gap-3 sm:flex-row sm:items-center">
                <SearchField
                    value={filters.q}
                    onSearch={(q) => visit({ q })}
                    placeholder={t("Search by name, phone or username")}
                    className="sm:flex-1"
                />
                <FilterMenu<string>
                    label={t("Platform")}
                    anyLabel={t("All platforms")}
                    value={filters.channel}
                    onChange={(channel) => visit({ channel })}
                    options={channels.map((channel) => ({
                        value: channel.value,
                        label: channel.label,
                        mark: <ChannelMark channel={channel.value} />,
                        trailing: (
                            <span className="text-footnote text-fg-3 tabular-nums">{channel.count}</span>
                        ),
                    }))}
                    className="self-start sm:self-auto"
                />
            </div>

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
                <InfiniteScroll
                    data="customers"
                    buffer={400}
                    onlyNext
                    className="flex flex-col gap-4"
                    itemsElement="#client-rows"
                    next={({ fetch, hasMore, loadingNext }) =>
                        hasMore ? (
                            <div className="flex flex-col items-center gap-2 pt-1">
                                <Button
                                    variant="secondary"
                                    onClick={fetch}
                                    loading={loadingNext}
                                    icon={<ChevronDown className="size-4.5" />}
                                    className="w-full sm:w-auto sm:min-w-56"
                                >
                                    {t("Load more")}
                                </Button>
                                <p className="text-footnote text-fg-3 tabular-nums">
                                    {t("Showing :shown of :total", { shown: customers.data.length, total })}
                                </p>
                            </div>
                        ) : null
                    }
                >
                    <ul
                        id="client-rows"
                        className="overflow-hidden rounded-xl bg-surface shadow-card [&>*+*]:border-t [&>*+*]:border-separator"
                    >
                        {customers.data.map((person) => (
                            <PersonRow key={person.id} person={person} />
                        ))}
                    </ul>
                </InfiniteScroll>
            )}
        </Page>
    );
}

/** The whole row opens the person; the phone number and the chat button on it work on their own. */
function PersonRow({ person }: { person: Person }) {
    const t = useT();

    return (
        <li className="enter-fade relative flex items-center gap-3 px-4 py-3 transition-colors duration-100 focus-within:bg-surface-2/60 hover:bg-surface-2/60 md:px-5">
            <Avatar name={person.name} />
            <div className="flex min-w-0 flex-1 flex-col items-start gap-1">
                <Link
                    prefetch
                    href={route("customers.show", person.id)}
                    className="max-w-full text-callout font-semibold wrap-break-word text-fg outline-none after:absolute after:inset-0 focus-visible:underline"
                >
                    {person.name}
                </Link>
                {(person.leadStatus || person.wasLead || person.isBlacklisted) && (
                    <span className="flex flex-wrap items-center gap-1.5">
                        <LeadStatusBadge status={person.leadStatus} />
                        {person.wasLead && (
                            <span className="text-caption font-medium text-fg-3">
                                {person.wasLead === "hot" ? t("Was a hot lead") : t("Was a warm lead")}
                            </span>
                        )}
                        {person.isBlacklisted && <BlacklistBadge />}
                    </span>
                )}
                {(person.isBlacklisted ? person.blacklistReason : person.leadReason) && (
                    <span className="max-w-full text-footnote text-pretty wrap-break-word text-fg-2">
                        {person.isBlacklisted ? person.blacklistReason : person.leadReason}
                    </span>
                )}
                <span className="flex max-w-full flex-wrap items-center gap-x-1.5 text-footnote text-fg-3">
                    <span className="inline-flex items-center gap-1.5">
                        <ChannelMark channel={person.channel} className="size-3.5" />
                        {person.channelLabel}
                    </span>
                    {person.lastActivity && <span>· {person.lastActivity}</span>}
                    {person.phone && (
                        <a
                            href={`tel:${person.phone.replace(/\s/g, "")}`}
                            className="relative z-10 inline-flex items-center gap-1 text-fg-2 tabular-nums hover:text-fg"
                        >
                            <Phone className="size-3.5" aria-hidden="true" />
                            {person.phone}
                        </a>
                    )}
                </span>
            </div>
            {person.chatUrl && (
                <Link
                    href={person.chatUrl}
                    aria-label={t("Open chat with :name", { name: person.name })}
                    title={t("Chat")}
                    className="pressable relative z-10 flex size-11 shrink-0 items-center justify-center rounded-lg text-fg-2 shadow-[inset_0_0_0_1px_var(--separator)] hover:bg-surface hover:text-fg"
                >
                    <MessageCircle className="size-4.5" aria-hidden="true" />
                </Link>
            )}
        </li>
    );
}
