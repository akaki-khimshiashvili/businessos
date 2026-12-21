import { Head, useForm } from "@inertiajs/react";
import { LinkIcon } from "lucide-react";
import type { FormEvent } from "react";
import { Button, LinkButton } from "@/Components/ui/Button";
import { EmptyState } from "@/Components/ui/EmptyState";
import { AuthPasswordField } from "@/Components/ui/AuthField";
import { AuthHeading } from "@/Layouts/AuthLayout";
import { useT } from "@/lib/i18n";

export default function ResetPassword({
    token,
    valid,
}: {
    token: string;
    valid: boolean;
}) {
    const t = useT();
    const form = useForm({ password: "", password_confirmation: "" });

    if (!valid) {
        return (
            <>
                <Head title={t("Link expired")} />
                <EmptyState
                    icon={<LinkIcon />}
                    title={t("This link has expired")}
                    description={t(
                        "Reset links work once and only for a short time. Request a new one.",
                    )}
                    action={
                        <LinkButton href={route("password.request")}>
                            {t("Request a new link")}
                        </LinkButton>
                    }
                />
            </>
        );
    }

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post(route("password.update", token), {
            onFinish: () => form.reset(),
        });
    };

    return (
        <>
            <Head title={t("Choose a new password")} />
            <AuthHeading
                title={t("Choose a new password")}
                subtitle={t("You will be signed out on all other devices.")}
            />

            <form onSubmit={submit} className="flex flex-col gap-4" noValidate>
                <AuthPasswordField
                    label={t("New password")}
                    autoComplete="new-password"
                    hint={t("At least 8 characters. Avoid common passwords.")}
                    value={form.data.password}
                    onChange={(e) => form.setData("password", e.target.value)}
                    error={form.errors.password}
                    autoFocus
                    data-autofocus=""
                />
                <AuthPasswordField
                    label={t("Repeat password")}
                    autoComplete="new-password"
                    value={form.data.password_confirmation}
                    onChange={(e) =>
                        form.setData("password_confirmation", e.target.value)
                    }
                    error={form.errors.password_confirmation}
                />
                <Button
                    type="submit"
                    fullWidth
                    loading={form.processing}
                    className="mt-2"
                >
                    {t("Save password")}
                </Button>
            </form>
        </>
    );
}
