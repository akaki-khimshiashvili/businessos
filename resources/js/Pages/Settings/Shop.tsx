import { useForm } from "@inertiajs/react";
import type { FormEvent } from "react";
import { PageHeader } from "@/Components/PageHeader";
import { Button } from "@/Components/ui/Button";
import { TextField } from "@/Components/ui/TextField";
import { useT } from "@/lib/i18n";

interface Props {
    /** Phone comes without the +995 prefix, formatted "555 12 34 56". */
    details: {
        name: string;
        phone: string | null;
        address: string | null;
        city: string | null;
    };
}

export default function ShopSettings({ details }: Props) {
    const t = useT();
    const form = useForm({
        name: details.name,
        phone: details.phone ?? "",
        address: details.address ?? "",
        city: details.city ?? "",
    });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.put(route("settings.shop.update"), { preserveScroll: true });
    };

    return (
        <>
            <PageHeader
                back={{ href: route("more"), label: t("More") }}
                title={t("Shop details")}
                subtitle={t("Used on delivery lists and messages to buyers.")}
            />

            <form
                onSubmit={submit}
                className="flex flex-col gap-4 rounded-3xl bg-surface p-5 shadow-card sm:p-6 lg:grid lg:grid-cols-2 lg:gap-x-6 lg:gap-y-5 lg:p-8"
                noValidate
            >
                <TextField
                    label={t("Shop name")}
                    value={form.data.name}
                    onChange={(e) => form.setData("name", e.target.value)}
                    error={form.errors.name}
                />
                <TextField
                    label={t("Shop phone")}
                    type="tel"
                    inputMode="tel"
                    prefix="+995"
                    placeholder="555 12 34 56"
                    value={form.data.phone}
                    onChange={(e) => form.setData("phone", e.target.value)}
                    error={form.errors.phone}
                />
                <TextField
                    label={t("City")}
                    autoComplete="address-level2"
                    value={form.data.city}
                    onChange={(e) => form.setData("city", e.target.value)}
                    error={form.errors.city}
                />
                <TextField
                    label={t("Pickup address")}
                    autoComplete="street-address"
                    value={form.data.address}
                    onChange={(e) => form.setData("address", e.target.value)}
                    error={form.errors.address}
                />
                <div className="flex justify-end pt-2 lg:col-span-2">
                    <Button
                        type="submit"
                        loading={form.processing}
                        disabled={!form.isDirty}
                        className="w-full sm:w-auto"
                    >
                        {t("Save")}
                    </Button>
                </div>
            </form>
        </>
    );
}
