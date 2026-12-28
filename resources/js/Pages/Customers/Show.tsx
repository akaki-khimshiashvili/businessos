import { confirmDialog } from "@/Components/ui/Dialogs";
import { InfiniteScroll as ScrollList } from "@inertiajs/react";
import { CustomerHistory, type HistoryEvent } from "@/Components/customers/History";
import { Link, router } from "@inertiajs/react";
import {
    AtSign,
    Ban,
    ClipboardList,
    MapPin,
    MessageCircle,
    Pencil,
    Phone,
    Plus,
    StickyNote,
    Trash2,
    TriangleAlert,
    UserCheck,
} from "lucide-react";
import type { ReactNode } from "react";
import { Page } from "@/Components/Page";
import { PageHeader } from "@/Components/PageHeader";
import { Badge } from "@/Components/ui/Badge";
import { Button, LinkButton } from "@/Components/ui/Button";
import { EmptyState } from "@/Components/ui/EmptyState";
import { Group, Row } from "@/Components/ui/Group";
import { cn } from "@/lib/cn";
import { useLocale, useT } from "@/lib/i18n";
import { useForm } from "@inertiajs/react";
import { useState } from "react";
import { TextArea } from "@/Components/ui/TextArea";
import { formatMoney } from "@/lib/money";
import { Avatar, LeadBadge } from "./Index";
import {
    LeadLevelMenu,
    LeadStatusBadge,
    type LeadLevel,
    type LeadStatus,
} from "@/Components/inbox/leads";
import {
    ChannelLabel,
    IntentBadge,
    type ChatChannel,
    type ChatIntent,
} from "@/Components/inbox/shared";
import { StatusBadge, type OrderStatus } from "@/Components/orders/shared";
import { ToneDot } from "@/Components/ui/Glass";
import { SEGMENTS, type Segment } from "@/Components/insights/Reports";

/** The buyer's habits and every item they bought (from CustomerInsights::profile). Money is null for staff. */
interface CustomerProfile {
    segment: Segment | null;
    orders: number;
    spent: number | null;
    averageOrder: number | null;
    firstOrder: string | null;
    lastOrder: string | null;
    daysSinceLast: number | null;
    averageGapDays: number | null;
    units: number;
    returnedOrders: number;
    favouriteCategory: string | null;
    usualSize: string | null;
    items: {
        name: string;
        variant: string | null;
        qty: number;
        price: number;
        productId: number | null;
        orderId: number;
        orderNumber: number;
        status: OrderStatus;
        date: string;
    }[];
}

interface CustomerDetail {
    id: number;
    name: string;
    phone: string | null;
    phoneE164: string | null;
    instagram: string | null;
    facebook: string | null;
    city: string | null;
    address: string | null;
    notes: string | null;
    refusedCount: number;
    isRisky: boolean;
    /** Wrote to the shop (saved from a chat) but has not bought yet. */
    isLead: boolean;
    leadStatus: LeadStatus | null;
    leadLevel: LeadLevel | null;
    leadReason: string | null;
    /** On the shop's blacklist (the AI assistant never answers them); null when not. */
    blacklist: {
        reason: string | null;
        since: string | null;
        by: string | null;
    } | null;
    sourceChannel: ChatChannel | null;
    lastContact: string | null;
    totalSpent: number | null;
    since: string;
}

interface CustomerChat {
    id: number;
    intent: ChatIntent;
    status: "open" | "done";
    channel: ChatChannel;
    preview: string;
    date: string;
}

interface Props {
    customer: CustomerDetail;
    orders: {
        id: number;
        number: number;
        date: string;
        status: OrderStatus;
        total: number;
        itemsCount: number;
    }[];
    ordersCount: number;
    profile: CustomerProfile;
    chats: { data: CustomerChat[] };
    history: { data: HistoryEvent[] };
    canEdit: boolean;
    canDelete: boolean;
    canCreateOrder: boolean;
}

export default function CustomerShow({
    customer,
    orders,
    ordersCount,
    profile,
    chats,
    history,
    canEdit,
    canDelete,
    canCreateOrder,
}: Props) {
    const t = useT();
    const locale = useLocale();
    const whatsapp = customer.phoneE164
        ? `https://wa.me/${customer.phoneE164.replace("+", "")}`
        : null;

    const setStage = (stage: "lead" | "customer") => {
        router.patch(
            route("customers.stage", customer.id),
            { stage },
            { preserveScroll: true },
        );
    };

    const destroy = async () => {
        if (
            await confirmDialog({
                message: t("Delete :name? This cannot be undone.", {
                    name: customer.name,
                }),
                confirmLabel: t("Delete"),
            })
        ) {
            router.delete(route("customers.destroy", customer.id));
        }
    };

    return (
        <Page>
            <PageHeader
                back={{ href: route("customers.index"), label: t("Customers") }}
                title={customer.name}
                actions={
                    <>
                        {canEdit && (
                            <LinkButton
                                href={route("customers.edit", customer.id)}
                                variant="secondary"
                                size="sm"
                                icon={<Pencil className="size-4" />}
                            >
                                {t("Edit")}
                            </LinkButton>
                        )}
                        {canCreateOrder && (
                            <LinkButton
                                href={route("orders.create", {
                                    customer: customer.id,
                                })}
                                size="sm"
                                icon={
                                    <Plus
                                        className="size-4"
                                        strokeWidth={2.5}
                                    />
                                }
                            >
                                {t("New order")}
                            </LinkButton>
                        )}
                    </>
                }
            />

            {/* Desktop: profile on the left, order history on the right. Phones keep one column. */}
            <div className="flex flex-col gap-8 lg:grid lg:grid-cols-2 lg:items-start lg:gap-8 xl:grid-cols-[minmax(0,3fr)_minmax(0,2fr)]">
                <div className="contents lg:flex lg:flex-col lg:gap-7">
                    {customer.blacklist && (
                        <BlacklistedNote
                            customer={customer}
                            canEdit={canEdit}
                        />
                    )}

                    {customer.isRisky && (
                        <div
                            role="note"
                            className="flex items-start gap-3 rounded-xl bg-warning-soft p-4 text-warning"
                        >
                            <TriangleAlert
                                className="mt-0.5 size-5 shrink-0"
                                aria-hidden="true"
                            />
                            <div>
                                <p className="text-callout font-semibold">
                                    {t("This buyer sent back :count orders", {
                                        count: customer.refusedCount,
                                    })}
                                </p>
                                <p className="mt-0.5 text-footnote text-fg-2">
                                    {t(
                                        "They did not accept the parcel or returned it later. Ask them to pay before you send the next order, so you do not lose the delivery cost again.",
                                    )}
                                </p>
                            </div>
                        </div>
                    )}

                    {customer.isLead && (
                        <div className="flex flex-col gap-3 rounded-xl bg-surface p-5 shadow-card sm:flex-row sm:items-center">
                            <div className="flex min-w-0 flex-1 flex-col items-start gap-1">
                                <span className="flex flex-wrap items-center gap-1.5">
                                    <LeadBadge />
                                    <LeadStatusBadge status={customer.leadStatus} />
                                </span>
                                <p className="text-callout text-fg">
                                    {t("Wrote to you but has not bought yet.")}
                                </p>
                                {customer.leadReason && (
                                    <p className="text-footnote text-pretty text-fg-2">
                                        {customer.leadReason}
                                    </p>
                                )}
                                {canEdit && (
                                    <LeadLevelMenu
                                        level={customer.leadLevel}
                                        url={route("customers.lead", customer.id)}
                                        method="patch"
                                    />
                                )}
                                <p className="flex flex-wrap items-center gap-x-2 text-footnote text-fg-3">
                                    {customer.sourceChannel && (
                                        <ChannelLabel
                                            channel={customer.sourceChannel}
                                        />
                                    )}
                                    {customer.lastContact && (
                                        <span>
                                            {t("Last chat :when", {
                                                when: customer.lastContact,
                                            })}
                                        </span>
                                    )}
                                </p>
                            </div>
                            {canEdit && (
                                <Button
                                    onClick={() => setStage("customer")}
                                    icon={<UserCheck className="size-4.5" />}
                                    className="sm:shrink-0"
                                >
                                    {t("Became a customer")}
                                </Button>
                            )}
                        </div>
                    )}

                    {/* Who this is, then their figures as one strip. */}
                    <div className="flex flex-col gap-3">
                        <div className="flex items-center gap-4 rounded-xl bg-surface p-5 shadow-card">
                            <Avatar name={customer.name} size="lg" />
                            <div className="min-w-0">
                                <p className="flex min-w-0 items-center gap-2">
                                    <span className="truncate text-headline text-fg">
                                        {customer.name}
                                    </span>
                                    {profile.segment && (
                                        <SegmentBadge
                                            segment={profile.segment}
                                        />
                                    )}
                                </p>
                                {customer.phone && (
                                    <p className="text-callout text-fg-2 tabular-nums">
                                        {customer.phone}
                                    </p>
                                )}
                                <p className="flex flex-wrap items-center gap-x-2 text-footnote text-fg-3">
                                    <span>
                                        {customer.isLead
                                            ? t("First wrote :date", {
                                                  date: customer.since,
                                              })
                                            : t("Customer since :date", {
                                                  date: customer.since,
                                              })}
                                    </span>
                                    {/* Leads show where they wrote from in the box above. */}
                                    {!customer.isLead &&
                                        customer.sourceChannel && (
                                            <ChannelLabel
                                                channel={customer.sourceChannel}
                                            />
                                        )}
                                </p>
                            </div>
                        </div>
                        <dl
                            className={cn(
                                "stat-strip",
                                customer.totalSpent !== null
                                    ? "grid-cols-3"
                                    : "grid-cols-2",
                            )}
                        >
                            <Figure label={t("Orders")} value={String(ordersCount)} />
                            {customer.totalSpent !== null && (
                                <Figure
                                    label={t("Spent")}
                                    value={formatMoney(customer.totalSpent, locale)}
                                />
                            )}
                            <Figure
                                label={t("Refused")}
                                value={String(customer.refusedCount)}
                                tone={
                                    customer.isRisky ? "text-warning" : undefined
                                }
                            />
                        </dl>
                    </div>

                    {profile.orders > 0 && <Habits profile={profile} />}

                    {(customer.phoneE164 || customer.instagram) && (
                        <div className="grid auto-cols-fr grid-flow-col gap-3">
                            {customer.phoneE164 && (
                                <ContactButton
                                    href={`tel:${customer.phoneE164}`}
                                    icon={<Phone />}
                                    label={t("Call")}
                                />
                            )}
                            {whatsapp && (
                                <ContactButton
                                    href={whatsapp}
                                    icon={<MessageCircle />}
                                    label="WhatsApp"
                                    external
                                />
                            )}
                            {customer.instagram && (
                                <ContactButton
                                    href={`https://instagram.com/${encodeURIComponent(customer.instagram)}`}
                                    icon={<AtSign />}
                                    label="Instagram"
                                    external
                                />
                            )}
                        </div>
                    )}

                    <Group title={t("Delivery")}>
                        <Row
                            icon={<MapPin />}
                            iconTint="bg-[#ff9f0a]"
                            label={customer.address ?? t("No address yet")}
                            detail={customer.city ?? undefined}
                        />
                        {customer.instagram && (
                            <Row
                                icon={<AtSign />}
                                iconTint="bg-[#d62976]"
                                label={`@${customer.instagram}`}
                            />
                        )}
                        {customer.notes && (
                            <Row
                                icon={<StickyNote />}
                                iconTint="bg-fg-3"
                                label={
                                    <span className="whitespace-pre-line">
                                        {customer.notes}
                                    </span>
                                }
                            />
                        )}
                    </Group>

                    {canEdit && !customer.blacklist && (
                        <AddToBlacklist customerId={customer.id} />
                    )}

                    {canDelete && (
                        <Button
                            variant="danger-soft"
                            onClick={destroy}
                            icon={<Trash2 className="size-4.5" />}
                            className="self-start max-lg:order-last"
                        >
                            {t("Delete customer")}
                        </Button>
                    )}
                </div>

                <div className="flex flex-col gap-7 lg:sticky lg:top-6">
                    {chats.data.length > 0 && (
                        <section
                            className={cn(
                                "flex flex-col gap-2",
                                !customer.isLead && "order-last",
                            )}
                        >
                            <h2 className="px-4 text-footnote font-semibold text-fg-2">
                                {t("Chats")}
                            </h2>
                            <ScrollList data="chats" onlyNext preserveUrl itemsElement="#customer-chats">
                            <ul id="customer-chats" className="overflow-hidden rounded-xl bg-surface shadow-card [&>*+*]:border-t [&>*+*]:border-separator">
                                {chats.data.map((chat) => (
                                    <li key={chat.id}>
                                        <Link
                                            prefetch
                                            href={route("inbox.show", chat.id)}
                                            className="flex flex-col gap-1.5 px-4 py-3 transition-colors duration-100 hover:bg-surface-2/60 active:bg-surface-2"
                                        >
                                            <span className="flex flex-wrap items-center gap-x-2 gap-y-1">
                                                <span className="min-w-[8rem] flex-1">
                                                    <IntentBadge
                                                        intent={chat.intent}
                                                        size="sm"
                                                    />
                                                </span>
                                                {chat.status === "open" && (
                                                    <Badge tone="accent">
                                                        {t("Needs reply")}
                                                    </Badge>
                                                )}
                                                <span className="shrink-0 text-footnote text-fg-3">
                                                    {chat.date}
                                                </span>
                                            </span>
                                            {chat.preview && (
                                                <span className="line-clamp-2 text-footnote text-fg-2">
                                                    {chat.preview}
                                                </span>
                                            )}
                                        </Link>
                                    </li>
                                ))}
                            </ul>
                            </ScrollList>
                        </section>
                    )}

                    <CustomerHistory history={history} />

                    {profile.items.length > 0 && (
                        <Purchases items={profile.items} />
                    )}

                    <section className="flex flex-col gap-2">
                        <h2 className="px-4 text-footnote font-semibold text-fg-2">
                            {t("Order history")}
                        </h2>
                        <div className="overflow-hidden rounded-xl bg-surface shadow-card [&>*+*]:border-t [&>*+*]:border-separator">
                            {orders.length === 0 ? (
                                <EmptyState
                                    icon={<ClipboardList />}
                                    title={t("No orders yet")}
                                    description={t(
                                        "Orders for this customer will show up here.",
                                    )}
                                    className="py-10"
                                />
                            ) : (
                                orders.map((order) => (
                                    <Link
                                        prefetch
                                        key={order.id}
                                        href={route("orders.show", order.id)}
                                        className="flex min-h-14 items-center gap-3 px-4 py-2.5 transition-colors duration-100 hover:bg-surface-2/60 active:bg-surface-2"
                                    >
                                        <span className="flex min-w-0 flex-1 flex-col">
                                            <span className="text-callout text-fg tabular-nums">
                                                #{order.number}
                                            </span>
                                            <span className="text-footnote text-fg-3">
                                                {order.date} ·{" "}
                                                {t(":count items", {
                                                    count: order.itemsCount,
                                                })}
                                            </span>
                                        </span>
                                        <StatusBadge status={order.status} />
                                        <span className="w-20 text-right text-callout font-semibold text-fg tabular-nums">
                                            {formatMoney(order.total, locale)}
                                        </span>
                                    </Link>
                                ))
                            )}
                        </div>
                    </section>
                </div>
            </div>
        </Page>
    );
}

function Figure({
    label,
    value,
    tone,
}: {
    label: string;
    value: string;
    tone?: string;
}) {
    return (
        <div className="flex min-w-0 flex-col justify-between gap-2 p-4 sm:p-5">
            <dt className="text-footnote font-medium text-fg-2">{label}</dt>
            <dd className={cn("text-title text-fg tabular-nums", tone)}>
                {value}
            </dd>
        </div>
    );
}

function ContactButton({
    href,
    icon,
    label,
    external = false,
}: {
    href: string;
    icon: ReactNode;
    label: string;
    external?: boolean;
}) {
    return (
        <a
            href={href}
            {...(external
                ? { target: "_blank", rel: "noopener noreferrer" }
                : {})}
            className="pressable flex h-14 items-center justify-center gap-2 rounded-xl bg-surface text-callout font-semibold text-accent shadow-card hover:bg-surface-2 [&>svg]:size-5"
        >
            {icon}
            {label}
        </a>
    );
}

/** On the shop's blacklist: why, since when, and the way back. */
function BlacklistedNote({
    customer,
    canEdit,
}: {
    customer: CustomerDetail;
    canEdit: boolean;
}) {
    const t = useT();
    const [removing, setRemoving] = useState(false);
    const blacklist = customer.blacklist;

    if (!blacklist) {
        return null;
    }

    return (
        <div
            role="note"
            className="flex flex-col gap-3 rounded-xl bg-danger-soft p-4 sm:flex-row sm:items-center"
        >
            <Ban
                className="size-5 shrink-0 text-danger max-sm:hidden"
                aria-hidden="true"
            />
            <div className="min-w-0 flex-1">
                <p className="text-callout font-semibold text-danger">
                    {t("On the blacklist")}
                </p>
                <p className="mt-0.5 text-footnote text-pretty text-fg-2">
                    {blacklist.reason ??
                        t(
                            "The AI assistant does not answer this person. Their chats wait for you in “Blocked from AI”.",
                        )}
                </p>
                {(blacklist.since || blacklist.by) && (
                    <p className="mt-1 text-caption text-fg-3">
                        {[blacklist.since, blacklist.by]
                            .filter(Boolean)
                            .join(" · ")}
                    </p>
                )}
            </div>
            {canEdit && (
                <Button
                    variant="secondary"
                    size="sm"
                    loading={removing}
                    className="self-start sm:self-center"
                    onClick={() =>
                        router.delete(
                            route("customers.blacklist.destroy", customer.id),
                            {
                                preserveScroll: true,
                                onStart: () => setRemoving(true),
                                onFinish: () => setRemoving(false),
                            },
                        )
                    }
                >
                    {t("Remove from blacklist")}
                </Button>
            )}
        </div>
    );
}

/** Puts the person on the blacklist, with an optional reason the team will see. */
function AddToBlacklist({ customerId }: { customerId: number }) {
    const t = useT();
    const [open, setOpen] = useState(false);
    const form = useForm({ reason: "" });

    if (!open) {
        return (
            <Button
                variant="secondary"
                onClick={() => setOpen(true)}
                icon={<Ban className="size-4.5" />}
                className="self-start max-lg:order-last"
            >
                {t("Add to blacklist")}
            </Button>
        );
    }

    return (
        <form
            className="flex flex-col gap-3 rounded-xl bg-surface p-5 shadow-card max-lg:order-last"
            onSubmit={(event) => {
                event.preventDefault();
                form.post(route("customers.blacklist", customerId), {
                    preserveScroll: true,
                    onSuccess: () => setOpen(false),
                });
            }}
        >
            <p className="text-callout text-pretty text-fg">
                {t(
                    "The AI assistant will stop answering this person in every chat. You can still reply yourself.",
                )}
            </p>
            <TextArea
                label={t("Reason (optional)")}
                value={form.data.reason}
                onChange={(event) => form.setData("reason", event.target.value)}
                error={form.errors.reason}
                rows={2}
                maxLength={300}
                placeholder={t("e.g. Orders and never picks up")}
            />
            <div className="flex flex-wrap gap-2">
                <Button
                    type="submit"
                    variant="danger"
                    loading={form.processing}
                    icon={<Ban className="size-4.5" />}
                >
                    {t("Add to blacklist")}
                </Button>
                <Button variant="secondary" onClick={() => setOpen(false)}>
                    {t("Cancel")}
                </Button>
            </div>
        </form>
    );
}
/** Where the buyer stands: new, returning, loyal, slipping away or lost. */
function SegmentBadge({ segment }: { segment: Segment }) {
    const t = useT();

    return (
        <Link
            prefetch
            href={route("customers.index", { segment })}
            className="inline-flex shrink-0 items-center gap-1.5 rounded-full bg-surface-2 px-2.5 py-0.5 text-caption font-semibold text-fg-2 hover:text-fg"
        >
            <ToneDot tone={SEGMENTS[segment].tone} />
            {t(SEGMENTS[segment].label)}
        </Link>
    );
}

/** Buying habits: when they last bought, how often, how much, what and in which size. */
function Habits({ profile }: { profile: CustomerProfile }) {
    const t = useT();
    const locale = useLocale();

    const facts: { label: string; value: string; detail?: string }[] = [
        {
            label: t("Last order"),
            value:
                profile.daysSinceLast === 0
                    ? t("Today")
                    : t(":count days ago", {
                          count: profile.daysSinceLast ?? 0,
                      }),
            detail: profile.lastOrder ?? undefined,
        },
        ...(profile.averageGapDays !== null
            ? [
                  {
                      label: t("Orders about every"),
                      value: t(":count days", {
                          count: Math.max(1, profile.averageGapDays),
                      }),
                      detail: t("since :date", {
                          date: profile.firstOrder ?? "",
                      }),
                  },
              ]
            : []),
        ...(profile.averageOrder !== null
            ? [
                  {
                      label: t("Average order"),
                      value: formatMoney(profile.averageOrder, locale),
                      detail: t(":count orders", { count: profile.orders }),
                  },
              ]
            : []),
        {
            label: t("Items bought"),
            value: String(profile.units),
            detail:
                profile.returnedOrders > 0
                    ? t(":count returned orders", {
                          count: profile.returnedOrders,
                      })
                    : undefined,
        },
        ...(profile.favouriteCategory
            ? [{ label: t("Buys most"), value: profile.favouriteCategory }]
            : []),
        ...(profile.usualSize
            ? [{ label: t("Usual size"), value: profile.usualSize }]
            : []),
    ];

    return (
        <section className="flex flex-col gap-2">
            <h2 className="px-4 text-footnote font-semibold text-fg-2">
                {t("Buying habits")}
            </h2>
            <dl
                className={cn(
                    "stat-strip grid-cols-2",
                    facts.length === 4 ? "sm:grid-cols-4" : "sm:grid-cols-3",
                )}
            >
                {facts.map((fact) => (
                    <div
                        key={fact.label}
                        className="flex min-w-0 flex-col gap-1 p-4"
                    >
                        <dt className="text-footnote font-medium text-fg-2">
                            {fact.label}
                        </dt>
                        <dd className="text-headline text-pretty text-fg tabular-nums">
                            {fact.value}
                        </dd>
                        {fact.detail && (
                            <dd className="text-caption text-fg-3">
                                {fact.detail}
                            </dd>
                        )}
                    </div>
                ))}
            </dl>
        </section>
    );
}

/** Every item the buyer ordered, newest first; items on cancelled or returned orders are dimmed. */
function Purchases({ items }: { items: CustomerProfile["items"] }) {
    const t = useT();
    const locale = useLocale();
    const [expanded, setExpanded] = useState(false);
    const shown = expanded ? items : items.slice(0, 8);

    return (
        <section className="flex flex-col gap-2">
            <h2 className="px-4 text-footnote font-semibold text-fg-2">
                {t("What they bought")}
            </h2>
            <ul className="overflow-hidden rounded-xl bg-surface shadow-card [&>*+*]:border-t [&>*+*]:border-separator">
                {shown.map((item, index) => {
                    const notSold =
                        item.status === "cancelled" ||
                        item.status === "returned";

                    return (
                        <li key={`${item.orderId}-${index}`}>
                            <Link
                                prefetch
                                href={route("orders.show", item.orderId)}
                                className={cn(
                                    "flex min-h-14 items-center gap-3 px-4 py-2.5 transition-colors duration-100 hover:bg-surface-2/60 active:bg-surface-2",
                                    notSold && "opacity-60",
                                )}
                            >
                                <span className="flex min-w-0 flex-1 flex-col">
                                    <span
                                        className={cn(
                                            "text-callout text-fg",
                                            notSold &&
                                                "line-through decoration-fg-3",
                                        )}
                                    >
                                        {item.name}
                                    </span>
                                    <span className="text-footnote text-fg-3">
                                        {[
                                            item.variant,
                                            item.date,
                                            `#${item.orderNumber}`,
                                        ]
                                            .filter(Boolean)
                                            .join(" · ")}
                                    </span>
                                </span>
                                {notSold && (
                                    <StatusBadge status={item.status} />
                                )}
                                <span className="shrink-0 text-right text-callout text-fg tabular-nums">
                                    {item.qty > 1 && (
                                        <span className="text-fg-3">
                                            {item.qty} ×{" "}
                                        </span>
                                    )}
                                    {formatMoney(item.price, locale)}
                                </span>
                            </Link>
                        </li>
                    );
                })}
            </ul>
            {items.length > 8 && (
                <button
                    type="button"
                    onClick={() => setExpanded((value) => !value)}
                    className="hit-area self-start px-4 text-footnote font-semibold text-accent hover:underline"
                >
                    {expanded
                        ? t("Show less")
                        : t("Show all :count", { count: items.length })}
                </button>
            )}
        </section>
    );
}
