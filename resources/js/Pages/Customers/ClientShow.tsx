import { confirmDialog } from "@/Components/ui/Dialogs";
import { InfiniteScroll, Link, router, useForm } from "@inertiajs/react";
import { AtSign, Ban, Pencil, Phone, StickyNote, Trash2, UserCheck, UserRound } from "lucide-react";
import { useState } from "react";
import { CustomerHistory, type HistoryEvent } from "@/Components/customers/History";
import { ChannelLabel, type ChatChannel } from "@/Components/inbox/shared";
import {
    LeadLevelMenu,
    LeadStatusBadge,
    type LeadLevel,
    type LeadStatus,
} from "@/Components/inbox/leads";
import { Page } from "@/Components/Page";
import { PageHeader } from "@/Components/PageHeader";
import { Badge } from "@/Components/ui/Badge";
import { Button, LinkButton } from "@/Components/ui/Button";
import { Group, Row } from "@/Components/ui/Group";
import { TextArea } from "@/Components/ui/TextArea";
import { useT } from "@/lib/i18n";
import { Avatar } from "./Index";

interface Person {
    id: number;
    name: string;
    phone: string | null;
    phoneE164: string | null;
    instagram: string | null;
    notes: string | null;
    isLead: boolean;
    leadStatus: LeadStatus | null;
    leadLevel: LeadLevel | null;
    leadReason: string | null;
    blacklist: { reason: string | null; since: string | null; by: string | null } | null;
    sourceChannel: ChatChannel | null;
    lastContact: string | null;
    since: string;
}

interface Props {
    customer: Person;
    history: { data: HistoryEvent[] };
    chats: {
        data: {
            id: number;
            status: "open" | "done";
            channel: ChatChannel;
            preview: string;
            date: string;
        }[];
    };
    canEdit: boolean;
    canDelete: boolean;
}

/** One person who wrote to an AI responder: how interested they are, how to reach them and their chats. */
export default function ClientShow({ customer, history, chats, canEdit, canDelete }: Props) {
    const t = useT();
    const setStage = (stage: "lead" | "customer") =>
        router.patch(route("customers.stage", customer.id), { stage }, { preserveScroll: true });

    const destroy = async () => {
        if (await confirmDialog({ message: t("Delete :name? This cannot be undone.", { name: customer.name }), confirmLabel: t("Delete") })) {
            router.delete(route("customers.destroy", customer.id));
        }
    };

    return (
        <Page>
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

            <div className="flex flex-col gap-6 lg:grid lg:grid-cols-2 lg:items-start lg:gap-8">
                <div className="flex flex-col gap-6">
                    {customer.blacklist && <BlacklistedNote customer={customer} canEdit={canEdit} />}

                    <section className="flex flex-col gap-4 rounded-xl bg-surface p-5 shadow-card">
                        <div className="flex items-center gap-4">
                            <Avatar name={customer.name} size="lg" />
                            <div className="flex min-w-0 flex-col items-start gap-1">
                                <span className="max-w-full text-headline wrap-break-word text-fg">
                                    {customer.name}
                                </span>
                                <LeadStatusBadge status={customer.leadStatus} />
                                <span className="flex flex-wrap items-center gap-x-2 text-footnote text-fg-3">
                                    {customer.sourceChannel && <ChannelLabel channel={customer.sourceChannel} />}
                                    <span>
                                        {customer.lastContact
                                            ? t("Last chat :when", { when: customer.lastContact })
                                            : t("Added :date", { date: customer.since })}
                                    </span>
                                </span>
                            </div>
                        </div>

                        {customer.isLead && customer.leadReason && (
                            <p className="text-callout text-pretty text-fg-2">{customer.leadReason}</p>
                        )}

                        {canEdit && customer.isLead && (
                            <>
                                <LeadLevelMenu
                                    level={customer.leadLevel}
                                    url={route("customers.lead", customer.id)}
                                    method="patch"
                                />
                                <Button
                                    onClick={() => setStage("customer")}
                                    icon={<UserCheck className="size-4.5" />}
                                >
                                    {t("Became a client")}
                                </Button>
                            </>
                        )}
                        {canEdit && !customer.isLead && (
                            <Button variant="secondary" onClick={() => setStage("lead")} icon={<UserRound className="size-4.5" />}>
                                {t("Move back to leads")}
                            </Button>
                        )}
                    </section>

                    {(customer.phoneE164 || customer.instagram || customer.notes) && (
                        <Group title={t("Contacts and notes")}>
                            {customer.phoneE164 && (
                                <Row
                                    icon={<Phone />}
                                    iconTint="bg-[#34c759]"
                                    label={customer.phone ?? customer.phoneE164}
                                    href={`tel:${customer.phoneE164}`}
                                />
                            )}
                            {customer.instagram && (
                                <Row icon={<AtSign />} iconTint="bg-[#d62976]" label={`@${customer.instagram}`} />
                            )}
                            {customer.notes && (
                                <Row
                                    icon={<StickyNote />}
                                    iconTint="bg-fg-3"
                                    label={<span className="whitespace-pre-line">{customer.notes}</span>}
                                />
                            )}
                        </Group>
                    )}
                </div>

                <div className="flex flex-col gap-6">
                    <CustomerHistory history={history} />

                    {chats.data.length > 0 && (
                        <section className="flex flex-col gap-2">
                            <h2 className="px-4 text-footnote font-semibold text-fg-2">{t("Chats")}</h2>
                            <InfiniteScroll data="chats" onlyNext preserveUrl itemsElement="#person-chats">
                            <ul id="person-chats" className="overflow-hidden rounded-xl bg-surface shadow-card [&>*+*]:border-t [&>*+*]:border-separator">
                                {chats.data.map((chat) => (
                                    <li key={chat.id}>
                                        <Link
                                            prefetch
                                            href={route("inbox.show", chat.id)}
                                            className="flex flex-col gap-1.5 px-4 py-3 transition-colors duration-100 hover:bg-surface-2/60 active:bg-surface-2"
                                        >
                                            <span className="flex flex-wrap items-center gap-x-2 gap-y-1">
                                                <ChannelLabel channel={chat.channel} className="min-w-0 flex-1 text-footnote" />
                                                {chat.status === "open" && <Badge tone="accent">{t("Needs reply")}</Badge>}
                                                <span className="shrink-0 text-footnote text-fg-3">{chat.date}</span>
                                            </span>
                                            {chat.preview && (
                                                <span className="line-clamp-2 text-footnote text-fg-2">{chat.preview}</span>
                                            )}
                                        </Link>
                                    </li>
                                ))}
                            </ul>
                            </InfiniteScroll>
                        </section>
                    )}

                    {canEdit && !customer.blacklist && <AddToBlacklist customerId={customer.id} />}

                    {canDelete && (
                        <Button
                            variant="danger-soft"
                            onClick={destroy}
                            icon={<Trash2 className="size-4.5" />}
                            className="self-start"
                        >
                            {t("Delete customer")}
                        </Button>
                    )}
                </div>
            </div>
        </Page>
    );
}

function BlacklistedNote({ customer, canEdit }: { customer: Person; canEdit: boolean }) {
    const t = useT();
    const blacklist = customer.blacklist;

    if (!blacklist) {
        return null;
    }

    return (
        <div role="note" className="flex flex-col gap-3 rounded-xl bg-danger-soft p-4 sm:flex-row sm:items-center">
            <Ban className="size-5 shrink-0 text-danger max-sm:hidden" aria-hidden="true" />
            <div className="min-w-0 flex-1">
                <p className="text-callout font-semibold text-danger">{t("On the blacklist")}</p>
                <p className="mt-0.5 text-footnote text-pretty text-fg-2">
                    {blacklist.reason ??
                        t("The AI assistant does not answer this person. Their chats wait for you in “Blocked from AI”.")}
                </p>
                {(blacklist.since || blacklist.by) && (
                    <p className="mt-1 text-caption text-fg-3">
                        {[blacklist.since, blacklist.by].filter(Boolean).join(" · ")}
                    </p>
                )}
            </div>
            {canEdit && (
                <Button
                    variant="secondary"
                    size="sm"
                    className="self-start sm:self-center"
                    onClick={() =>
                        router.delete(route("customers.blacklist.destroy", customer.id), { preserveScroll: true })
                    }
                >
                    {t("Remove from blacklist")}
                </Button>
            )}
        </div>
    );
}

function AddToBlacklist({ customerId }: { customerId: number }) {
    const t = useT();
    const [open, setOpen] = useState(false);
    const form = useForm({ reason: "" });

    if (!open) {
        return (
            <Button variant="secondary" onClick={() => setOpen(true)} icon={<Ban className="size-4.5" />} className="self-start">
                {t("Add to blacklist")}
            </Button>
        );
    }

    return (
        <form
            className="flex flex-col gap-3 rounded-xl bg-surface p-5 shadow-card"
            onSubmit={(event) => {
                event.preventDefault();
                form.post(route("customers.blacklist", customerId), {
                    preserveScroll: true,
                    onSuccess: () => setOpen(false),
                });
            }}
        >
            <p className="text-callout text-pretty text-fg">
                {t("The AI assistant will stop answering this person in every chat. You can still reply yourself.")}
            </p>
            <TextArea
                label={t("Reason (optional)")}
                value={form.data.reason}
                onChange={(event) => form.setData("reason", event.target.value)}
                error={form.errors.reason}
                rows={2}
                maxLength={300}
            />
            <div className="flex flex-wrap gap-2">
                <Button type="submit" variant="danger" loading={form.processing} icon={<Ban className="size-4.5" />}>
                    {t("Add to blacklist")}
                </Button>
                <Button variant="secondary" onClick={() => setOpen(false)}>
                    {t("Cancel")}
                </Button>
            </div>
        </form>
    );
}
