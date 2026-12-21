import { Head, Link, useForm, usePage } from "@inertiajs/react";
import { ArrowRight, MailCheck } from "lucide-react";
import type { FormEvent } from "react";
import { Button } from "@/Components/ui/Button";
import { AuthField } from "@/Components/ui/AuthField";
import { AuthHeading } from "@/Layouts/AuthLayout";
import { useT } from "@/lib/i18n";

export default function ForgotPassword() {
    const t = useT();
    const { flash } = usePage();
    const form = useForm({ identifier: "" });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post(route("password.email"));
    };

    return (
        <>
            <Head title={t("Reset password")} />
            <AuthHeading
                title={t("Reset password")}
                subtitle={t(
                    "Enter your email. We will email you a link to choose a new password.",
                )}
            />

            {flash.success && (
                <div
                    role="status"
                    data-rise
                    className="enter-fade mb-5 flex gap-3 rounded-xl bg-success-soft p-4 text-callout text-fg"
                >
                    <MailCheck className="mt-0.5 size-5 shrink-0 text-success" />
                    <p>{flash.success}</p>
                </div>
            )}

            <form onSubmit={submit} className="flex flex-col gap-4" noValidate>
                <AuthField
                    label={t("Email")}
                    name="identifier"
                    autoComplete="username"
                    autoCapitalize="none"
                    value={form.data.identifier}
                    onChange={(e) => form.setData("identifier", e.target.value)}
                    error={form.errors.identifier}
                    autoFocus
                    data-autofocus=""
                />
                <Button type="submit" fullWidth loading={form.processing}>
                    <span className="group inline-flex items-center gap-2">
                        {t("Send reset link")}
                        <ArrowRight className="size-[1.125rem] transition-transform duration-200 ease-out group-hover:translate-x-0.5" aria-hidden="true" />
                    </span>
                </Button>
            </form>

            <p className="mt-8 text-center">
                <Link prefetch
                    href={route("login")}
                    className="text-callout font-semibold text-accent hover:underline"
                >
                    {t("Back to log in")}
                </Link>
            </p>
        </>
    );
}
