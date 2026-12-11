import { useForm, usePage } from "@inertiajs/react";
import { FileText, LogOut, MonitorSmartphone, Shield, Trash2 } from "lucide-react";
import { useState, type FormEvent } from "react";
import { ConfirmDeletionSheet } from "@/Components/legal/ConfirmDeletionSheet";
import { Page } from "@/Components/Page";
import { PageHeader } from "@/Components/PageHeader";
import { Button } from "@/Components/ui/Button";
import { Group, Row } from "@/Components/ui/Group";
import { Sheet } from "@/Components/ui/Sheet";
import { PasswordField } from "@/Components/ui/TextField";
import { useT } from "@/lib/i18n";

export default function Account() {
    const t = useT();
    const { auth } = usePage().props;
    const [confirmOpen, setConfirmOpen] = useState(false);
    const [deleteOpen, setDeleteOpen] = useState(false);
    const form = useForm({ password: "" });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post(route("logout.all"), { onFinish: () => form.reset() });
    };

    return (
        <Page>
            <PageHeader
                title={t("Account and security")}
                back={{ href: route("more"), label: t("More") }}
            />

            <div className="flex flex-col gap-8 lg:grid lg:grid-cols-2 lg:items-start lg:gap-8">
                <Group title={t("Profile")}>
                    <Row label={t("Name")} value={auth.user?.name} />
                    <Row label={t("Email")} value={auth.user?.email} />
                    <Row label={t("Phone")} value={auth.user?.phone} />
                </Group>

                <Group
                    title={t("Security")}
                    footer={t(
                        "Signs you out everywhere, including this device. Trusted devices will need a code again.",
                    )}
                >
                    <Row
                        icon={<MonitorSmartphone />}
                        iconTint="bg-danger"
                        label={t("Sign out of all devices")}
                        onClick={() => setConfirmOpen(true)}
                        danger
                    />
                    <Row
                        icon={<LogOut />}
                        iconTint="bg-fg-3"
                        label={t("Log out")}
                        href={route("logout")}
                        method="post"
                        trailing={<span />}
                    />
                </Group>

                <Group
                    title={t("Privacy")}
                    footer={t("Deleting your account deletes the shops you own, with all their data. You are removed from shops where you are staff.")}
                >
                    <Row icon={<Shield />} iconTint="bg-[#30b0c7]" label={t("Privacy Policy")} href={route("legal.privacy")} />
                    <Row icon={<FileText />} iconTint="bg-[#8e8e93]" label={t("Terms of Service")} href={route("legal.terms")} />
                    <Row icon={<Trash2 />} iconTint="bg-danger" label={t("Delete my account")} onClick={() => setDeleteOpen(true)} danger />
                </Group>
            </div>

            <ConfirmDeletionSheet
                open={deleteOpen}
                onOpenChange={setDeleteOpen}
                title={t("Delete your account?")}
                description={t("This deletes your account and the shops you own, with all their data. It cannot be undone. Enter your password to confirm.")}
                action={route("account.destroy")}
                confirmLabel={t("Delete my account")}
            />

            <Sheet
                open={confirmOpen}
                onOpenChange={setConfirmOpen}
                title={t("Sign out of all devices?")}
                description={t("Enter your password to confirm.")}
            >
                <form onSubmit={submit} className="flex flex-col gap-4 pt-2">
                    <PasswordField
                        label={t("Password")}
                        autoComplete="current-password"
                        value={form.data.password}
                        onChange={(e) =>
                            form.setData("password", e.target.value)
                        }
                        error={form.errors.password}
                        autoFocus
                    />
                    <Button
                        type="submit"
                        variant="danger"
                        fullWidth
                        loading={form.processing}
                    >
                        {t("Sign out everywhere")}
                    </Button>
                </form>
            </Sheet>
        </Page>
    );
}
