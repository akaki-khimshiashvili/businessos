import { useForm, usePage } from "@inertiajs/react";
import { LogOut, MonitorSmartphone } from "lucide-react";
import { useState, type FormEvent } from "react";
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
    const form = useForm({ password: "" });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post(route("logout.all"), { onFinish: () => form.reset() });
    };

    return (
        <>
            <PageHeader
                title={t("Account and security")}
                back={{ href: route("more"), label: t("More") }}
            />

            <div className="flex flex-col gap-7 lg:grid lg:grid-cols-2 lg:items-start lg:gap-6">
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
            </div>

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
        </>
    );
}
