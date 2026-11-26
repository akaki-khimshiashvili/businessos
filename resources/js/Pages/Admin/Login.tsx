import { Head, useForm } from "@inertiajs/react";
import type { FormEvent } from "react";
import { Button } from "@/Components/ui/Button";
import { PasswordField, TextField } from "@/Components/ui/TextField";

/**
 * Step one of signing in to the console: email and password. A code by email follows every time.
 */
export default function AdminLogin({ status }: { status: string | null }) {
    const form = useForm({ email: "", password: "" });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post(route("admin.login"), { onFinish: () => form.reset("password") });
    };

    return (
        <form onSubmit={submit} className="flex flex-col gap-4">
            <Head title="Sign in · Console" />
            <div className="flex flex-col gap-1">
                <h1 className="text-title text-fg">Sign in</h1>
                <p className="text-footnote text-fg-2">Use your BusinessOS account. We email you a code to finish.</p>
            </div>
            {status && <p className="rounded-lg bg-surface-2 px-3 py-2 text-footnote text-fg-2">{status}</p>}
            <TextField label="Email" type="email" autoComplete="username" required autoFocus value={form.data.email} onChange={(event) => form.setData("email", event.target.value)} error={form.errors.email} />
            <PasswordField label="Password" autoComplete="current-password" required value={form.data.password} onChange={(event) => form.setData("password", event.target.value)} error={form.errors.password} />
            <Button type="submit" fullWidth loading={form.processing}>
                Continue
            </Button>
        </form>
    );
}
