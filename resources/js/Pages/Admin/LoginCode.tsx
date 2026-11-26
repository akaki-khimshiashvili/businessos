import { Head, Link, router, useForm } from "@inertiajs/react";
import { useEffect, useState, type FormEvent } from "react";
import { Button } from "@/Components/ui/Button";
import { TextField } from "@/Components/ui/TextField";

/**
 * Step two: the one-time code from the email. Asked for on every console sign-in.
 */
export default function AdminLoginCode({ email, resendIn }: { email: string; resendIn: number }) {
    const form = useForm({ code: "" });
    const [wait, setWait] = useState(resendIn);

    useEffect(() => setWait(resendIn), [resendIn]);
    useEffect(() => {
        if (wait <= 0) {
            return;
        }

        const timer = window.setTimeout(() => setWait((seconds) => seconds - 1), 1000);

        return () => window.clearTimeout(timer);
    }, [wait]);

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post(route("admin.login.code"));
    };

    const resend = () => router.post(route("admin.login.code.resend"), {}, { preserveScroll: true });

    return (
        <form onSubmit={submit} className="flex flex-col gap-4">
            <Head title="Code · Console" />
            <div className="flex flex-col gap-1">
                <h1 className="text-title text-fg">Check your email</h1>
                <p className="text-footnote text-fg-2">
                    We sent a 6-digit code to <span className="font-semibold text-fg">{email}</span>.
                </p>
            </div>
            <TextField
                label="Code"
                inputMode="numeric"
                autoComplete="one-time-code"
                maxLength={7}
                required
                autoFocus
                value={form.data.code}
                onChange={(event) => form.setData("code", event.target.value)}
                error={form.errors.code}
                className="tracking-[0.3em]"
            />
            <Button type="submit" fullWidth loading={form.processing} disabled={form.data.code.replace(/\D/g, "").length < 6}>
                Sign in
            </Button>
            <div className="flex items-center justify-between text-footnote">
                <Link href={route("admin.login")} className="text-fg-3 hover:text-fg">
                    Use another account
                </Link>
                <button type="button" onClick={resend} disabled={wait > 0} className="font-semibold text-accent disabled:text-fg-3">
                    {wait > 0 ? `New code in ${wait}s` : "Send a new code"}
                </button>
            </div>
        </form>
    );
}
