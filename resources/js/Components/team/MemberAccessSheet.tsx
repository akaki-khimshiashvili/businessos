import { confirmDialog } from "@/Components/ui/Dialogs";
import { router, useForm } from "@inertiajs/react";
import { UserMinus } from "lucide-react";
import { useEffect, type FormEvent } from "react";
import { Button } from "@/Components/ui/Button";
import { Sheet } from "@/Components/ui/Sheet";
import { useT } from "@/lib/i18n";
import { PermissionSwitches, type PermissionInfo, type Permissions } from "./PermissionSwitches";

/**
 * One staff member's access: the owner flips the switches and saves. Removing them from the team is here too.
 */
export function MemberAccessSheet({
    member,
    list,
    onClose,
    isDoctor = false,
}: {
    member: { id: number; name: string; permissions: Permissions } | null;
    list: PermissionInfo[];
    onClose: () => void;
    /** A clinic's doctor has no switches: they only see their own calendar. */
    isDoctor?: boolean;
}) {
    const t = useT();
    const form = useForm<{ permissions: Permissions }>({ permissions: member?.permissions ?? {} });

    // A different person opened: start from their saved switches.
    useEffect(() => {
        if (member) {
            form.setData("permissions", member.permissions);
            form.clearErrors();
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [member?.id]);

    const save = (event: FormEvent) => {
        event.preventDefault();

        if (!member) {
            return;
        }

        form.put(route("team.members.permissions", member.id), {
            preserveScroll: true,
            onSuccess: onClose,
        });
    };

    const remove = async () => {
        if (member && (await confirmDialog({ message: t("Remove :name from the team?", { name: member.name }), confirmLabel: t("Remove") }))) {
            router.delete(route("team.members.destroy", member.id), {
                preserveScroll: true,
                onSuccess: onClose,
            });
        }
    };

    return (
        <Sheet
            open={member !== null}
            onOpenChange={(open) => !open && onClose()}
            title={member ? (isDoctor ? member.name : t("What :name can do", { name: member.name })) : ""}
            description={isDoctor ? t("Removing their login keeps the doctor and their visits on the calendar.") : t("Switch on what they need. It applies the next time they open a page.")}
        >
            <form onSubmit={save} className="flex flex-col gap-5 pt-2" noValidate>
                {!isDoctor && (
                    <PermissionSwitches
                        permissions={form.data.permissions}
                        list={list}
                        onChange={(permissions) => form.setData("permissions", permissions)}
                    />
                )}
                <div className="flex flex-col gap-2.5">
                    {!isDoctor && (
                        <Button type="submit" size="lg" fullWidth loading={form.processing}>
                            {t("Save")}
                        </Button>
                    )}
                    <Button
                        type="button"
                        variant="danger-soft"
                        fullWidth
                        onClick={remove}
                        icon={<UserMinus className="size-4.5" />}
                    >
                        {t("Remove from the team")}
                    </Button>
                </div>
            </form>
        </Sheet>
    );
}
