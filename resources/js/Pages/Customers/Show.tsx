import { confirmDialog } from "@/Components/ui/Dialogs";
import { InfiniteScroll as ScrollList } from "@inertiajs/react";
import { CustomerHistory, type HistoryEvent } from "@/Components/customers/History";
import { Link, router } from "@inertiajs/react";
import {
    Ban,
    ChevronRight,
    Flame,
    MapPin,
    MessageCircle,
    Pencil,
    Phone,
    Plus,
    Snowflake,
    StickyNote,
    Sun,
    Trash2,
    TriangleAlert,
    UserCheck,
    UserX,
    type LucideIcon,
} from "lucide-react";
import type { ReactNode } from "react";
import { ChannelMark } from "@/Components/icons/ChannelMark";
import { Page } from "@/Components/Page";
import { PageHeader } from "@/Components/PageHeader";
import { Badge } from "@/Components/ui/Badge";
import { Button, LinkButton } from "@/Components/ui/Button";
import { SegmentedControl } from "@/Components/ui/SegmentedControl";
import { Group, Row } from "@/Components/ui/Group";
import { cn } from "@/lib/cn";
import { useLocale, useT } from "@/lib/i18n";
import { useForm } from "@inertiajs/react";
import { useState } from "react";
import { TextArea } from "@/Components/ui/TextArea";
import { formatMoney } from "@/lib/money";
import { LeadBadge } from "./Index";
import {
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
    const hasFigures =
        !customer.isLead || ordersCount > 0 || customer.refusedCount > 0;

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
                subtitle={
                    <span className="flex flex-wrap items-center gap-x-3 gap-y-2 pt-1.5 text-footnote">
                        {customer.isLead && <LeadBadge />}
                        {profile.segment && (
                            <SegmentBadge segment={profile.segment} />
                        )}
                        <span>
                            {customer.isLead
                                ? t("First wrote :date", {
                                      date: customer.since,
                                  })
                                : t("Customer since :date", {
                                      date: customer.since,
                                  })}
                        </span>
                        {customer.sourceChannel && (
                            <ChannelLabel channel={customer.sourceChannel} />
                        )}
                        {customer.lastContact && (
                            <span>
                                {t("Last chat :when", {
                                    when: customer.lastContact,
                                })}
                            </span>
                        )}
                    </span>
                }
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

            {/* Desktop: what is going on with this person on the left, who they are on the right; both start on one line.
                Phones: one column, with the ways to reach them near the top (the order classes). */}
            <div className="flex flex-col gap-7 lg:grid lg:grid-cols-[minmax(0,1fr)_20rem] lg:items-start lg:gap-6 xl:grid-cols-[minmax(0,1fr)_23rem]">
                <div className="contents lg:flex lg:min-w-0 lg:flex-col lg:gap-7">
                    {customer.blacklist && (
                        <BlacklistedNote
                            customer={customer}
                            canEdit={canEdit}
                        />
                    )}

                    {customer.isRisky && (
                        <div
                            role="note"
                            className="order-1 flex items-start gap-3 rounded-xl bg-warning-soft p-4 text-warning"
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
                        <Interest
                            customer={customer}
                            canEdit={canEdit}
                            onBought={() => setStage("customer")}
                        />
                    )}

                    {/* Someone who has not bought has no figures: three zeros would say nothing. */}
                    {hasFigures && (
                        <dl
                            className={cn(
                                "stat-strip order-2",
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
                    )}

                    {profile.orders > 0 && <Habits profile={profile} />}

                    {chats.data.length > 0 && (
                        <Section
                            title={t("Chats")}
                            className={customer.isLead ? "order-5" : "order-8"}
                        >
                            <div>
                            <ScrollList data="chats" onlyNext preserveUrl itemsElement="#customer-chats">
                                <ul id="customer-chats" className={LIST}>
                                    {chats.data.map((chat) => (
                                        <li key={chat.id}>
                                            <Link
                                                prefetch
                                                href={route("inbox.show", chat.id)}
                                                className={cn(LIST_ROW, "py-3.5")}
                                            >
                                                <span className="flex min-w-0 flex-1 flex-col gap-1">
                                                    <span className="flex flex-wrap items-center gap-x-2.5 gap-y-1">
                                                        <IntentBadge
                                                            intent={chat.intent}
                                                            size="sm"
                                                        />
                                                        {chat.status === "open" && (
                                                            <Badge tone="accent">
                                                                {t("Needs reply")}
                                                            </Badge>
                                                        )}
                                                        <span className="ml-auto shrink-0 text-footnote text-fg-3">
                                                            {chat.date}
                                                        </span>
                                                    </span>
                                                    {chat.preview && (
                                                        <span className="line-clamp-2 text-callout text-fg-2">
                                                            {chat.preview}
                                                        </span>
                                                    )}
                                                </span>
                                                <ChevronRight
                                                    className="nudge size-4 shrink-0 text-fg-3"
                                                    aria-hidden="true"
                                                />
                                            </Link>
                                        </li>
                                    ))}
                                </ul>
                            </ScrollList>
                            </div>
                        </Section>
                    )}

                    {profile.items.length > 0 && (
                        <Purchases items={profile.items} />
                    )}

                    <Section title={t("Order history")} className="order-7">
                        <div className={LIST}>
                            {orders.length === 0 ? (
                                <p className="px-5 py-4 text-callout text-fg-3">
                                    {t("No orders yet")}
                                </p>
                            ) : (
                                orders.map((order) => (
                                    <Link
                                        prefetch
                                        key={order.id}
                                        href={route("orders.show", order.id)}
                                        className={cn(LIST_ROW, "flex-wrap gap-y-1.5")}
                                    >
                                        <span className="flex min-w-32 flex-1 flex-col">
                                            <span className="text-callout font-medium text-fg tabular-nums">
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
                                        <span className="ml-auto min-w-16 text-right text-callout font-semibold text-fg tabular-nums">
                                            {formatMoney(order.total, locale)}
                                        </span>
                                    </Link>
                                ))
                            )}
                        </div>
                    </Section>
                </div>

                <div className="contents lg:flex lg:min-w-0 lg:flex-col lg:gap-7">
                    <Contacts customer={customer} />
                    <div className="order-9 empty:hidden">
                        <CustomerHistory history={history} />
                    </div>
                    <Manage
                        customer={customer}
                        canBlacklist={canEdit && !customer.blacklist}
                        onDelete={canDelete ? destroy : undefined}
                    />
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

/** Panels of rows, and one row that opens something. */
const LIST =
    "overflow-hidden rounded-xl bg-surface shadow-card [&>*+*]:border-t [&>*+*]:border-line";
const LIST_ROW =
    "group flex min-h-14 items-center gap-3 px-5 py-2.5 transition-colors duration-150 hover:bg-surface-2/70 active:bg-surface-2";

/** A titled block; every heading on the page sits on the same line as the ones of Group. */
function Section({
    title,
    className,
    children,
}: {
    title: string;
    className?: string;
    children: ReactNode;
}) {
    return (
        <section className={cn("flex flex-col gap-2.5", className)}>
            <h2 className="px-1 text-footnote font-medium text-fg-3">{title}</h2>
            {children}
        </section>
    );
}

/** Someone who wrote but has not bought: how interested they are, and the step to a customer. */
function Interest({
    customer,
    canEdit,
    onBought,
}: {
    customer: CustomerDetail;
    canEdit: boolean;
    onBought: () => void;
}) {
    const t = useT();

    return (
        <section className="order-1 flex flex-col gap-4 rounded-xl bg-surface p-5 shadow-card">
            <div className="flex flex-col gap-1">
                <h2 className="text-headline text-fg">{t("How interested")}</h2>
                <p className="text-callout text-pretty text-fg-2">
                    {customer.leadReason ??
                        t("Wrote to you but has not bought yet.")}
                </p>
            </div>
            {canEdit ? (
                <div className="flex flex-wrap items-center gap-3">
                    <SegmentedControl<LeadLevel>
                        label={t("How interested")}
                        value={customer.leadLevel ?? "none"}
                        onChange={(level) =>
                            router.patch(
                                route("customers.lead", customer.id),
                                { level },
                                { preserveScroll: true },
                            )
                        }
                        options={LEVELS.map(({ value, label, icon: Icon, tone }) => ({
                            value,
                            ariaLabel: t(label),
                            label: (
                                <>
                                    <Icon
                                        className={cn(
                                            "max-xl:hidden",
                                            value === customer.leadLevel && tone,
                                        )}
                                        aria-hidden="true"
                                    />
                                    <span>{t(label)}</span>
                                </>
                            ),
                        }))}
                        className="min-h-11 flex-[1_1_20rem]"
                    />
                    <Button
                        variant="secondary"
                        onClick={onBought}
                        icon={<UserCheck className="size-4.5" />}
                        className="max-sm:w-full"
                    >
                        {t("Became a customer")}
                    </Button>
                </div>
            ) : (
                <LeadStatusBadge
                    status={customer.leadStatus}
                    className="self-start"
                />
            )}
        </section>
    );
}

const LEVELS: {
    value: LeadLevel;
    label: string;
    icon: LucideIcon;
    tone: string;
}[] = [
    { value: "hot", label: "Hot", icon: Flame, tone: "text-danger" },
    { value: "warm", label: "Warm", icon: Sun, tone: "text-warning" },
    { value: "cold", label: "Cold", icon: Snowflake, tone: "text-accent" },
    { value: "none", label: "Not a lead", icon: UserX, tone: "text-fg-2" },
];

/** How to reach them and where to send the parcel; what is not known is said once, quietly. */
function Contacts({ customer }: { customer: CustomerDetail }) {
    const t = useT();
    const address = [customer.city, customer.address].filter(Boolean).join(", ");

    return (
        <div className={cn(LIST, "order-3")}>
            {customer.phoneE164 && (
                <>
                    <ContactRow
                        href={`tel:${customer.phoneE164}`}
                        icon={<Phone />}
                        label={t("Phone")}
                        value={customer.phone ?? customer.phoneE164}
                    />
                    <ContactRow
                        href={`https://wa.me/${customer.phoneE164.replace("+", "")}`}
                        icon={<MessageCircle />}
                        label="WhatsApp"
                        value={t("Open chat")}
                    />
                </>
            )}
            {customer.instagram && (
                <ContactRow
                    href={`https://instagram.com/${encodeURIComponent(customer.instagram)}`}
                    icon={<ChannelMark channel="instagram" />}
                    label="Instagram"
                    value={`@${customer.instagram}`}
                />
            )}
            {!customer.phoneE164 && (
                <ContactRow icon={<Phone />} label={t("Phone")} />
            )}
            <ContactRow
                icon={<MapPin />}
                label={t("Address")}
                value={address || undefined}
            />
            {customer.notes && (
                <ContactRow
                    icon={<StickyNote />}
                    label={t("Notes")}
                    value={customer.notes}
                />
            )}
        </div>
    );
}

function ContactRow({
    icon,
    label,
    value,
    href,
}: {
    icon: ReactNode;
    label: string;
    /** Missing: not known yet. */
    value?: string;
    href?: string;
}) {
    const t = useT();
    const content = (
        <>
            <span
                className="flex size-8 shrink-0 items-center justify-center text-fg-3 transition-colors duration-150 group-hover:text-fg [&>svg]:size-5 [&>svg]:stroke-[1.8]"
                aria-hidden="true"
            >
                {icon}
            </span>
            <span className="flex min-w-0 flex-1 flex-col">
                <span className="text-footnote text-fg-3">{label}</span>
                <span
                    className={cn(
                        "text-callout wrap-break-word whitespace-pre-line tabular-nums",
                        value ? "text-fg" : "text-fg-3",
                    )}
                >
                    {value ?? t("Not added yet")}
                </span>
            </span>
        </>
    );

    if (!href) {
        return (
            <div className="flex min-h-14 items-center gap-3 px-5 py-2.5">
                {content}
            </div>
        );
    }

    return (
        <a
            href={href}
            {...(href.startsWith("tel:")
                ? {}
                : { target: "_blank", rel: "noopener noreferrer" })}
            className={LIST_ROW}
        >
            {content}
            <ChevronRight
                className="nudge size-4 shrink-0 text-fg-3"
                aria-hidden="true"
            />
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
            className="order-1 flex flex-col gap-3 rounded-xl bg-danger-soft p-4 sm:flex-row sm:items-center"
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

/** The rarely used steps, kept quiet at the end: the blacklist (with an optional reason the team will see) and deleting. */
function Manage({
    customer,
    canBlacklist,
    onDelete,
}: {
    customer: CustomerDetail;
    canBlacklist: boolean;
    onDelete?: () => void;
}) {
    const t = useT();
    const [open, setOpen] = useState(false);
    const form = useForm({ reason: "" });

    if (!canBlacklist && !onDelete) {
        return null;
    }

    return (
        <Group title={t("Manage")} className="order-10">
            {canBlacklist && !open && (
                <Row
                    icon={<Ban />}
                    label={t("Add to blacklist")}
                    onClick={() => setOpen(true)}
                />
            )}
            {canBlacklist && open && (
                <form
                    className="flex flex-col gap-3 p-5"
                    onSubmit={(event) => {
                        event.preventDefault();
                        form.post(route("customers.blacklist", customer.id), {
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
                        onChange={(event) =>
                            form.setData("reason", event.target.value)
                        }
                        error={form.errors.reason}
                        rows={2}
                        maxLength={300}
                        placeholder={t("e.g. Orders and never picks up")}
                    />
                    <div className="flex flex-wrap gap-2">
                        <Button
                            type="submit"
                            variant="danger"
                            size="sm"
                            loading={form.processing}
                        >
                            {t("Add to blacklist")}
                        </Button>
                        <Button
                            variant="secondary"
                            size="sm"
                            onClick={() => setOpen(false)}
                        >
                            {t("Cancel")}
                        </Button>
                    </div>
                </form>
            )}
            {onDelete && (
                <Row
                    icon={<Trash2 />}
                    label={t("Delete customer")}
                    onClick={onDelete}
                    danger
                />
            )}
        </Group>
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
        <Section title={t("Buying habits")} className="order-4">
            <dl
                className={cn(
                    "stat-strip grid-cols-2",
                    facts.length === 4 ? "sm:grid-cols-4" : "sm:grid-cols-3",
                )}
            >
                {facts.map((fact) => (
                    <div
                        key={fact.label}
                        className="flex min-w-0 flex-col gap-1 p-4 sm:p-5"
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
        </Section>
    );
}

/** Every item the buyer ordered, newest first; items on cancelled or returned orders are dimmed. */
function Purchases({ items }: { items: CustomerProfile["items"] }) {
    const t = useT();
    const locale = useLocale();
    const [expanded, setExpanded] = useState(false);
    const shown = expanded ? items : items.slice(0, 8);

    return (
        <Section title={t("What they bought")} className="order-6">
            <ul className={LIST}>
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
                                    LIST_ROW,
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
                    className="hit-area self-start px-1 text-footnote font-semibold text-accent hover:underline"
                >
                    {expanded
                        ? t("Show less")
                        : t("Show all :count", { count: items.length })}
                </button>
            )}
        </Section>
    );
}
