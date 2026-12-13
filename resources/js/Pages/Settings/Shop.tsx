import { useForm } from "@inertiajs/react";
import { Apple, Download, Gem, Lamp, LayoutGrid, Footprints, Plus, Shirt, Smartphone, SprayCan, Sparkles, Check, Trash2, X, type LucideIcon } from "lucide-react";
import { useState, type FormEvent, type ReactNode } from "react";
import type { PaymentType } from "@/Components/orders/shared";
import { ConfirmDeletionSheet } from "@/Components/legal/ConfirmDeletionSheet";
import { Page } from "@/Components/Page";
import { PageHeader } from "@/Components/PageHeader";
import { Group, Row } from "@/Components/ui/Group";
import { MenuSelect } from "@/Components/ui/MenuSelect";
import { SegmentedControl } from "@/Components/ui/SegmentedControl";
import { Button } from "@/Components/ui/Button";
import { TextArea } from "@/Components/ui/TextArea";
import { TextField } from "@/Components/ui/TextField";
import { Toggle } from "@/Components/ui/Toggle";
import { SHOP_TYPES } from "@/lib/catalog";
import { cn } from "@/lib/cn";
import { useT } from "@/lib/i18n";
import { phoneFieldProps } from "@/lib/phone";
import { useMoneyAdornment, useIsClinic } from "@/lib/shop";
import type { CurrencyCode, ShopType } from "@/types/global";

interface CountryOption {
    code: string;
    name: string;
    callingCode: string;
    currency: CurrencyCode;
    currencies: CurrencyCode[];
    timezones: string[];
    defaultTimezone: string;
}

const CURRENCY_NAMES: Record<CurrencyCode, string> = { GEL: "Georgian lari", USD: "US dollar", EUR: "Euro" };

interface Props {
    /** Phone comes without the +995 prefix for Georgian shops ("555 12 34 56"), whole ("+1 212 555 0123") for others. */
    details: {
        name: string;
        phone: string | null;
        country: string;
        currency: CurrencyCode;
        timezone: string;
        address: string | null;
        city: string | null;
        /** Bank accounts, pasted into the "Payment details" message for buyers. */
        paymentDetails: string | null;
        /** How buyers may pay; the AI assistant offers exactly these. */
        paymentMethods: PaymentType[];
        /** An online payment page, if the shop has one. */
        paymentLink: string | null;
        /** GEL, pre-filled on new orders. */
        deliveryFee: string | null;
        /** What the owner picked; null = detected automatically from the products. */
        type: ShopType | null;
        /** What the products point to right now; null with no products yet or a mixed catalog. */
        detectedType: ShopType | null;
        /** The owner's own names for a product's two options; null uses the type's names. */
        optionFirst: string | null;
        optionSecond: string | null;
        /** Whether buyers can return or exchange items; the AI assistant tells buyers so. */
        acceptsReturns: boolean;
        /** The owner's own words on returns (time limit, condition, who pays the delivery). */
        returnPolicy: string | null;
        /** The owner's morning summary (bell and email). */
        morningSummary: boolean;
        /** Delivery prices by city or district (fee in GEL, as typed). */
        deliveryZones: { name: string; fee: string }[];
        /** Time windows buyers pick from; none: no chosen delivery time. */
        deliverySlots: string[];
        /** Orders before this time ("14:00") come the same day; null: from the next day. */
        sameDayUntil: string | null;
        /** The owner's answers to what buyers often ask. */
        faqItems: FaqItem[];
    };
    /** Every country the shop can sell from, with its currencies and time zones. */
    countries: CountryOption[];
    /** Each type's names for the two options, in the reader's language. */
    presets: Record<ShopType, [string, string]>;
}

type FaqItem = { question: string; answer: string };

/** Time windows a shop starts with when it turns on chosen delivery times (each can be removed). */
const DEFAULT_SLOTS = ["10:00–13:00", "13:00–16:00", "16:00–19:00", "19:00–22:00"];

/** The ways a shop can be paid, in the words buyers understand. */
const PAYMENT_CHOICES: { value: PaymentType; label: string }[] = [
    { value: "bank_transfer", label: "Bank transfer" },
    { value: "cod", label: "Cash to the courier" },
    { value: "prepaid_link", label: "Online payment" },
    { value: "cash", label: "Cash at pickup" },
];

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

export default function ShopSettings({ details, presets, countries }: Props) {
    const t = useT();
    const moneyAdornment = useMoneyAdornment();
    // A clinic sells no products and takes no orders: those cards are not there, and their values are not sent.
    const isClinic = useIsClinic();
    const detectedType = details.detectedType;
    // One empty pair to write in when there are none yet.
    const initialFaq = details.faqItems.length > 0 ? details.faqItems : [{ question: "", answer: "" }];
    const form = useForm({
        name: details.name,
        phone: details.phone ?? "",
        country: details.country,
        currency: details.currency,
        timezone: details.timezone,
        address: details.address ?? "",
        city: details.city ?? "",
        payment_details: details.paymentDetails ?? "",
        payment_methods: details.paymentMethods,
        payment_link: details.paymentLink ?? "",
        delivery_fee: details.deliveryFee ?? "",
        type: (details.type ?? "auto") as ShopType | "auto",
        option_first: details.optionFirst ?? "",
        option_second: details.optionSecond ?? "",
        accepts_returns: details.acceptsReturns,
        return_policy: details.returnPolicy ?? "",
        morning_summary: details.morningSummary,
        delivery_zones: details.deliveryZones,
        delivery_slots: details.deliverySlots,
        same_day_until: details.sameDayUntil ?? "",
        faq: initialFaq,
    });
    const errors = form.errors as Record<string, string | undefined>;
    const [newSlot, setNewSlot] = useState("");
    const addSlot = (slot: string) => {
        const value = slot.trim();

        if (value !== "" && !form.data.delivery_slots.includes(value) && form.data.delivery_slots.length < 8) {
            form.setData("delivery_slots", [...form.data.delivery_slots, value]);
        }

        setNewSlot("");
    };

    const automatic = form.data.type === "auto";
    const effectiveType: ShopType = automatic ? (detectedType ?? "other") : (form.data.type as ShopType);
    const EffectiveIcon = TYPE_ICONS[effectiveType];
    const [presetFirst, presetSecond] = presets[effectiveType];
    const typeLabel = (type: ShopType) => t(SHOP_TYPES.find((entry) => entry.value === type)?.label ?? "Something else");
    // Hand-picking opens only for shops that already overrode something (or when a field has an error).
    const [adjusting, setAdjusting] = useState(Boolean(details.type || details.optionFirst || details.optionSecond));
    const showAdjust = adjusting || Boolean(form.errors.type || form.errors.option_first || form.errors.option_second);

    const country = countries.find((option) => option.code === form.data.country) ?? countries[0];
    const phoneField = phoneFieldProps(country.code === "GE");

    /** A new country starts from its usual currency and time zone; the owner can adjust them. */
    const chooseCountry = (code: string) => {
        const next = countries.find((option) => option.code === code);

        if (next) {
            form.setData((data) => ({ ...data, country: code, currency: next.currency, timezone: next.defaultTimezone }));
        }
    };

    const submit = (event: FormEvent) => {
        event.preventDefault();
        // Sent only when edited: answers written as one text earlier never block saving something else.
        form.transform(({ faq, ...data }) => {
            const sent = isClinic
                ? { name: data.name, phone: data.phone, country: data.country, currency: data.currency, timezone: data.timezone, address: data.address, city: data.city }
                : data;

            return JSON.stringify(faq) === JSON.stringify(initialFaq) ? sent : { ...sent, faq };
        });
        form.put(route("settings.shop.update"), { preserveScroll: true });
    };

    const [deleteOpen, setDeleteOpen] = useState(false);

    return (
        <Page narrow>
            <PageHeader back={{ href: route("more"), label: t("More") }} title={isClinic ? t("Clinic details") : t("Shop details")} subtitle={isClinic ? t("The assistant gives patients this address and phone.") : t("Used on delivery lists and messages to buyers.")} />

            <form onSubmit={submit} className="flex flex-col gap-5" noValidate>
                {!isClinic && (
                <Card title={t("What do you sell?")} description={t("Worked out from your products, so products, orders and replies use the right words.")}>
                    {/* The result in one line. Picking by hand is tucked away: most shops never need it. */}
                    <div className="glass-well flex flex-wrap items-center gap-x-3 gap-y-2 rounded-xl px-4 py-3.5">
                        <span className="flex size-9 shrink-0 items-center justify-center rounded-lg bg-surface text-accent shadow-card">
                            {automatic ? <Sparkles className="size-4.5" aria-hidden="true" /> : <EffectiveIcon className="size-4.5" aria-hidden="true" />}
                        </span>
                        <span className="flex min-w-[10rem] flex-1 flex-col">
                            <span className="text-callout font-semibold text-fg">{effectiveType === "other" && automatic ? t("Any kind of goods") : typeLabel(effectiveType)}</span>
                            <span className="text-footnote text-fg-3">
                                {automatic
                                    ? detectedType
                                        ? t("Detected from your products")
                                        : t("Add products and we will adapt to them automatically.")
                                    : t("Chosen by you")}
                            </span>
                        </span>
                        <span className="flex flex-wrap gap-1.5" aria-label={t("Products are described by")}>
                            <span className="rounded-full bg-surface px-3 py-1 text-footnote font-semibold text-fg shadow-card">{form.data.option_first.trim() || presetFirst}</span>
                            <span className="rounded-full bg-surface px-3 py-1 text-footnote font-semibold text-fg shadow-card">{form.data.option_second.trim() || presetSecond}</span>
                        </span>
                        <button
                            type="button"
                            onClick={() => setAdjusting((open) => !open)}
                            aria-expanded={showAdjust}
                            className="hit-area text-footnote font-semibold text-accent hover:underline"
                        >
                            {showAdjust ? t("Done") : t("Change")}
                        </button>
                    </div>

                    {showAdjust && (
                        <div className="enter-fade flex flex-col gap-4">
                            <div role="radiogroup" aria-label={t("What do you sell?")} className="grid grid-cols-1 gap-2.5 min-[420px]:grid-cols-2 sm:gap-3 lg:grid-cols-3">
                                <TypeTile
                                    icon={Sparkles}
                                    label={t("Automatic")}
                                    detail={detectedType ? typeLabel(detectedType) : t("Any kind of goods")}
                                    selected={automatic}
                                    onSelect={() => form.setData("type", "auto")}
                                />
                                {SHOP_TYPES.map((type) => (
                                    <TypeTile
                                        key={type.value}
                                        icon={TYPE_ICONS[type.value]}
                                        label={t(type.label)}
                                        selected={form.data.type === type.value}
                                        onSelect={() => form.setData("type", type.value)}
                                    />
                                ))}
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
                        </div>
                    )}
                </Card>
                )}

                <Card title={isClinic ? t("Where your clinic is") : t("Where you sell")} description={t("Sets your currency, phone numbers and time zone.")}>
                    <div className="grid grid-cols-1 gap-4 lg:grid-cols-2 lg:gap-x-8 lg:gap-y-5">
                        <MenuSelect label={t("Country")} value={form.data.country} onChange={chooseCountry} groups={[{ options: countries.map((option) => ({ value: option.code, label: option.name })) }]} />
                        <MenuSelect
                            label={t("Time zone")}
                            value={form.data.timezone}
                            onChange={(timezone) => form.setData("timezone", timezone)}
                            groups={[{ options: country.timezones.map((zone) => ({ value: zone, label: zone.replace(/_/g, " ") })) }]}
                        />
                    </div>
                    <div className="flex flex-col gap-1.5">
                        <span className="px-1 text-footnote font-medium text-fg-2">{t("Currency")}</span>
                        <SegmentedControl<CurrencyCode>
                            label={t("Currency")}
                            value={form.data.currency}
                            onChange={(currency) => form.setData("currency", currency)}
                            options={country.currencies.map((currency) => ({ value: currency, label: `${currency} · ${t(CURRENCY_NAMES[currency])}` }))}
                        />
                        {form.data.currency !== details.currency && (
                            <p className="rounded-xl bg-warning-soft px-4 py-3 text-footnote text-warning">
                                {t("Your prices are not converted. Every amount you have saved keeps its number and only the currency sign changes, so check your prices after saving.")}
                            </p>
                        )}
                        {form.errors.currency && <p className="px-1 text-footnote text-danger">{form.errors.currency}</p>}
                    </div>
                </Card>

                <Card title={isClinic ? t("Clinic") : t("Shop")}>
                    <div className="grid grid-cols-1 gap-4 lg:grid-cols-2 lg:gap-x-8 lg:gap-y-5">
                        <TextField label={isClinic ? t("Clinic name") : t("Shop name")} value={form.data.name} onChange={(e) => form.setData("name", e.target.value)} error={form.errors.name} />
                        <TextField
                            label={isClinic ? t("Clinic phone") : t("Shop phone")}
                            type="tel"
                            inputMode="tel"
                            {...phoneField}
                            value={form.data.phone}
                            onChange={(e) => form.setData("phone", e.target.value)}
                            error={form.errors.phone}
                        />
                        <TextField label={t("City")} autoComplete="address-level2" value={form.data.city} onChange={(e) => form.setData("city", e.target.value)} error={form.errors.city} />
                        <TextField
                            label={isClinic ? t("Address") : t("Pickup address")}
                            autoComplete="street-address"
                            value={form.data.address}
                            onChange={(e) => form.setData("address", e.target.value)}
                            error={form.errors.address}
                        />
                    </div>
                </Card>

                {!isClinic && (
                <>
                <Card id="payments" title={t("Orders and payments")}>
                    <div className="grid grid-cols-1 gap-4 lg:grid-cols-2 lg:gap-x-8 lg:gap-y-5">
                        <fieldset className="flex flex-col gap-2.5 lg:col-span-2">
                            <legend className="text-footnote font-semibold text-fg">{t("How buyers can pay")}</legend>
                            <p className="mt-0.5 text-footnote text-fg-2">{t("The AI assistant offers buyers exactly these, and gives the details of the one they pick.")}</p>
                            <div className="grid grid-cols-2 gap-2.5 sm:gap-3">
                                {PAYMENT_CHOICES.map((choice) => {
                                    const selected = form.data.payment_methods.includes(choice.value);

                                    return (
                                        <button
                                            key={choice.value}
                                            type="button"
                                            role="checkbox"
                                            aria-checked={selected}
                                            onClick={() =>
                                                form.setData(
                                                    "payment_methods",
                                                    selected ? form.data.payment_methods.filter((value) => value !== choice.value) : [...form.data.payment_methods, choice.value],
                                                )
                                            }
                                            className={cn(
                                                "pressable flex min-h-12 items-center justify-center gap-1.5 rounded-lg px-3 text-center text-footnote font-semibold ring-1 transition-colors duration-150 ring-inset",
                                                selected ? "bg-fg text-canvas ring-transparent" : "text-fg-2 ring-separator hover:bg-fg/4.5 hover:text-fg",
                                            )}
                                        >
                                            {selected && <Check className="size-4 shrink-0" aria-hidden="true" />}
                                            {t(choice.label)}
                                        </button>
                                    );
                                })}
                            </div>
                            {form.errors.payment_methods && <p className="text-footnote text-danger">{form.errors.payment_methods}</p>}
                            <p className="text-footnote text-fg-3">
                                {form.data.payment_methods.includes("cash")
                                    ? t("Buyers can also collect their order in person, without the delivery fee. Every courier delivery pays it.")
                                    : t("Every order goes by courier and pays the delivery fee. Tick “Cash at pickup” to let buyers collect it in person.")}
                            </p>
                        </fieldset>
                        {form.data.payment_methods.includes("prepaid_link") && (
                            <TextField
                                label={t("Online payment link")}
                                type="url"
                                inputMode="url"
                                value={form.data.payment_link}
                                onChange={(e) => form.setData("payment_link", e.target.value)}
                                error={form.errors.payment_link}
                                placeholder="https://"
                                hint={t("Optional. Without it, the team sends buyers a payment link when confirming the order.")}
                                className="lg:col-span-2"
                            />
                        )}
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
                            {...moneyAdornment}
                            placeholder="6"
                            hint={t("Filled in on new orders. You can change it per order.")}
                        />
                    </div>
                </Card>

                <Card id="delivery" title={t("Delivery")} description={t("Buyers see these prices on your website, and the AI assistant uses them in chats.")}>
                    <div className="flex flex-col gap-2">
                        <span className="px-1 text-footnote font-medium text-fg-2">{t("Prices by city or district")}</span>
                        {form.data.delivery_zones.map((zone, index) => (
                            <div key={index} className="flex items-start gap-2">
                                <TextField
                                    label={t("City or district")}
                                    hideLabel
                                    className="min-w-0 flex-1"
                                    value={zone.name}
                                    onChange={(e) => form.setData("delivery_zones", form.data.delivery_zones.map((item, i) => (i === index ? { ...item, name: e.target.value } : item)))}
                                    error={errors[`delivery_zones.${index}.name`]}
                                    placeholder={t("e.g. Tbilisi")}
                                    maxLength={60}
                                />
                                <TextField
                                    label={t("Price")}
                                    hideLabel
                                    className="w-28 shrink-0"
                                    inputMode="decimal"
                                    value={zone.fee}
                                    onChange={(e) => form.setData("delivery_zones", form.data.delivery_zones.map((item, i) => (i === index ? { ...item, fee: e.target.value } : item)))}
                                    error={errors[`delivery_zones.${index}.fee`]}
                                    {...moneyAdornment}
                                    placeholder="5"
                                />
                                <button
                                    type="button"
                                    onClick={() => form.setData("delivery_zones", form.data.delivery_zones.filter((_, i) => i !== index))}
                                    aria-label={t("Remove")}
                                    className="pressable mt-1.5 flex size-9 shrink-0 items-center justify-center rounded-lg text-fg-3 hover:bg-surface-2 hover:text-danger"
                                >
                                    <X className="size-4" />
                                </button>
                            </div>
                        ))}
                        {form.data.delivery_zones.length < 20 && (
                            <button
                                type="button"
                                onClick={() => form.setData("delivery_zones", [...form.data.delivery_zones, { name: "", fee: "" }])}
                                className="pressable flex h-10 w-fit items-center gap-1.5 rounded-lg px-2 text-callout font-medium text-accent hover:bg-surface-2"
                            >
                                <Plus className="size-4" />
                                {t("Add a city or district")}
                            </button>
                        )}
                        <p className="px-1 text-footnote text-pretty text-fg-3">
                            {form.data.delivery_zones.length > 0
                                ? t("Anywhere else costs the usual delivery price above.")
                                : t("Optional. Add places where delivery costs differently, e.g. Tbilisi 5 ₾, Rustavi 8 ₾.")}
                        </p>
                    </div>

                    <div className="flex flex-col gap-3 border-t border-separator pt-4">
                        <Toggle
                            checked={form.data.delivery_slots.length > 0}
                            onChange={(checked) => form.setData("delivery_slots", checked ? DEFAULT_SLOTS : [])}
                            label={t("Buyers choose the delivery day and time")}
                            description={t("Good for flowers, cakes and food. The website and the assistant ask for both.")}
                        />
                        {form.data.delivery_slots.length > 0 && (
                            <>
                                <div className="flex flex-wrap gap-2">
                                    {form.data.delivery_slots.map((slot) => (
                                        <span key={slot} className="glass-well flex h-9 items-center gap-1 rounded-lg pr-1 pl-3 text-callout tabular-nums">
                                            {slot}
                                            <button
                                                type="button"
                                                onClick={() => form.setData("delivery_slots", form.data.delivery_slots.filter((item) => item !== slot))}
                                                aria-label={t("Remove")}
                                                className="pressable flex size-7 items-center justify-center rounded-md text-fg-3 hover:text-danger"
                                            >
                                                <X className="size-3.5" />
                                            </button>
                                        </span>
                                    ))}
                                </div>
                                {form.data.delivery_slots.length < 8 && (
                                    <div className="flex items-start gap-2">
                                        <TextField
                                            label={t("Time window")}
                                            hideLabel
                                            className="min-w-0 flex-1 sm:max-w-60"
                                            value={newSlot}
                                            onChange={(e) => setNewSlot(e.target.value)}
                                            onKeyDown={(e) => {
                                                if (e.key === "Enter") {
                                                    e.preventDefault();
                                                    addSlot(newSlot);
                                                }
                                            }}
                                            placeholder="10:00–13:00"
                                            maxLength={40}
                                        />
                                        <Button type="button" variant="secondary" onClick={() => addSlot(newSlot)} disabled={newSlot.trim() === ""}>
                                            {t("Add")}
                                        </Button>
                                    </div>
                                )}
                                {errors.delivery_slots && <p className="px-1 text-footnote text-danger">{errors.delivery_slots}</p>}
                            </>
                        )}
                        <TextField
                            label={t("Same-day delivery for orders until")}
                            type="time"
                            className="sm:max-w-sm"
                            value={form.data.same_day_until}
                            onChange={(e) => form.setData("same_day_until", e.target.value)}
                            error={form.errors.same_day_until}
                            hint={t("Optional. Leave empty when orders go out the next day.")}
                        />
                    </div>
                </Card>
                </>
                )}

                <Card
                    id="answers"
                    title={isClinic ? t("Questions patients often ask") : t("Questions buyers often ask")}
                    description={isClinic ? t("The AI assistant answers from it.") : t("Shown on your website, and the AI assistant answers from it.")}
                >
                    <ol className="flex flex-col gap-3">
                        {form.data.faq.map((item, index) => {
                            const change = (part: Partial<FaqItem>) => form.setData("faq", form.data.faq.map((other, i) => (i === index ? { ...other, ...part } : other)));

                            return (
                                <li key={index} className="glass-well flex flex-col gap-3 rounded-xl p-3 sm:p-4">
                                    <div className="flex items-center justify-between gap-3">
                                        <span className="px-1 text-footnote font-semibold text-fg-2">{t("Question :number", { number: index + 1 })}</span>
                                        <button
                                            type="button"
                                            onClick={() => form.setData("faq", form.data.faq.filter((_, i) => i !== index))}
                                            aria-label={t("Remove question :number", { number: index + 1 })}
                                            className="pressable flex size-9 shrink-0 items-center justify-center rounded-lg text-fg-3 hover:bg-surface-2 hover:text-danger"
                                        >
                                            <Trash2 className="size-4" />
                                        </button>
                                    </div>
                                    <TextField
                                        label={t("Question")}
                                        value={item.question}
                                        maxLength={200}
                                        onChange={(e) => change({ question: e.target.value })}
                                        error={errors[`faq.${index}.question`]}
                                        placeholder={isClinic ? t("Do you see children?") : t("How long does delivery take?")}
                                    />
                                    <TextArea
                                        label={t("Answer")}
                                        rows={3}
                                        value={item.answer}
                                        maxLength={1000}
                                        onChange={(e) => change({ answer: e.target.value })}
                                        error={errors[`faq.${index}.answer`]}
                                        placeholder={isClinic ? t("Yes, from the age of 4, with a parent.") : t("In Tbilisi the next day, elsewhere in 2–3 days.")}
                                    />
                                </li>
                            );
                        })}
                    </ol>
                    {form.data.faq.length < 20 && (
                        <button
                            type="button"
                            onClick={() => form.setData("faq", [...form.data.faq, { question: "", answer: "" }])}
                            className="pressable flex h-10 w-fit items-center gap-1.5 rounded-lg px-2 text-callout font-medium text-accent hover:bg-surface-2"
                        >
                            <Plus className="size-4" />
                            {t("Add a question")}
                        </button>
                    )}
                    {errors.faq && <p className="px-1 text-footnote text-danger">{errors.faq}</p>}
                </Card>

                {!isClinic && (
                <>
                <Card id="returns" title={t("Returns and exchanges")} description={t("The AI assistant tells buyers exactly this when they ask.")}>
                    <Toggle
                        checked={form.data.accepts_returns}
                        onChange={(checked) => form.setData("accepts_returns", checked)}
                        label={t("Buyers can return or exchange items")}
                        description={
                            form.data.accepts_returns
                                ? t("Return and exchange requests go to “Needs a person” for your team.")
                                : t("The assistant tells buyers the shop does not take returns. Wrong or damaged items still go to your team.")
                        }
                    />
                    <TextArea
                        label={form.data.accepts_returns ? t("Return conditions") : t("Note for buyers")}
                        rows={3}
                        value={form.data.return_policy}
                        onChange={(e) => form.setData("return_policy", e.target.value)}
                        error={form.errors.return_policy}
                        placeholder={
                            form.data.accepts_returns
                                ? t("Within 14 days, unworn and with the tag. The buyer pays the delivery back.")
                                : t("Please check the item when the courier brings it.")
                        }
                    />
                    <p className="-mt-2 px-1 text-footnote text-fg-3">{t("Optional. The assistant uses only what you write here and never promises more.")}</p>
                </Card>

                <Card title={t("Morning summary")}>
                    <Toggle
                        checked={form.data.morning_summary}
                        onChange={(checked) => form.setData("morning_summary", checked)}
                        label={t("Send me the day at a glance at 9:00")}
                        description={t("Orders to confirm and send, chats waiting, sizes running out and payments due. In the bell and by email, to the owner.")}
                    />
                </Card>
                </>
                )}

                <div className="flex justify-end">
                    <Button type="submit" loading={form.processing} disabled={!form.isDirty} className="w-full sm:w-auto sm:min-w-40">
                        {t("Save")}
                    </Button>
                </div>
            </form>

            {/* The shop's data: a full copy any time, and deleting everything for good. */}
            <Group
                title={isClinic ? t("Your clinic's data") : t("Your shop's data")}
                footer={
                    isClinic
                        ? t("The export is one file with your services, AI knowledge and chats. Deleting the clinic removes all of it at once, with photos and videos, and cannot be undone.")
                        : t("The export is one file with your products, orders, customers, chats and finances. Deleting the shop removes all of it at once, with photos and videos, and cannot be undone.")
                }
                className="mt-10"
            >
                <Row
                    icon={<Download />}
                    iconTint="bg-[#30b0c7]"
                    label={isClinic ? t("Export the clinic's data") : t("Export the shop's data")}
                    detail={t("Download everything as a file")}
                    onClick={() => window.location.assign(route("settings.shop.export"))}
                />
                <Row icon={<Trash2 />} iconTint="bg-danger" label={isClinic ? t("Delete the clinic") : t("Delete the shop")} onClick={() => setDeleteOpen(true)} danger />
            </Group>

            <ConfirmDeletionSheet
                open={deleteOpen}
                onOpenChange={setDeleteOpen}
                title={isClinic ? t("Delete the clinic?") : t("Delete the shop?")}
                description={
                    isClinic
                        ? t("Services, AI knowledge, chats with their photos and videos, the team and connected accounts are deleted at once. It cannot be undone. Export the data first if you want a copy. Enter your password to confirm.")
                        : t("Products, orders, customers, chats with their photos and videos, finances, the team and connected accounts are deleted at once. It cannot be undone. Export the data first if you want a copy. Enter your password to confirm.")
                }
                action={route("settings.shop.destroy")}
                confirmLabel={isClinic ? t("Delete the clinic") : t("Delete the shop")}
            />
        </Page>
    );
}

function Card({ id, title, description, children }: { id?: string; title: string; description?: string; children: ReactNode }) {
    return (
        <section id={id} className="flex scroll-mt-20 flex-col gap-4 rounded-xl bg-surface p-5 shadow-card sm:p-6">
            <div>
                <h2 className="text-headline text-fg">{title}</h2>
                {description && <p className="mt-0.5 text-footnote text-fg-2">{description}</p>}
            </div>
            {children}
        </section>
    );
}

/** One choice in the "what do you sell" grid. */
function TypeTile({ icon: Icon, label, detail, selected, onSelect }: { icon: LucideIcon; label: string; detail?: string; selected: boolean; onSelect: () => void }) {
    return (
        <button
            type="button"
            role="radio"
            aria-checked={selected}
            onClick={onSelect}
            className={cn(
                "pressable flex min-h-14 items-center gap-3 rounded-xl px-3.5 py-3 text-left transition-[background-color,box-shadow] duration-150 ring-inset",
                selected ? "bg-accent-soft ring-2 ring-accent" : "bg-surface-2/60 ring-1 ring-transparent hover:bg-surface-2",
            )}
        >
            <Icon className={cn("size-5 shrink-0", selected ? "text-accent" : "text-fg-3")} strokeWidth={2} aria-hidden="true" />
            <span className="flex min-w-0 flex-1 flex-col">
                <span className="text-footnote leading-snug font-semibold text-fg">{label}</span>
                {detail && <span className="text-caption text-fg-3">{detail}</span>}
            </span>
            {selected && <Check className="size-4 shrink-0 text-accent" strokeWidth={2.6} aria-hidden="true" />}
        </button>
    );
}
