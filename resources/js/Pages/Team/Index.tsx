import { router, useForm, usePage } from "@inertiajs/react";
import { ArrowUpRight, Check, Copy, Mail, Phone, Send, UserPlus, Users, X } from "lucide-react";
import { useEffect, useState, type FormEvent } from "react";
import { PageHeader } from "@/Components/PageHeader";
import { Badge } from "@/Components/ui/Badge";
import { Button, LinkButton } from "@/Components/ui/Button";
import { Group, Row } from "@/Components/ui/Group";
import { SegmentedControl } from "@/Components/ui/SegmentedControl";
import { Sheet } from "@/Components/ui/Sheet";
import { TextField } from "@/Components/ui/TextField";
import { useT } from "@/lib/i18n";

interface Member {
    id: number;
    name: string;
    email: string;
    phone: string | null;
    role: "owner" | "staff";
    isYou: boolean;
}

interface PendingInvite {
    id: number;
    contact: string;
    channel: "email" | "phone";
    expiresOn: string;
}

/** Team seats on the plan: people besides the owner, open invites included. limit null: no limit. */
interface Seats {
    limit: number | null;
    taken: number;
    plan: string;
    /** The next plan up and its seats (null: unlimited), to suggest when the team is full. */
    next: { name: string; limit: number | null } | null;
}

interface Props {
    members: Member[];
    invites: PendingInvite[];
    inviteTtlDays: number;
    seats: Seats;
}

export default function TeamIndex({ members, invites, inviteTtlDays, seats }: Props) {
    const t = useT();
    const isFull = seats.limit !== null && seats.taken >= seats.limit;
    const { flash } = usePage();
    const [inviteOpen, setInviteOpen] = useState(false);
    const [shareUrl, setShareUrl] = useState<string | null>(null);

    const form = useForm<{
        channel: "email" | "phone";
        email: string;
        phone: string;
    }>({ channel: "phone", email: "", phone: "" });

    // The raw invite link is shown once, right after it is created.
    useEffect(() => {
        if (flash.inviteUrl) {
            setShareUrl(flash.inviteUrl);
        }
    }, [flash.inviteUrl]);

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post(route("team.invites.store"), {
            preserveScroll: true,
            onSuccess: () => form.reset("email", "phone"),
        });
    };

    const closeInvite = (open: boolean) => {
        setInviteOpen(open);

        if (!open) {
            setShareUrl(null);
            form.clearErrors();
        }
    };

    return (
        <>
            <PageHeader
                back={{ href: route("more"), label: t("More") }}
                title={t("Team")}
                actions={
                    <Button
                        size="sm"
                        onClick={() => setInviteOpen(true)}
                        icon={<UserPlus className="size-4" />}
                    >
                        {t("Invite")}
                    </Button>
                }
            />

            <div className="flex flex-col gap-8 lg:grid lg:grid-cols-2 lg:items-start lg:gap-8">
                <Group
                    title={t("Members")}
                    footer={[
                        seats.limit !== null
                            ? t(":taken of :limit team seats used on :plan.", { taken: seats.taken, limit: seats.limit, plan: seats.plan })
                            : null,
                        t("Staff can take and manage orders. They never see cost prices, profit or shop settings."),
                    ]
                        .filter(Boolean)
                        .join(" ")}
                >
                    {members.map((member) => (
                        <Row
                            key={member.id}
                            label={
                                <span className="flex flex-wrap items-center gap-x-2">
                                    {member.name}
                                    {member.isYou && (
                                        <span className="text-fg-3">
                                            ({t("you")})
                                        </span>
                                    )}
                                </span>
                            }
                            detail={member.phone ?? member.email}
                            trailing={
                                <span className="flex items-center gap-2">
                                    <Badge
                                        tone={
                                            member.role === "owner"
                                                ? "accent"
                                                : "neutral"
                                        }
                                    >
                                        {member.role === "owner"
                                            ? t("Owner")
                                            : t("Staff")}
                                    </Badge>
                                    {member.role !== "owner" && (
                                        <button
                                            type="button"
                                            onClick={() => {
                                                if (
                                                    window.confirm(
                                                        t(
                                                            "Remove :name from the team?",
                                                            {
                                                                name: member.name,
                                                            },
                                                        ),
                                                    )
                                                ) {
                                                    router.delete(
                                                        route(
                                                            "team.members.destroy",
                                                            member.id,
                                                        ),
                                                        {
                                                            preserveScroll: true,
                                                        },
                                                    );
                                                }
                                            }}
                                            className="pressable flex size-9 items-center justify-center rounded-full text-fg-3 hover:bg-danger-soft hover:text-danger"
                                            aria-label={t(
                                                "Remove :name from the team?",
                                                { name: member.name },
                                            )}
                                        >
                                            <X className="size-4.5" />
                                        </button>
                                    )}
                                </span>
                            }
                        />
                    ))}
                </Group>

                {invites.length > 0 && (
                    <Group title={t("Pending invites")}>
                        {invites.map((invite) => (
                            <Row
                                key={invite.id}
                                icon={
                                    invite.channel === "email" ? (
                                        <Mail />
                                    ) : (
                                        <Phone />
                                    )
                                }
                                iconTint="bg-fg-3"
                                label={invite.contact}
                                detail={t("Expires :date", {
                                    date: invite.expiresOn,
                                })}
                                trailing={
                                    <Button
                                        variant="danger-soft"
                                        size="sm"
                                        onClick={() =>
                                            router.delete(
                                                route(
                                                    "team.invites.destroy",
                                                    invite.id,
                                                ),
                                                { preserveScroll: true },
                                            )
                                        }
                                    >
                                        {t("Cancel")}
                                    </Button>
                                }
                            />
                        ))}
                    </Group>
                )}
            </div>

            <Sheet
                open={inviteOpen}
                onOpenChange={closeInvite}
                title={shareUrl ? t("Share the invite") : isFull ? t("Your team is full") : t("Invite staff")}
                description={
                    shareUrl
                        ? t("The link works once and expires in :days days.", {
                              days: inviteTtlDays,
                          })
                        : isFull
                          ? t(":plan allows :count people besides you.", { plan: seats.plan, count: seats.limit ?? 0 })
                          : t("They will join as staff.")
                }
            >
                {shareUrl ? (
                    <ShareInvite
                        url={shareUrl}
                        onDone={() => closeInvite(false)}
                    />
                ) : isFull ? (
                    <TeamFull seats={seats} onDone={() => closeInvite(false)} />
                ) : (
                    <form
                        onSubmit={submit}
                        className="flex flex-col gap-4 pt-2"
                        noValidate
                    >
                        <SegmentedControl<"email" | "phone">
                            label={t("Send invite by")}
                            value={form.data.channel}
                            onChange={(value) => {
                                form.setData("channel", value);
                                form.clearErrors();
                            }}
                            options={[
                                {
                                    value: "phone",
                                    label: (
                                        <>
                                            <Phone />
                                            {t("Phone")}
                                        </>
                                    ),
                                },
                                {
                                    value: "email",
                                    label: (
                                        <>
                                            <Mail />
                                            {t("Email")}
                                        </>
                                    ),
                                },
                            ]}
                        />
                        {form.data.channel === "email" ? (
                            <TextField
                                key="email"
                                label={t("Email")}
                                type="email"
                                inputMode="email"
                                autoCapitalize="none"
                                value={form.data.email}
                                onChange={(e) =>
                                    form.setData("email", e.target.value)
                                }
                                error={form.errors.email}
                                hint={t("We email them the link.")}
                                autoFocus
                            />
                        ) : (
                            <TextField
                                key="phone"
                                label={t("Mobile phone")}
                                type="tel"
                                inputMode="tel"
                                prefix="+995"
                                placeholder="555 12 34 56"
                                value={form.data.phone}
                                onChange={(e) =>
                                    form.setData("phone", e.target.value)
                                }
                                error={form.errors.phone}
                                hint={t(
                                    "You get a link to send them on WhatsApp or Viber.",
                                )}
                                autoFocus
                            />
                        )}
                        <Button
                            type="submit"
                            fullWidth
                            loading={form.processing}
                            icon={<Send className="size-4.5" />}
                        >
                            {t("Create invite")}
                        </Button>
                    </form>
                )}
            </Sheet>
        </>
    );
}

/**
 * The plan's team seats are all taken: says which plan makes room, with a way there. Removing someone, or cancelling
 * an open invite, also frees a seat.
 */
function TeamFull({ seats, onDone }: { seats: Seats; onDone: () => void }) {
    const t = useT();

    return (
        <div className="flex flex-col gap-5 pt-2">
            <div className="flex items-start gap-3 rounded-2xl bg-surface-2 px-4 py-3.5">
                <Users className="mt-0.5 size-5 shrink-0 text-accent" aria-hidden="true" />
                <p className="text-callout leading-relaxed text-pretty text-fg-2">
                    {seats.next
                        ? seats.next.limit === null
                            ? t(":plan has no limit on the team.", { plan: seats.next.name })
                            : t(":plan lets :count people join your team.", { plan: seats.next.name, count: seats.next.limit })
                        : t("Write to us for a custom plan with a bigger team.")}{" "}
                    {t("Or remove someone, or cancel an open invite, to free a seat.")}
                </p>
            </div>
            <div className="flex flex-col gap-2.5">
                {seats.next && (
                    <LinkButton href={route("settings.plan")} size="lg" fullWidth icon={<ArrowUpRight className="size-5" />}>
                        {t("See :plan", { plan: seats.next.name })}
                    </LinkButton>
                )}
                <Button variant="ghost" fullWidth onClick={onDone}>
                    {t("Close")}
                </Button>
            </div>
        </div>
    );
}

function ShareInvite({ url, onDone }: { url: string; onDone: () => void }) {
    const t = useT();
    const [copied, setCopied] = useState(false);
    const message = t("Join my shop on BusinessOS: :url", { url });

    const copy = async () => {
        try {
            await navigator.clipboard.writeText(url);
            setCopied(true);
            window.setTimeout(() => setCopied(false), 1800);
        } catch {
            window.prompt(t("Copy the link"), url);
        }
    };

    const share = async () => {
        if (navigator.share) {
            try {
                await navigator.share({ text: message });

                return;
            } catch {
                // Cancelled; fall through to WhatsApp.
            }
        }

        window.open(
            `https://wa.me/?text=${encodeURIComponent(message)}`,
            "_blank",
            "noopener",
        );
    };

    return (
        <div className="flex flex-col gap-4 pt-2">
            <div className="rounded-xl bg-surface-2 p-3 font-mono text-footnote break-all text-fg-2 select-all">
                {url}
            </div>
            <div className="grid grid-cols-2 gap-3">
                <Button
                    variant="secondary"
                    onClick={copy}
                    icon={
                        copied ? (
                            <Check className="size-4.5 text-success" />
                        ) : (
                            <Copy className="size-4.5" />
                        )
                    }
                >
                    {copied ? t("Copied") : t("Copy link")}
                </Button>
                <Button onClick={share} icon={<Send className="size-4.5" />}>
                    {t("Share")}
                </Button>
            </div>
            <Button variant="ghost" fullWidth onClick={onDone}>
                {t("Done")}
            </Button>
        </div>
    );
}
