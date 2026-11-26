import { useForm } from "@inertiajs/react";
import type { FormEvent } from "react";
import { Button } from "@/Components/ui/Button";
import { Sheet } from "@/Components/ui/Sheet";
import { PasswordField } from "@/Components/ui/TextField";
import { useT } from "@/lib/i18n";

/**
 * Something that cannot be undone (deleting a shop or an account): says what will be lost, then asks for the password.
 */
export function ConfirmDeletionSheet({
    open,
    onOpenChange,
    title,
    description,
    action,
    confirmLabel,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    title: string;
    description: string;
    /** The DELETE route that does it. */
    action: string;
    confirmLabel: string;
}) {
    const t = useT();
    const form = useForm({ password: "" });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.delete(action, { onFinish: () => form.reset() });
    };

    return (
        <Sheet open={open} onOpenChange={onOpenChange} title={title} description={description}>
            <form onSubmit={submit} className="flex flex-col gap-4 pt-2">
                <PasswordField
                    label={t("Password")}
                    autoComplete="current-password"
                    value={form.data.password}
                    onChange={(event) => form.setData("password", event.target.value)}
                    error={form.errors.password}
                    autoFocus
                />
                <Button type="submit" variant="danger" fullWidth loading={form.processing}>
                    {confirmLabel}
                </Button>
            </form>
        </Sheet>
    );
}
