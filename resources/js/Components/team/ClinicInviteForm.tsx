import { router } from "@inertiajs/react";
import { Send } from "lucide-react";
import { useState, type FormEvent } from "react";
import { PlanLimit } from "@/Components/clinic/PlanLimit";
import { RoleGuide, type GuideRole } from "@/Components/team/RoleGuide";
import type { PermissionInfo, Permissions } from "@/Components/team/PermissionSwitches";
import { Button } from "@/Components/ui/Button";
import { SegmentedControl } from "@/Components/ui/SegmentedControl";
import { TextField } from "@/Components/ui/TextField";
import { Toggle } from "@/Components/ui/Toggle";
import { useT } from "@/lib/i18n";

/**
 * Each role comes with its own access. Only these switches are the owner's to add on top; everything else is fixed
 * for the role (and can still be changed later from the person's row).
 */
const ROLES: Record<GuideRole, { included: Permissions; addons: string[] }> = {
    operator: { included: { chats: true, manage_doctors: true }, addons: ["delete", "money"] },
    doctor: { included: { own_visits: true, hand_over: true, own_money: true }, addons: ["chats"] },
};

/**
 * Inviting someone to a clinic: choose a role (operator or doctor), read what it includes, switch on any add-ons, and
 * send the invite. A doctor's invite makes a new doctor, with their own login and calendar, once they accept.
 */
export function ClinicInviteForm({
    operatorList,
    doctorList,
    operatorSeatFree,
    full,
}: {
    operatorList: PermissionInfo[];
    doctorList: PermissionInfo[];
    operatorSeatFree: boolean;
    /** Shown when the plan has no seat left for an operator. */
    full: React.ReactNode;
}) {
    const t = useT();
    const [role, setRole] = useState<GuideRole>("operator");
    const [email, setEmail] = useState("");
    const [addons, setAddons] = useState<Record<string, boolean>>({});
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [sending, setSending] = useState(false);

    const list = role === "operator" ? operatorList : doctorList;
    const addonList = ROLES[role].addons.map((key) => list.find((permission) => permission.key === key)).filter((permission): permission is PermissionInfo => permission !== undefined);
    const noSeat = role === "operator" && !operatorSeatFree;

    const chooseRole = (next: GuideRole) => {
        setRole(next);
        setAddons({});
        setErrors({});
    };

    const submit = (event: FormEvent) => {
        event.preventDefault();

        const permissions = { ...ROLES[role].included, ...Object.fromEntries(ROLES[role].addons.map((key) => [key, Boolean(addons[key])])) };
        const url = role === "doctor" ? route("doctors.invite") : route("team.invites.store");

        router.post(
            url,
            { channel: "email", email, permissions },
            {
                preserveScroll: true,
                preserveState: true,
                onStart: () => setSending(true),
                onFinish: () => setSending(false),
                onError: (next) => setErrors(next),
                onSuccess: () => setEmail(""),
            },
        );
    };

    return (
        <form onSubmit={submit} className="flex flex-col gap-5 pt-2" noValidate>
            <SegmentedControl
                label={t("Role")}
                value={role}
                onChange={chooseRole}
                options={[
                    { value: "operator", label: t("Operator") },
                    { value: "doctor", label: t("Doctor") },
                ]}
            />

            <RoleGuide key={role} role={role} short />

            {noSeat ? (
                full
            ) : (
                <>
                    {addonList.length > 0 && (
                        <section className="flex flex-col">
                            <h3 className="pb-1 text-footnote font-semibold text-fg-2">{t("Add-ons (optional)")}</h3>
                            <div className="flex flex-col divide-y divide-separator">
                                {addonList.map((permission) => (
                                    <Toggle
                                        key={permission.key}
                                        checked={Boolean(addons[permission.key])}
                                        onChange={(value) => setAddons((current) => ({ ...current, [permission.key]: value }))}
                                        label={permission.label}
                                        description={permission.description}
                                        className="py-2.5"
                                    />
                                ))}
                            </div>
                        </section>
                    )}

                    {role === "doctor" && <p className="px-1 text-footnote text-fg-3">{t("They get their own login and calendar, and choose their services and hours when they set up their profile.")}</p>}

                    <TextField
                        label={t("Email")}
                        type="email"
                        inputMode="email"
                        autoCapitalize="none"
                        value={email}
                        onChange={(event) => {
                            setEmail(event.target.value);
                            setErrors({});
                        }}
                        error={errors.email}
                        hint={t("We email them the link.")}
                    />
                    {errors.plan && <PlanLimit message={errors.plan} />}
                    <Button type="submit" fullWidth loading={sending} disabled={email.trim() === ""} icon={<Send className="size-4.5" />}>
                        {t("Create invite")}
                    </Button>
                </>
            )}
        </form>
    );
}
