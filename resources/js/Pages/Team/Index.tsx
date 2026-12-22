import { confirmDialog } from "@/Components/ui/Dialogs";
import { Link, router, useForm, usePage } from "@inertiajs/react";
import { ArrowUpRight, ChevronRight, Mail, Phone, Send, UserPlus, Users } from "lucide-react";
import { useEffect, useState, type FormEvent } from "react";
import { Page } from "@/Components/Page";
import { PageHeader } from "@/Components/PageHeader";
import { Badge } from "@/Components/ui/Badge";
import { Button, LinkButton } from "@/Components/ui/Button";
import { Group, Row } from "@/Components/ui/Group";
import { Sheet } from "@/Components/ui/Sheet";
import { TextField } from "@/Components/ui/TextField";
import { PermissionSwitches, accessSummary, type PermissionInfo, type Permissions } from "@/Components/team/PermissionSwitches";
import { ClinicInviteForm } from "@/Components/team/ClinicInviteForm";
import { MemberAccessSheet } from "@/Components/team/MemberAccessSheet";
import { cn } from "@/lib/cn";
import { useT } from "@/lib/i18n";
import { ShareInvite } from "@/Components/team/ShareInvite";
import { useHasBookings } from "@/lib/shop";

interface Member {
    id: number;
    name: string;
    email: string;
    phone: string | null;
    role: "owner" | "staff" | "doctor";
    isYou: boolean;
    /** What they may do; all on for the owner. */
    permissions: Permissions;
}

interface PendingInvite {
    id: number;
    role: "staff" | "doctor";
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
    /** Every switch, in order, with what it allows. */
    permissionList: PermissionInfo[];
    /** A clinic doctor's own switches: chats, their own visits, handing visits over. */
    doctorPermissionList: PermissionInfo[];
}

export default function TeamIndex({ members, invites, inviteTtlDays, seats, permissionList, doctorPermissionList }: Props) {
    const t = useT();
    const isClinic = useHasBookings();
    const isFull = seats.limit !== null && seats.taken >= seats.limit;
    const { flash } = usePage();
    const [inviteOpen, setInviteOpen] = useState(false);
    const [shareUrl, setShareUrl] = useState<string | null>(null);
    const [openMemberId, setOpenMemberId] = useState<number | null>(null);
    const openMember = members.find((member) => member.id === openMemberId) ?? null;
    const defaults = Object.fromEntries(permissionList.map((permission) => [permission.key, permission.default])) as Permissions;

    const form = useForm<{
        channel: "email";
        email: string;
        permissions: Permissions;
    }>({ channel: "email", email: "", permissions: defaults });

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
            onSuccess: () => form.reset("email", "permissions"),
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
        <Page narrow={invites.length === 0}>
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

            <div className={cn("flex flex-col gap-8", invites.length > 0 && "lg:grid lg:grid-cols-2 lg:items-start lg:gap-8")}>
                <Group
                    title={t("Members")}
                    footer={[
                        seats.limit !== null
                            ? t(":taken of :limit team seats used on :plan.", { taken: seats.taken, limit: seats.limit, plan: seats.plan })
                            : null,
                        t("Tap someone to choose what they can see and do."),
                    ]
                        .filter(Boolean)
                        .join(" ")}
                >
                    {members.map((member) => (
                        <Row
                            key={member.id}
                            onClick={member.role === "owner" ? undefined : () => setOpenMemberId(member.id)}
                            label={
                                <span className="flex flex-wrap items-center gap-x-2">
                                    {member.name}
                                    {member.isYou && <span className="text-fg-3">({t("you")})</span>}
                                    {member.role === "doctor" && (
                                        <Link href={route("doctors.index")} onClick={(event) => event.stopPropagation()} className="text-footnote font-semibold text-accent">
                                            {t("See on the Doctors page")}
                                        </Link>
                                    )}
                                </span>
                            }
                            detail={
                                member.role === "owner"
                                    ? member.phone ?? member.email
                                    : member.role === "doctor"
                                      ? accessSummary(member.permissions, doctorPermissionList, t)
                                      : accessSummary(member.permissions, permissionList, t)
                            }
                            trailing={
                                <span className="flex items-center gap-1.5">
                                    <Badge tone={member.role === "owner" ? "accent" : "neutral"}>
                                        {member.role === "owner" ? t("Owner") : member.role === "doctor" ? t("Doctor") : isClinic ? t("Operator") : t("Staff")}
                                    </Badge>
                                    {member.role !== "owner" && (
                                        <ChevronRight className="size-5 shrink-0 text-fg-3" aria-hidden="true" />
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
                                detail={[invite.role === "doctor" ? t("Doctor") : null, t("Expires :date", { date: invite.expiresOn })].filter(Boolean).join(" · ")}
                                trailing={
                                    <Button
                                        variant="danger-soft"
                                        size="sm"
                                        onClick={async () => {
                                            if (await confirmDialog({ message: t("Cancel the invite for :contact? The link stops working.", { contact: invite.contact }), confirmLabel: t("Yes, cancel it"), cancelLabel: t("No, keep it") })) {
                                                router.delete(route("team.invites.destroy", invite.id), { preserveScroll: true });
                                            }
                                        }}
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
                title={shareUrl ? t("Share the invite") : isClinic ? t("Invite to the team") : isFull ? t("Your team is full") : t("Invite staff")}
                description={
                    shareUrl
                        ? t("The link works once and expires in :days days.", {
                              days: inviteTtlDays,
                          })
                        : isClinic
                          ? t("Choose a role. It comes with its own access, and you can add more.")
                          : isFull
                            ? t(":plan allows :count people besides you.", { plan: seats.plan, count: seats.limit ?? 0 })
                            : t("They will join as staff, with the access you choose below.")
                }
            >
                {shareUrl ? (
                    <ShareInvite
                        url={shareUrl}
                        onDone={() => closeInvite(false)}
                    />
                ) : isClinic ? (
                    <ClinicInviteForm
                        operatorList={permissionList}
                        doctorList={doctorPermissionList}
                        operatorSeatFree={!isFull}
                        full={<TeamFull seats={seats} onDone={() => closeInvite(false)} />}
                    />
                ) : isFull ? (
                    <TeamFull seats={seats} onDone={() => closeInvite(false)} />
                ) : (
                    <form
                        onSubmit={submit}
                        className="flex flex-col gap-4 pt-2"
                        noValidate
                    >
                        <TextField
                            label={t("Email")}
                            type="email"
                            inputMode="email"
                            autoCapitalize="none"
                            value={form.data.email}
                            onChange={(e) => form.setData("email", e.target.value)}
                            error={form.errors.email}
                            hint={t("We email them the link.")}
                            autoFocus
                        />
                        <PermissionSwitches
                            permissions={form.data.permissions}
                            list={permissionList}
                            onChange={(permissions) => form.setData("permissions", permissions)}
                        />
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

            <MemberAccessSheet
                member={openMember}
                isDoctor={openMember?.role === "doctor"}
                list={openMember?.role === "doctor" ? doctorPermissionList : permissionList}
                onClose={() => setOpenMemberId(null)}
            />
        </Page>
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
            <div className="flex items-start gap-3 rounded-xl bg-surface-2 px-4 py-3.5">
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
