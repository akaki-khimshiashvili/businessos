import { Link, router } from "@inertiajs/react";
import {
    AtSign,
    ClipboardList,
    MapPin,
    MessageCircle,
    Pencil,
    Phone,
    StickyNote,
    Trash2,
    TriangleAlert,
    UserCheck,
} from "lucide-react";
import type { ReactNode } from "react";
import { PageHeader } from "@/Components/PageHeader";
import { Badge } from "@/Components/ui/Badge";
import { Button, LinkButton } from "@/Components/ui/Button";
import { EmptyState } from "@/Components/ui/EmptyState";
import { Group, Row } from "@/Components/ui/Group";
import { cn } from "@/lib/cn";
import { useLocale, useT } from "@/lib/i18n";
import { formatGel } from "@/lib/money";
import { Avatar, LeadBadge } from "./Index";
import { ChannelLabel, IntentBadge, type ChatChannel, type ChatIntent } from "@/Components/inbox/shared";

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

type OrderStatus =
    | "new"
    | "confirmed"
    | "packed"
    | "sent"
    | "delivered"
    | "returned"
    | "cancelled";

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
    chats: CustomerChat[];
    canEdit: boolean;
    canDelete: boolean;
}

const STATUS_BADGES: Record<
    OrderStatus,
    {
        label: string;
        tone: "neutral" | "accent" | "success" | "warning" | "danger";
    }
> = {
    new: { label: "New", tone: "accent" },
    confirmed: { label: "Confirmed", tone: "accent" },
    packed: { label: "Packed", tone: "accent" },
    sent: { label: "Sent", tone: "neutral" },
    delivered: { label: "Delivered", tone: "success" },
    returned: { label: "Returned", tone: "warning" },
    cancelled: { label: "Cancelled", tone: "neutral" },
};

function OrderStatusBadge({ status }: { status: OrderStatus }) {
    const t = useT();

    return (
        <Badge tone={STATUS_BADGES[status].tone}>
            {t(STATUS_BADGES[status].label)}
        </Badge>
    );
}

export default function CustomerShow({
    customer,
    orders,
    ordersCount,
    chats,
    canEdit,
    canDelete,
}: Props) {
    const t = useT();
    const locale = useLocale();
    const whatsapp = customer.phoneE164
        ? `https://wa.me/${customer.phoneE164.replace("+", "")}`
        : null;

    const setStage = (stage: "lead" | "customer") => {
        router.patch(route("customers.stage", customer.id), { stage }, { preserveScroll: true });
    };

    const destroy = () => {
        if (
            window.confirm(
                t("Delete :name? This cannot be undone.", {
                    name: customer.name,
                }),
            )
        ) {
            router.delete(route("customers.destroy", customer.id));
        }
    };

    return (
        <>
            <PageHeader
                back={{ href: route("customers.index"), label: t("Customers") }}
                title={customer.name}
                actions={
                    canEdit && (
                        <LinkButton
                            href={route("customers.edit", customer.id)}
                            variant="secondary"
                            size="sm"
                            icon={<Pencil className="size-4" />}
                        >
                            {t("Edit")}
                        </LinkButton>
                    )
                }
            />

            {/* Desktop: profile on the left, order history on the right. Phones keep one column. */}
            <div className="flex flex-col gap-7 lg:grid lg:grid-cols-2 lg:items-start lg:gap-6 xl:grid-cols-[minmax(0,3fr)_minmax(0,2fr)]">
                <div className="contents lg:flex lg:flex-col lg:gap-7">
                    {customer.isRisky && (
                        <div
                            role="note"
                            className="flex items-start gap-3 rounded-2xl bg-warning-soft p-4 text-warning"
                        >
                            <TriangleAlert
                                className="mt-0.5 size-5 shrink-0"
                                aria-hidden="true"
                            />
                            <div>
                                <p className="text-callout font-semibold">
                                    {t("Refused :count deliveries", {
                                        count: customer.refusedCount,
                                    })}
                                </p>
                                <p className="mt-0.5 text-footnote text-fg-2">
                                    {t(
                                        "Consider asking for prepayment before sending.",
                                    )}
                                </p>
                            </div>
                        </div>
                    )}

                    {customer.isLead && (
                        <div className="flex flex-col gap-3 rounded-3xl bg-surface p-5 shadow-card sm:flex-row sm:items-center">
                            <div className="flex min-w-0 flex-1 flex-col items-start gap-1">
                                <LeadBadge />
                                <p className="text-callout text-fg">
                                    {t("Wrote to you but has not bought yet.")}
                                </p>
                                <p className="flex flex-wrap items-center gap-x-2 text-footnote text-fg-3">
                                    {customer.sourceChannel && <ChannelLabel channel={customer.sourceChannel} />}
                                    {customer.lastContact && <span>{t("Last chat :when", { when: customer.lastContact })}</span>}
                                </p>
                            </div>
                            {canEdit && (
                                <Button onClick={() => setStage("customer")} icon={<UserCheck className="size-4.5" />} className="sm:shrink-0">
                                    {t("Became a customer")}
                                </Button>
                            )}
                        </div>
                    )}

                    {/* Bento: identity tile spans wide, numbers sit in small tiles beside it. */}
                    <div className="grid grid-cols-2 gap-3 sm:grid-cols-4">
                        <div className="col-span-2 flex items-center gap-4 rounded-3xl bg-surface p-5 shadow-card">
                            <Avatar name={customer.name} size="lg" />
                            <div className="min-w-0">
                                <p className="truncate text-headline text-fg">
                                    {customer.name}
                                </p>
                                {customer.phone && (
                                    <p className="text-callout text-fg-2 tabular-nums">
                                        {customer.phone}
                                    </p>
                                )}
                                <p className="text-footnote text-fg-3">
                                    {customer.isLead
                                        ? t("First wrote :date", { date: customer.since })
                                        : t("Customer since :date", {
                                              date: customer.since,
                                          })}
                                </p>
                            </div>
                        </div>
                        <Tile label={t("Orders")} value={String(ordersCount)} />
                        {customer.totalSpent !== null ? (
                            <Tile
                                label={t("Spent")}
                                value={formatGel(customer.totalSpent, locale)}
                            />
                        ) : (
                            <Tile
                                label={t("Refused")}
                                value={String(customer.refusedCount)}
                                tone={
                                    customer.isRisky
                                        ? "text-warning"
                                        : undefined
                                }
                            />
                        )}
                        {customer.totalSpent !== null && (
                            <Tile
                                label={t("Refused")}
                                value={String(customer.refusedCount)}
                                tone={
                                    customer.isRisky
                                        ? "text-warning"
                                        : undefined
                                }
                                className="col-span-2 sm:col-span-4"
                                inline
                            />
                        )}
                    </div>

                    {(customer.phoneE164 || customer.instagram) && (
                        <div className="grid grid-cols-2 gap-3 sm:grid-cols-3">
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
                {chats.length > 0 && (
                    <section className={cn("flex flex-col gap-2", !customer.isLead && "order-last")}>
                        <h2 className="px-4 text-footnote font-semibold text-fg-2">
                            {t("Chats")}
                        </h2>
                        <ul className="overflow-hidden rounded-2xl bg-surface shadow-card [&>*+*]:border-t [&>*+*]:border-separator">
                            {chats.map((chat) => (
                                <li key={chat.id}>
                                    <Link
                                        href={route("inbox.show", chat.id)}
                                        className="flex flex-col gap-1.5 px-4 py-3 transition-colors duration-100 hover:bg-surface-2/60 active:bg-surface-2"
                                    >
                                        <span className="flex items-center gap-2">
                                            <span className="min-w-0 flex-1">
                                                <IntentBadge intent={chat.intent} size="sm" />
                                            </span>
                                            {chat.status === "open" && <Badge tone="accent">{t("Needs reply")}</Badge>}
                                            <span className="shrink-0 text-footnote text-fg-3">{chat.date}</span>
                                        </span>
                                        {chat.preview && <span className="line-clamp-2 text-footnote text-fg-2">{chat.preview}</span>}
                                    </Link>
                                </li>
                            ))}
                        </ul>
                    </section>
                )}

                <section className="flex flex-col gap-2">
                    <h2 className="px-4 text-footnote font-semibold text-fg-2">
                        {t("Order history")}
                    </h2>
                    <div className="overflow-hidden rounded-2xl bg-surface shadow-card [&>*+*]:border-t [&>*+*]:border-separator">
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
                                <div
                                    key={order.id}
                                    className="flex min-h-14 items-center gap-3 px-4 py-2.5"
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
                                    <OrderStatusBadge status={order.status} />
                                    <span className="w-20 text-right text-callout font-semibold text-fg tabular-nums">
                                        {formatGel(order.total, locale)}
                                    </span>
                                </div>
                            ))
                        )}
                    </div>
                </section>
                </div>
            </div>
        </>
    );
}

function Tile({
    label,
    value,
    tone,
    className,
    inline = false,
}: {
    label: string;
    value: string;
    tone?: string;
    className?: string;
    inline?: boolean;
}) {
    return (
        <div
            className={cn(
                "flex rounded-3xl bg-surface p-5 shadow-card",
                inline
                    ? "items-center justify-between"
                    : "flex-col justify-between gap-3",
                className,
            )}
        >
            <span className="text-footnote font-medium text-fg-2">{label}</span>
            <span className={cn("text-title text-fg tabular-nums", tone)}>
                {value}
            </span>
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
            className="pressable flex h-14 items-center justify-center gap-2 rounded-2xl bg-surface text-callout font-semibold text-accent shadow-card hover:bg-surface-2 [&>svg]:size-5"
        >
            {icon}
            {label}
        </a>
    );
}
