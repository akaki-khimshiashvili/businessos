import { Head, Link, useForm } from "@inertiajs/react";
import type { FormEvent } from "react";
import { TermsConsent } from "@/Components/legal/TermsConsent";
import { Button } from "@/Components/ui/Button";
import { PasswordField, TextField } from "@/Components/ui/TextField";
import { AuthHeading } from "@/Layouts/AuthLayout";
import { useT } from "@/lib/i18n";

/** The free trial every new shop gets. */
interface Props {
    trial: { plan: string; days: number; aiChats: number };
}

export default function Register({ trial }: Props) {
    const t = useT();
    const form = useForm({
        name: "",
        shop_name: "",
        email: "",
        phone: "",
        password: "",
        password_confirmation: "",
        terms: false,
    });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post(route("register"), {
            onFinish: () => form.reset("password", "password_confirmation"),
        });
    };

    return (
        <>
            <Head title={t("Create a shop")} />
            <AuthHeading
                title={t("Create your shop")}
                subtitle={t(
                    "Try :plan free for :days days, with :chats AI chats. No card needed.",
                    { plan: trial.plan, days: trial.days, chats: trial.aiChats },
                )}
            />

            <form onSubmit={submit} className="flex flex-col gap-4" noValidate>
                <TextField
                    label={t("Shop name")}
                    name="shop_name"
                    autoComplete="organization"
                    placeholder={t("e.g. Nino Boutique")}
                    value={form.data.shop_name}
                    onChange={(e) => form.setData("shop_name", e.target.value)}
                    error={form.errors.shop_name}
                    autoFocus
                />
                <TextField
                    label={t("Your name")}
                    name="name"
                    autoComplete="name"
                    value={form.data.name}
                    onChange={(e) => form.setData("name", e.target.value)}
                    error={form.errors.name}
                />
                <TextField
                    label={t("Email")}
                    name="email"
                    type="email"
                    inputMode="email"
                    autoComplete="email"
                    autoCapitalize="none"
                    hint={t("We send login codes here.")}
                    value={form.data.email}
                    onChange={(e) => form.setData("email", e.target.value)}
                    error={form.errors.email}
                />
                <TextField
                    label={t("Mobile phone")}
                    name="phone"
                    type="tel"
                    inputMode="tel"
                    autoComplete="tel-national"
                    prefix="+995"
                    placeholder="555 12 34 56"
                    value={form.data.phone}
                    onChange={(e) => form.setData("phone", e.target.value)}
                    error={form.errors.phone}
                />
                <PasswordField
                    label={t("Password")}
                    name="password"
                    autoComplete="new-password"
                    hint={t("At least 8 characters. Avoid common passwords.")}
                    value={form.data.password}
                    onChange={(e) => form.setData("password", e.target.value)}
                    error={form.errors.password}
                />
                <PasswordField
                    label={t("Repeat password")}
                    name="password_confirmation"
                    autoComplete="new-password"
                    value={form.data.password_confirmation}
                    onChange={(e) =>
                        form.setData("password_confirmation", e.target.value)
                    }
                    error={form.errors.password_confirmation}
                />

                <TermsConsent checked={form.data.terms} onChange={(checked) => form.setData("terms", checked)} error={form.errors.terms} />

                <Button
                    type="submit"
                    fullWidth
                    loading={form.processing}
                    className="mt-2"
                >
                    {t("Create shop")}
                </Button>
            </form>

            <p className="mt-8 text-center text-callout text-fg-2">
                {t("Already have an account?")}{" "}
                <Link prefetch
                    href={route("login")}
                    className="font-semibold text-accent hover:underline"
                >
                    {t("Log in")}
                </Link>
            </p>
        </>
    );
}
