import { useForm } from "@inertiajs/react";
import { Apple, Gem, Lamp, LayoutGrid, Footprints, Shirt, Smartphone, SprayCan, Check, type LucideIcon } from "lucide-react";
import type { FormEvent, ReactNode } from "react";
import { PageHeader } from "@/Components/PageHeader";
import { Button } from "@/Components/ui/Button";
import { TextArea } from "@/Components/ui/TextArea";
import { TextField } from "@/Components/ui/TextField";
import { SHOP_TYPES } from "@/lib/catalog";
import { cn } from "@/lib/cn";
import { useT } from "@/lib/i18n";
import type { ShopType } from "@/types/global";

interface Props {
    /** Phone comes without the +995 prefix, formatted "555 12 34 56". */
    details: {
        name: string;
        phone: string | null;
        address: string | null;
        city: string | null;
        /** Bank accounts, pasted into the "Payment details" message for buyers. */
        paymentDetails: string | null;
        /** GEL, pre-filled on new orders. */
        deliveryFee: string | null;
        /** What the shop sells; null until the owner picks. */
        type: ShopType | null;
        /** The owner's own names for a product's two options; null uses the type's names. */
        optionFirst: string | null;
        optionSecond: string | null;
    };
    /** Each type's names for the two options, in the reader's language. */
    presets: Record<ShopType, [string, string]>;
}

const TYPE_ICONS: Record<ShopType, LucideIcon> = {
    clothing: Shirt,
    shoes: Footprints,
    cosmetics: SprayCan,
    jewelry: Gem,
    electronics: Smartphone,
    food: Apple,
    home: Lamp,
    other: LayoutGrid,
};

export default function ShopSettings({ details, presets }: Props) {
    const t = useT();
    const form = useForm({
        name: details.name,
        phone: details.phone ?? "",
        address: details.address ?? "",
        city: details.city ?? "",
        payment_details: details.paymentDetails ?? "",
        delivery_fee: details.deliveryFee ?? "",
        type: (details.type ?? "") as ShopType | "",
        option_first: details.optionFirst ?? "",
        option_second: details.optionSecond ?? "",
    });

    const [presetFirst, presetSecond] = presets[form.data.type || "other"];

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.put(route("settings.shop.update"), { preserveScroll: true });
    };

    return (
        <div className="mx-auto w-full max-w-4xl">
            <PageHeader back={{ href: route("more"), label: t("More") }} title={t("Shop details")} subtitle={t("Used on delivery lists and messages to buyers.")} />

            <form onSubmit={submit} className="flex flex-col gap-5" noValidate>
                <Card title={t("What do you sell?")} description={t("Products, orders and chat replies use the right words for your goods: sizes for clothes, volume for cosmetics, weight for food.")}>
                    <div role="radiogroup" aria-label={t("What do you sell?")} className="grid grid-cols-2 gap-2 sm:grid-cols-4">
                        {SHOP_TYPES.map((type) => {
                            const Icon = TYPE_ICONS[type.value];
                            const selected = form.data.type === type.value;

                            return (
                                <button
                                    key={type.value}
                                    type="button"
                                    role="radio"
                                    aria-checked={selected}
                                    onClick={() => form.setData("type", type.value)}
                                    className={cn(
                                        "pressable relative flex min-h-20 flex-col items-start justify-between gap-2 rounded-2xl p-3.5 text-left ring-1 transition-[background-color,box-shadow] duration-150 ring-inset",
                                        selected ? "bg-accent-soft ring-2 ring-accent" : "bg-surface-2/60 ring-transparent hover:bg-surface-2",
                                    )}
                                >
                                    <Icon className={cn("size-5", selected ? "text-accent" : "text-fg-3")} strokeWidth={2} aria-hidden="true" />
                                    <span className="text-footnote font-semibold text-fg">{t(type.label)}</span>
                                    {selected && <Check className="absolute top-3 right-3 size-4 text-accent" strokeWidth={2.6} aria-hidden="true" />}
                                </button>
                            );
                        })}
                    </div>
                    {form.errors.type && <p className="px-1 text-footnote text-danger">{form.errors.type}</p>}

                    <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <TextField
                            label={t("First option of a product")}
                            value={form.data.option_first}
                            onChange={(e) => form.setData("option_first", e.target.value)}
                            error={form.errors.option_first}
                            placeholder={presetFirst}
                            hint={t("Leave empty to use “:name”.", { name: presetFirst })}
                        />
                        <TextField
                            label={t("Second option of a product")}
                            value={form.data.option_second}
                            onChange={(e) => form.setData("option_second", e.target.value)}
                            error={form.errors.option_second}
                            placeholder={presetSecond}
                            hint={t("Leave empty to use “:name”.", { name: presetSecond })}
                        />
                    </div>
                </Card>

                <Card title={t("Shop")}>
                    <div className="grid grid-cols-1 gap-4 lg:grid-cols-2 lg:gap-x-6 lg:gap-y-5">
                        <TextField label={t("Shop name")} value={form.data.name} onChange={(e) => form.setData("name", e.target.value)} error={form.errors.name} />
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
                        <TextField label={t("City")} autoComplete="address-level2" value={form.data.city} onChange={(e) => form.setData("city", e.target.value)} error={form.errors.city} />
                        <TextField
                            label={t("Pickup address")}
                            autoComplete="street-address"
                            value={form.data.address}
                            onChange={(e) => form.setData("address", e.target.value)}
                            error={form.errors.address}
                        />
                    </div>
                </Card>

                <Card title={t("Orders and payments")}>
                    <div className="grid grid-cols-1 gap-4 lg:grid-cols-2 lg:gap-x-6 lg:gap-y-5">
                        <TextArea
                            label={t("Bank details for buyers")}
                            rows={3}
                            value={form.data.payment_details}
                            onChange={(e) => form.setData("payment_details", e.target.value)}
                            error={form.errors.payment_details}
                            placeholder={t("TBC: GE00TB0000000000000000\nBank of Georgia: GE00BG0000000000000000")}
                            className="lg:col-span-2"
                        />
                        <TextField
                            label={t("Usual delivery price")}
                            inputMode="decimal"
                            value={form.data.delivery_fee}
                            onChange={(e) => form.setData("delivery_fee", e.target.value)}
                            error={form.errors.delivery_fee}
                            trailing={<span className="pr-4 text-body text-fg-3">₾</span>}
                            placeholder="6"
                            hint={t("Filled in on new orders. You can change it per order.")}
                        />
                    </div>
                </Card>

                <div className="flex justify-end">
                    <Button type="submit" loading={form.processing} disabled={!form.isDirty} className="w-full sm:w-auto sm:min-w-40">
                        {t("Save")}
                    </Button>
                </div>
            </form>
        </div>
    );
}

function Card({ title, description, children }: { title: string; description?: string; children: ReactNode }) {
    return (
        <section className="flex flex-col gap-4 rounded-3xl bg-surface p-5 shadow-card sm:p-6">
            <div>
                <h2 className="text-headline text-fg">{title}</h2>
                {description && <p className="mt-0.5 text-footnote text-fg-2">{description}</p>}
            </div>
            {children}
        </section>
    );
}
