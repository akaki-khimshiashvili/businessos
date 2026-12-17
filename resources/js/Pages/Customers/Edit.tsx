import { useForm } from "@inertiajs/react";
import type { FormEvent } from "react";
import { Page } from "@/Components/Page";
import { PageHeader } from "@/Components/PageHeader";
import { Button } from "@/Components/ui/Button";
import { TextArea } from "@/Components/ui/TextArea";
import { TextField } from "@/Components/ui/TextField";
import { useT } from "@/lib/i18n";
import { phoneFieldProps } from "@/lib/phone";
import { useIsGeorgian, useIsResponder } from "@/lib/shop";

interface EditableCustomer {
    id: number;
    name: string;
    /** Without the +995 prefix, formatted "555 12 34 56". */
    phone: string;
    instagram_handle: string;
    facebook_id: string;
    city: string;
    address: string;
    notes: string;
}

export default function CustomerEdit({
    customer,
}: {
    customer: EditableCustomer | null;
}) {
    const t = useT();
    // An AI responder delivers nothing: no city or address, and no orders to find people by phone.
    const isResponder = useIsResponder();
    const phoneField = phoneFieldProps(useIsGeorgian());
    const isNew = customer === null;

    const form = useForm({
        name: customer?.name ?? "",
        phone: customer?.phone ?? "",
        instagram_handle: customer?.instagram_handle ?? "",
        facebook_id: customer?.facebook_id ?? "",
        city: customer?.city ?? "",
        address: customer?.address ?? "",
        notes: customer?.notes ?? "",
    });

    const submit = (event: FormEvent) => {
        event.preventDefault();

        if (isNew) {
            form.post(route("customers.store"), { preserveScroll: true });
        } else {
            form.put(route("customers.update", customer.id), {
                preserveScroll: true,
            });
        }
    };

    return (
        <Page>
            <PageHeader
                back={
                    customer
                        ? { href: route("customers.show", customer.id), label: customer.name }
                        : { href: route("customers.index"), label: t("Customers") }
                }
                title={isNew ? t("New customer") : t("Edit customer")}
            />

            <form
                onSubmit={submit}
                className="flex flex-col gap-6 lg:grid lg:grid-cols-2 lg:items-start lg:gap-8"
                noValidate
            >
                <section className="flex flex-col gap-4 rounded-xl bg-surface p-5 shadow-card sm:p-6">
                    <TextField
                        label={t("Name")}
                        autoComplete="off"
                        value={form.data.name}
                        onChange={(e) => form.setData("name", e.target.value)}
                        error={form.errors.name}
                        autoFocus={isNew}
                    />
                    <TextField
                        label={t("Mobile phone")}
                        type="tel"
                        inputMode="tel"
                        {...phoneField}
                        value={form.data.phone}
                        onChange={(e) => form.setData("phone", e.target.value)}
                        error={form.errors.phone}
                        hint={isResponder ? undefined : t("Orders find this customer by phone.")}
                    />
                    <TextField
                        label={t("Instagram")}
                        prefix="@"
                        autoCapitalize="none"
                        autoCorrect="off"
                        value={form.data.instagram_handle}
                        onChange={(e) =>
                            form.setData("instagram_handle", e.target.value)
                        }
                        error={form.errors.instagram_handle}
                    />
                </section>

                <section className="flex flex-col gap-4 rounded-xl bg-surface p-5 shadow-card sm:p-6">
                    {!isResponder && (
                    <>
                    <h2 className="text-headline text-fg">{t("Delivery")}</h2>
                    <TextField
                        label={t("City")}
                        autoComplete="address-level2"
                        value={form.data.city}
                        onChange={(e) => form.setData("city", e.target.value)}
                        error={form.errors.city}
                    />
                    <TextField
                        label={t("Address")}
                        autoComplete="street-address"
                        value={form.data.address}
                        onChange={(e) =>
                            form.setData("address", e.target.value)
                        }
                        error={form.errors.address}
                    />
                    </>
                    )}
                    <TextArea
                        label={t("Notes")}
                        value={form.data.notes}
                        onChange={(e) => form.setData("notes", e.target.value)}
                        error={form.errors.notes}
                        placeholder={isResponder ? t("e.g. Prefers to be called in the evening") : t("e.g. Call before delivery")}
                    />
                </section>

                <div className="flex justify-end lg:col-span-2">
                    <Button
                        type="submit"
                        loading={form.processing}
                        disabled={!isNew && !form.isDirty}
                        className="w-full sm:w-auto sm:min-w-40"
                    >
                        {isNew ? t("Add customer") : t("Save")}
                    </Button>
                </div>
            </form>
        </Page>
    );
}
