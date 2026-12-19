import { Head, Link, router, useForm } from "@inertiajs/react";
import { AuthHeading } from "@/Layouts/AuthLayout";
import { MailCheck } from "lucide-react";
import { useEffect, useState, type FormEvent } from "react";
import { Button } from "@/Components/ui/Button";
import { CodeField } from "@/Components/ui/CodeField";
import { Toggle } from "@/Components/ui/Toggle";
import { useT } from "@/lib/i18n";

interface Props {
    mode: "login" | "verify-email";
    email: string;
    resendIn: number;
    trustedDeviceDays: number;
}

function useCountdown(seconds: number) {
    const [left, setLeft] = useState(seconds);

    useEffect(() => setLeft(seconds), [seconds]);

    useEffect(() => {
        if (left <= 0) {
            return;
        }

        const timer = window.setTimeout(
            () => setLeft((value) => value - 1),
            1000,
        );

        return () => window.clearTimeout(timer);
    }, [left]);

    return left;
}

/** The 6-digit email code: second login step, and email confirmation after sign-up. */
export default function VerifyCode({
    mode,
    email,
    resendIn,
    trustedDeviceDays,
}: Props) {
    const t = useT();
    const isLogin = mode === "login";
    const form = useForm({ code: "", trust_device: true });
    const left = useCountdown(resendIn);
    const [resending, setResending] = useState(false);

    const submitUrl = isLogin
        ? route("login.code")
        : route("verification.verify");
    const resendUrl = isLogin
        ? route("login.code.resend")
        : route("verification.resend");

    const submit = (event?: FormEvent) => {
        event?.preventDefault();

        if (form.data.code.length === 6 && !form.processing) {
            form.post(submitUrl, { onError: () => form.setData("code", "") });
        }
    };

    // Submit on the 6th digit (typed, pasted or autofilled); no extra tap needed.
    useEffect(() => {
        if (form.data.code.length === 6) {
            submit();
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [form.data.code]);

    const resend = () => {
        setResending(true);
        router.post(
            resendUrl,
            {},
            { preserveScroll: true, onFinish: () => setResending(false) },
        );
    };

    return (
        <>
            <Head
                title={
                    isLogin ? t("Check your email") : t("Confirm your email")
                }
            />

            <AuthHeading
                align="center"
                icon={
                    <div className="relative flex size-14 items-center justify-center rounded-2xl border border-line bg-surface-2/70 text-fg">
                        <MailCheck className="size-6" aria-hidden="true" />
                        <span className="absolute -top-1 -right-1 size-3 rounded-full bg-accent ring-4 ring-canvas" aria-hidden="true" />
                    </div>
                }
                title={isLogin ? t("Check your email") : t("Confirm your email")}
                subtitle={
                    <>
                        {t("We sent a 6-digit code to")}{" "}
                        <span className="inline-block max-w-full truncate align-bottom font-semibold text-fg">{email}</span>
                    </>
                }
            />

            <form onSubmit={submit} className="flex flex-col gap-5" noValidate>
                <CodeField
                    label={t("Code")}
                    value={form.data.code}
                    onChange={(value) => form.setData("code", value)}
                    error={form.errors.code}
                    disabled={form.processing}
                />

                <Toggle
                    checked={form.data.trust_device}
                    onChange={(value) => form.setData("trust_device", value)}
                    label={t("Trust this device")}
                    description={t("No code needed here for :days days.", {
                        days: trustedDeviceDays,
                    })}
                />

                <Button
                    type="submit"
                    fullWidth
                    loading={form.processing}
                    disabled={form.data.code.length !== 6}
                >
                    {t("Continue")}
                </Button>
            </form>

            <div className="mt-6 flex flex-col items-center gap-2" data-rise>
                <Button
                    variant="ghost"
                    size="sm"
                    onClick={resend}
                    disabled={left > 0}
                    loading={resending}
                >
                    {left > 0
                        ? t("Send a new code in :seconds s", { seconds: left })
                        : t("Send a new code")}
                </Button>
                {isLogin ? (
                    <Link prefetch
                        href={route("login")}
                        className="rounded-md px-2 py-1 text-footnote text-fg-3 hover:text-fg"
                    >
                        {t("Use a different account")}
                    </Link>
                ) : (
                    <Link
                        href={route("logout")}
                        method="post"
                        as="button"
                        className="rounded-md px-2 py-1 text-footnote text-fg-3 hover:text-fg"
                    >
                        {t("Log out")}
                    </Link>
                )}
            </div>
        </>
    );
}
