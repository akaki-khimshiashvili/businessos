import { Head, Link, useForm } from "@inertiajs/react";
import { ArrowRight } from "lucide-react";
import type { FormEvent } from "react";
import { Button } from "@/Components/ui/Button";
import { AuthField, AuthPasswordField } from "@/Components/ui/AuthField";
import { Toggle } from "@/Components/ui/Toggle";
import { AuthHeading } from "@/Layouts/AuthLayout";
import { useT } from "@/lib/i18n";

export default function Login() {
    const t = useT();
    const form = useForm({ identifier: "", password: "", remember: true });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post(route("login"), { onFinish: () => form.reset("password") });
    };

    return (
        <>
            <Head title={t("Log in")} />
            <AuthHeading
                title={t("Welcome back")}
                subtitle={t("Log in to manage your orders.")}
            />

            <form onSubmit={submit} className="flex flex-col gap-4" noValidate>
                <AuthField
                    label={t("Email")}
                    name="identifier"
                    autoComplete="username"
                    inputMode="email"
                    autoCapitalize="none"
                    autoCorrect="off"
                    spellCheck={false}
                    placeholder="name@example.com"
                    value={form.data.identifier}
                    onChange={(e) => form.setData("identifier", e.target.value)}
                    error={form.errors.identifier}
                    autoFocus
                />
                <AuthPasswordField
                    label={t("Password")}
                    name="password"
                    autoComplete="current-password"
                    value={form.data.password}
                    onChange={(e) => form.setData("password", e.target.value)}
                    error={form.errors.password}
                />

                <div className="flex items-center justify-between gap-3">
                    <Toggle
                        checked={form.data.remember}
                        onChange={(value) => form.setData("remember", value)}
                        label={t("Stay signed in")}
                        className="flex-1"
                    />
                </div>

                <Button
                    type="submit"
                    fullWidth
                    loading={form.processing}
                    className="mt-1"
                >
                    <span className="group inline-flex items-center gap-2">
                        {t("Log in")}
                        <ArrowRight className="size-[1.125rem] transition-transform duration-200 ease-out group-hover:translate-x-0.5" aria-hidden="true" />
                    </span>
                </Button>

                <Link prefetch
                    href={route("password.request")}
                    className="self-center rounded-md px-2 py-1 text-callout font-medium text-accent hover:underline"
                >
                    {t("Forgot password?")}
                </Link>
            </form>

            <p className="mt-8 text-center text-callout text-fg-2">
                {t("New to BusinessOS?")}{" "}
                <Link prefetch
                    href={route("register")}
                    className="font-semibold whitespace-nowrap text-accent hover:underline"
                >
                    {t("Register")}
                </Link>
            </p>
        </>
    );
}
