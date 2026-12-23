import { router, useForm } from "@inertiajs/react";
import { Apple, Bot, CircleHelp, CreditCard, Database, Download, Gem, Lamp, LayoutGrid, Footprints, Plus, Shirt, Smartphone, SprayCan, Sparkles, Check, Store, Trash2, Truck, Undo2, X, type LucideIcon } from "lucide-react";
import { useEffect, useRef, useState, type FormEvent } from "react";
import type { PaymentType } from "@/Components/orders/shared";
import { ConfirmDeletionSheet } from "@/Components/legal/ConfirmDeletionSheet";
import { Page } from "@/Components/Page";
import { PageHeader } from "@/Components/PageHeader";
import { AutofillCard, type Autofill } from "@/Components/shop-details/AutofillCard";
import { Card } from "@/Components/shop-details/Card";
import { KnowledgeCard, showField, type Topic } from "@/Components/shop-details/KnowledgeCard";
import { MorningSummaryCard, type SummaryRow, type SummaryTopic } from "@/Components/shop-details/MorningSummaryCard";
import { SectionList, type SectionItem } from "@/Components/shop-details/SectionList";
import { UnansweredQuestions, type UnansweredQuestion } from "@/Components/shop-details/UnansweredQuestions";
import { useSections } from "@/Components/shop-details/useSections";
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
import { currencySymbol, symbolFirst } from "@/lib/money";
import { phoneFieldProps } from "@/lib/phone";
import { useMoneyAdornment, useHasBookings, useIsResponder } from "@/lib/shop";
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
        /** Everything the owner ticked (empty when detected automatically). */
        types: ShopType[];
        /** Every kind of goods the products clearly contain, most products first. */
        detectedTypes: ShopType[];
        /** The owner's own names for a product's two options; null uses the type's names. */
        optionFirst: string | null;
        optionSecond: string | null;
        /** Whether buyers can return or exchange items; the AI assistant tells buyers so. */
        acceptsReturns: boolean;
        /** The owner's own words on returns (time limit, condition, who pays the delivery). */
        returnPolicy: string | null;
        /** The owner's morning summary (on this page and in the bell), its hour and what it tells. */
        morningSummary: boolean;
        morningSummaryHour: number;
        morningSummaryTopics: SummaryTopic[];
        /** Delivery prices by city or district (fee in GEL, as typed). */
        deliveryZones: { name: string; fee: string }[];
        /** Time windows buyers pick from; none: no chosen delivery time. */
        deliverySlots: string[];
        /** Orders before this time ("14:00") come the same day; null: from the next day. */
        sameDayUntil: string | null;
        /** The owner's answers to what buyers often ask. */
        faqItems: FaqItem[];
        /** The assistant's first message as the owner wrote it; null = the built-in one. */
        aiIntro: string | null;
        aiIntroOff: boolean;
        /** A clinic's first message, the same for all clinics; null for everyone else. */
        fixedIntro: string | null;
        websiteUrl: string | null;
        /** What the owner told the assistant about the shop, in their own words. */
        facts: Record<FactKey, string | null>;
    };
    /** Filling the page in from Instagram, Facebook and the website (shops only). */
    autofill: Autofill | null;
    limits: { faqItems: number; faqChars: number; facts: Record<FactKey, number> };
    /** The day at a glance as it stands now (shops only). */
    summaryRows: SummaryRow[];
    /** Buyers' questions the assistant could not answer (shops only). */
    questions: UnansweredQuestion[];
    /** Every country the shop can sell from, with its currencies and time zones. */
    countries: CountryOption[];
    /** Each type's names for the two options, in the reader's language. */
    presets: Record<ShopType, [string, string]>;
}

type FaqItem = { question: string; answer: string };

/** The keys of App\Enums\ShopFact. */
type FactKey =
    | "about"
    | "opening_hours"
    | "reply_hours"
    | "delivery_time_city"
    | "delivery_time_elsewhere"
    | "delivery_abroad"
    | "authenticity"
    | "warranty"
    | "size_guide"
    | "discounts_note"
    | "gift_wrapping"
    | "preorders"
    | "wholesale"
    | "extra_info";

/** Questions buyers often ask that no other field answers. Each one starts a row. */
const SUGGESTED_QUESTIONS = [
    "Can I check the item before paying?",
    "Do you deliver on weekends?",
    "Can I try it on before buying?",
    "Do you have a physical store?",
    "Can I change my order after placing it?",
    "How do I care for the item?",
];

/** Counted as the server counts them: by character, without the spaces around. */
const faqLength = (items: FaqItem[]) => items.reduce((total, item) => total + Array.from(item.question.trim()).length + Array.from(item.answer.trim()).length, 0);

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

const FORM_ID = "shop-details-form";

type SectionId = "about" | "products" | "delivery" | "payments" | "returns" | "answers" | "assistant" | "data";

/** The section each field is in: where a link, a missing topic or an error leads, and which section has edits. */
const FIELD_SECTIONS: Record<string, SectionId> = {
    name: "about",
    phone: "about",
    city: "about",
    address: "about",
    about: "about",
    opening_hours: "about",
    reply_hours: "about",
    country: "about",
    currency: "about",
    timezone: "about",
    type: "products",
    types: "products",
    option_first: "products",
    option_second: "products",
    size_guide: "products",
    discounts_note: "products",
    gift_wrapping: "products",
    preorders: "products",
    wholesale: "products",
    delivery_fee: "delivery",
    delivery_zones: "delivery",
    delivery_slots: "delivery",
    same_day_until: "delivery",
    delivery_time_city: "delivery",
    delivery_time_elsewhere: "delivery",
    delivery_abroad: "delivery",
    payment_details: "payments",
    payment_methods: "payments",
    payment_link: "payments",
    accepts_returns: "returns",
    return_policy: "returns",
    authenticity: "returns",
    warranty: "returns",
    faq: "answers",
    ai_intro: "assistant",
    extra_info: "assistant",
    morning_summary: "data",
    morning_summary_hour: "data",
    morning_summary_topics: "data",
};

/** Places inside a section that other pages link to. */
const ANCHOR_SECTIONS: Record<string, SectionId> = {
    website: "about",
    sizing: "products",
    extras: "products",
    unanswered: "answers",
    "first-message": "assistant",
    "anything-else": "assistant",
};

export default function ShopSettings({ details, autofill, presets, countries, limits, summaryRows, questions }: Props) {
    const t = useT();
    const moneyAdornment = useMoneyAdornment();
    // A clinic sells no products and takes no orders: those cards are not there, and their values are not sent.
    const isClinic = useHasBookings();
    const isResponder = useIsResponder();
    const isShop = !isClinic && !isResponder;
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
        types: details.types,
        option_first: details.optionFirst ?? "",
        option_second: details.optionSecond ?? "",
        accepts_returns: details.acceptsReturns,
        return_policy: details.returnPolicy ?? "",
        morning_summary: details.morningSummary,
        morning_summary_hour: details.morningSummaryHour,
        morning_summary_topics: details.morningSummaryTopics,
        delivery_zones: details.deliveryZones,
        delivery_slots: details.deliverySlots,
        same_day_until: details.sameDayUntil ?? "",
        faq: initialFaq,
        // Empty until the owner writes one: without it the assistant answers straight away.
        ai_intro: details.aiIntro ?? "",
        website_url: details.websiteUrl ?? "",
        ...(Object.fromEntries(Object.entries(details.facts).map(([key, value]) => [key, value ?? ""])) as Record<FactKey, string>),
    });
    // What the server has, to show which sections have edits.
    const [saved, setSaved] = useState(form.data);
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
    const effectiveTypes: ShopType[] = automatic ? details.detectedTypes : form.data.types;
    const effectiveType: ShopType = automatic ? (detectedType ?? effectiveTypes[0] ?? "other") : (form.data.types[0] ?? (form.data.type as ShopType));
    const EffectiveIcon = TYPE_ICONS[effectiveType];
    // Ticking a kind adds it (a shop of dresses and shoes ticks both); the first one ticked is the main one. Nothing ticked = automatic.
    const toggleType = (value: ShopType) => {
        const next = form.data.types.includes(value) ? form.data.types.filter((one) => one !== value) : [...form.data.types, value].slice(-4);

        form.setData((data) => ({ ...data, types: next, type: next[0] ?? "auto" }));
    };
    const [presetFirst, presetSecond] = presets[effectiveType];
    const typeLabel = (type: ShopType) => t(SHOP_TYPES.find((entry) => entry.value === type)?.label ?? "Something else");
    // Hand-picking opens only for shops that already overrode something (or when a field has an error).
    const [adjusting, setAdjusting] = useState(Boolean(details.type || details.optionFirst || details.optionSecond));
    const showAdjust = adjusting || Boolean(form.errors.type || form.errors.option_first || form.errors.option_second);

    const [regionOpen, setRegionOpen] = useState(false);
    const showRegion = regionOpen || Boolean(form.errors.country || form.errors.currency || form.errors.timezone);
    // Optional facts stay folded until they are filled in or asked for.
    const [unfolded, setUnfolded] = useState<string[]>([]);

    const country = countries.find((option) => option.code === form.data.country) ?? countries[0];
    const phoneField = phoneFieldProps(country.code === "GE");

    /** A new country starts from its usual currency and time zone; the owner can adjust them. */
    const chooseCountry = (code: string) => {
        const next = countries.find((option) => option.code === code);

        if (next) {
            form.setData((data) => ({ ...data, country: code, currency: next.currency, timezone: next.defaultTimezone }));
        }
    };

    const faqChanged = JSON.stringify(form.data.faq) !== JSON.stringify(initialFaq);
    const faqChars = faqLength(form.data.faq);
    const faqTooLong = isShop && faqChanged && faqChars > limits.faqChars;

    const submit = (event: FormEvent) => {
        event.preventDefault();

        if (faqTooLong) {
            reveal("faq");

            return;
        }
        // Sent only when edited: answers written as one text earlier never block saving something else.
        form.transform(({ faq, ...formData }) => {
            const text = formData.ai_intro.trim();
            const data = { ...formData, ai_intro: text, ai_intro_off: false };
            const sent = !isShop
                ? { name: data.name, phone: data.phone, country: data.country, currency: data.currency, timezone: data.timezone, address: data.address, city: data.city, ai_intro: data.ai_intro, ai_intro_off: data.ai_intro_off, website_url: data.website_url }
                : { ...data, website_url: data.website_url.trim() === (details.websiteUrl ?? "") ? undefined : data.website_url };

            return JSON.stringify(faq) === JSON.stringify(initialFaq) ? sent : { ...sent, faq };
        });
        form.put(route("settings.shop.update"), {
            preserveScroll: true,
            onSuccess: () => {
                setSaved(form.data);
                // What was filled in from the accounts is saved now: the draft is done with.
                if (isShop && autofill?.draft?.status === "ready") {
                    router.delete(route("settings.shop.autofill.dismiss"), { preserveScroll: true });
                }
            },
        });
    };

    const sectionOf = (field: string): SectionId => FIELD_SECTIONS[field] ?? "about";
    const sectionIds: SectionId[] = isShop ? ["about", "products", "delivery", "payments", "returns", "answers", "assistant", "data"] : ["about", "assistant", "data"];
    const { section, open, close } = useSections<SectionId>((hash) => {
        const id = hash.startsWith("field-") ? "about" : hash.startsWith("topic-") ? sectionOf(hash.slice(6)) : (ANCHOR_SECTIONS[hash] ?? (hash as SectionId));

        return sectionIds.includes(id) ? id : null;
    });
    const active: SectionId = section ?? "about";

    // A field to bring into view once its section is on screen.
    const [target, setTarget] = useState<{ id: string } | null>(null);
    useEffect(() => {
        if (target === null) {
            return;
        }

        // After Inertia has put the page's scroll in place.
        const timer = window.setTimeout(() => showField(target.id), 120);

        return () => window.clearTimeout(timer);
    }, [target]);

    /** Opens the section of a field, and the field itself when it is folded away. */
    const reveal = (field: string) => {
        setUnfolded((current) => [...current, field]);
        open(sectionOf(field), { preserveScroll: true });
        setTarget({ id: `topic-${field}` });
    };

    // A link to one place ("#field-phone", from What the AI knows) opens the page with that place in view.
    useEffect(() => {
        const hash = window.location.hash.slice(1);

        if (hash.startsWith("topic-")) {
            setUnfolded((current) => [...current, hash.slice(6)]);
        }

        if (hash.startsWith("field-") || hash.startsWith("topic-") || hash in ANCHOR_SECTIONS) {
            setTarget({ id: hash });
        }
    }, []);

    // The first field with a problem is brought into view, whichever section it is in.
    const formRef = useRef<HTMLFormElement>(null);
    const [failed, setFailed] = useState<object | null>(null);
    useEffect(() => {
        const field = Object.keys(form.errors)[0]?.split(".")[0];

        if (field === undefined) {
            return;
        }

        // A shop's website address is in the card above the sections.
        if (isShop && field === "website_url") {
            document.getElementById("autofill")?.scrollIntoView({ block: "center" });

            return;
        }

        open(sectionOf(field), { preserveScroll: true });
        setFailed(form.errors);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [form.errors]);
    useEffect(() => {
        if (failed === null) {
            return;
        }

        const timer = window.setTimeout(() => {
            const field = formRef.current?.querySelector<HTMLElement>('[aria-invalid="true"], [data-error]');
            field?.scrollIntoView({ block: "center" });
            field?.focus({ preventScroll: true });
        }, 120);

        return () => window.clearTimeout(timer);
    }, [failed]);

    /** An answer saved above is now one of the common questions: it joins the list here without touching other edits. */
    const addSaved = (faqItems: FaqItem[]) => {
        const added = faqItems[faqItems.length - 1];
        form.setData((data) => ({ ...data, faq: [...data.faq.filter((item) => item.question.trim() !== "" || item.answer.trim() !== ""), added] }));
        form.setDefaults("faq", faqItems);
        setSaved((current) => ({ ...current, faq: faqItems }));
    };

    const asked = form.data.faq.map((item) => item.question.trim().toLowerCase());
    const suggestions = SUGGESTED_QUESTIONS.map((question) => t(question)).filter((question) => !asked.includes(question.toLowerCase()));
    const suggest = (question: string) => {
        const rows = form.data.faq.filter((item) => item.question.trim() !== "" || item.answer.trim() !== "");
        form.setData("faq", [...rows, { question, answer: "" }]);
        requestAnimationFrame(() => document.getElementById(`faq-answer-${rows.length}`)?.focus());
    };

    const cityTimeLabel = form.data.country === "GE" ? t("Delivery time in Tbilisi") : t("Delivery time in the main city");

    // What the assistant knows from what is saved (not from what is still being typed).
    const filled = (...keys: FactKey[]) => keys.some((key) => Boolean(details.facts[key]));
    const topics: Topic[] = [
        { id: "about", label: t("About the shop"), known: filled("about") },
        { id: "opening_hours", label: t("Opening hours"), known: filled("opening_hours") },
        { id: "reply_hours", label: t("Reply times"), known: filled("reply_hours") },
        { id: "delivery_fee", label: t("Delivery price"), known: details.deliveryFee !== null || details.deliveryZones.length > 0 },
        { id: "delivery_time_city", label: t("Delivery time"), known: filled("delivery_time_city", "delivery_time_elsewhere") },
        { id: "delivery_abroad", label: t("Delivery abroad"), known: filled("delivery_abroad") },
        { id: "return_policy", label: t("Return conditions"), known: details.returnPolicy !== null },
        { id: "authenticity", label: t("Originality"), known: filled("authenticity") },
        { id: "warranty", label: t("Warranty"), known: filled("warranty") },
        { id: "size_guide", label: t("Sizes and fit"), known: filled("size_guide") },
        { id: "discounts_note", label: t("Discounts"), known: filled("discounts_note") },
        { id: "gift_wrapping", label: t("Gift wrapping"), known: filled("gift_wrapping") },
        { id: "preorders", label: t("Pre-orders"), known: filled("preorders") },
        { id: "wholesale", label: t("Wholesale"), known: filled("wholesale") },
        ...(isShop ? [{ id: "faq", label: t("Common questions"), known: details.faqItems.length > 0 }] : []),
    ];

    /** A counter appears only when the text is close to its limit, so nothing is cut without the owner seeing why. */
    const factProps = (key: FactKey) => ({
        value: form.data[key],
        maxLength: limits.facts[key],
        error: errors[key],
        hint: form.data[key].length >= limits.facts[key] * 0.8 ? `${form.data[key].length}/${limits.facts[key]}` : undefined,
    });
    const factArea = (key: FactKey, label: string, placeholder: string, rows = 2) => (
        <div id={`topic-${key}`}>
            <TextArea label={label} rows={rows} placeholder={placeholder} onChange={(e) => form.setData(key, e.target.value)} {...factProps(key)} />
        </div>
    );
    const factField = (key: FactKey, label: string, placeholder: string) => (
        <div id={`topic-${key}`}>
            <TextField label={label} placeholder={placeholder} onChange={(e) => form.setData(key, e.target.value)} {...factProps(key)} />
        </div>
    );

    /** Facts many shops never need: the filled ones as fields, the rest as one short row of buttons. */
    const optionalFacts = (facts: [key: FactKey, label: string, placeholder: string][]) => {
        const isShown = (key: FactKey) => unfolded.includes(key) || form.data[key] !== "" || saved[key] !== "" || Boolean(errors[key]);
        const folded = facts.filter(([key]) => !isShown(key));

        return (
            <>
                {facts.filter(([key]) => isShown(key)).map(([key, label, placeholder]) => (
                    <div key={key} id={`topic-${key}`}>
                        <TextArea
                            label={label}
                            rows={2}
                            placeholder={placeholder}
                            onChange={(e) => {
                                // Emptying a field must not fold it away while it is being written in.
                                setUnfolded((current) => (current.includes(key) ? current : [...current, key]));
                                form.setData(key, e.target.value);
                            }}
                            {...factProps(key)}
                        />
                    </div>
                ))}
                {folded.length > 0 && (
                    <div className="flex flex-wrap gap-2">
                        {folded.map(([key, label]) => (
                            <button
                                key={key}
                                type="button"
                                onClick={() => reveal(key)}
                                className="pressable flex min-h-9 items-center gap-1 rounded-full bg-surface-2 py-1.5 pr-3.5 pl-2.5 text-left text-footnote font-semibold text-fg-2 hover:text-fg"
                            >
                                <Plus className="size-3.5 shrink-0 text-accent" aria-hidden="true" />
                                {label}
                            </button>
                        ))}
                    </div>
                )}
            </>
        );
    };

    const discardEdits = () => {
        form.reset();
        form.clearErrors();
        setUnfolded([]);
        setNewSlot("");
    };

    const [deleteOpen, setDeleteOpen] = useState(false);

    // The list says what is set in each section, so a look is often enough. Saved values, not what is still being typed.
    const joined = (...parts: (string | null | undefined | false)[]) => parts.filter(Boolean).join(" · ") || t("Not filled in yet");
    const fee = details.deliveryFee === null ? null : symbolFirst() ? `${currencySymbol()}${details.deliveryFee}` : `${details.deliveryFee} ${currencySymbol()}`;
    const savedTypes = details.type === null ? details.detectedTypes : details.types;
    const knownTopics = topics.filter((topic) => topic.known).length;
    const content: Record<SectionId, { label: string; icon: LucideIcon; summary: string; count?: number }> = {
        about: { label: isClinic ? t("Clinic") : isResponder ? t("About the business") : t("About the shop"), icon: Store, summary: joined(details.name, details.city) },
        products: { label: t("Products and sizes"), icon: Shirt, summary: savedTypes.length > 0 ? savedTypes.map(typeLabel).join(" · ") : t("Any kind of goods") },
        delivery: { label: t("Delivery"), icon: Truck, summary: joined(fee, details.deliveryZones.length > 0 && t(":count special prices", { count: details.deliveryZones.length })) },
        payments: { label: t("Payment"), icon: CreditCard, summary: joined(...PAYMENT_CHOICES.filter((choice) => details.paymentMethods.includes(choice.value)).map((choice) => t(choice.label))) },
        returns: { label: t("Returns and trust"), icon: Undo2, summary: details.acceptsReturns ? t("Returns accepted") : t("No returns") },
        answers: { label: t("Common questions"), icon: CircleHelp, summary: questions.length > 0 ? t("Waiting for your answer") : details.faqItems.length > 0 ? t(":count answers", { count: details.faqItems.length }) : t("Not filled in yet"), count: questions.length },
        assistant: { label: t("AI assistant"), icon: Bot, summary: isShop ? t("Knows :known of :total topics", { known: knownTopics, total: topics.length }) : t("First message") },
        data: { label: isShop ? t("Summary and data") : t("Your data"), icon: Database, summary: isShop ? t("Morning summary, export, delete") : t("Export, delete") },
    };
    const editedFields = (Object.keys(form.data) as (keyof typeof form.data)[]).filter((key) => !(isShop && key === "website_url") && JSON.stringify(form.data[key]) !== JSON.stringify(saved[key]));
    const editedSections = new Set(editedFields.map((key) => sectionOf(key)));
    const sections: SectionItem<SectionId>[] = sectionIds.map((id) => ({ id, ...content[id], edited: editedSections.has(id) }));
    const detailsTitle = isClinic ? t("Clinic details") : isResponder ? t("Business details") : t("Shop details");
    const opened = sections.find((item) => item.id === section);
    /** On phones an area shows only once its section is opened from the list. */
    const panel = (id: SectionId) => cn(active !== id && "hidden", section === null && "max-lg:hidden");
    // What was read from the accounts fills fields in several sections, so on phones its notice shows above each of them.
    const draftShown = autofill?.draft?.status === "reading" || autofill?.draft?.status === "ready";

    return (
        <Page>
            <div className={cn("contents", opened && "max-lg:hidden")}>
                <PageHeader back={{ href: route("more"), label: t("More") }} title={detailsTitle} subtitle={isClinic ? t("The assistant gives patients this address and phone.") : isResponder ? t("The assistant gives customers this address and phone.") : t("Used on delivery lists and messages to buyers.")} />
            </div>
            {opened && (
                <div className="contents lg:hidden">
                    <PageHeader
                        back={{
                            href: route("settings.shop"),
                            label: detailsTitle,
                            onClick: (event) => {
                                event.preventDefault();
                                close();
                            },
                        }}
                        title={opened.label}
                    />
                </div>
            )}

            {/* The quickest way to fill the page, so it comes first. Always mounted: it puts the finished draft into the form. */}
            {autofill && (
                <div id="autofill" className={cn("mb-5 scroll-mt-20 lg:mb-6 lg:max-w-[59.5rem] xl:max-w-[63rem]", section !== null && !draftShown && !errors.website_url && "max-lg:hidden")}>
                    <AutofillCard
                        autofill={autofill}
                        reviews={!isShop}
                        data={form.data}
                        setData={form.setData}
                        limits={limits}
                        websiteError={errors.website_url}
                        formId={FORM_ID}
                        saving={form.processing}
                        unsaved={(["name", "phone", "country", "currency", "timezone", "address", "city", "ai_intro"] as const).some((key) => form.data[key] !== saved[key])}
                    />
                </div>
            )}

            <div className="flex flex-col gap-5 lg:grid lg:grid-cols-[14rem_minmax(0,44rem)] lg:items-start lg:gap-6 xl:grid-cols-[17rem_minmax(0,44rem)] xl:gap-8">
                <div className={cn("lg:sticky lg:top-6", section !== null && "max-lg:hidden")}>
                    <SectionList items={sections} active={active} onOpen={open} />
                </div>

                <div className={cn("@container flex min-w-0 flex-col gap-5", section === null && "max-lg:hidden")}>
                    {isShop && active === "assistant" && (
                        <div className={panel("assistant")}>
                            <KnowledgeCard topics={topics} onPick={reveal} />
                        </div>
                    )}

                    {isShop && questions.length > 0 && (
                        <div className={panel("answers")}>
                            <UnansweredQuestions questions={questions} onAnswered={addSaved} />
                        </div>
                    )}

                    <form ref={formRef} id={FORM_ID} onSubmit={submit} className={cn("flex flex-col gap-5", section === null && "max-lg:hidden", active === "data" && !isShop && "hidden")} noValidate>
                {active === "about" && (
                <>
                <Card title={isClinic ? t("Clinic") : isResponder ? t("About the business") : t("About the shop")}>
                    <div className="grid grid-cols-1 gap-4 @lg:grid-cols-2">
                        <TextField id="field-name" label={isClinic ? t("Clinic name") : isResponder ? t("Business name") : t("Shop name")} value={form.data.name} onChange={(e) => form.setData("name", e.target.value)} error={form.errors.name} />
                        <TextField
                            id="field-phone"
                            label={isClinic ? t("Clinic phone") : isResponder ? t("Business phone") : t("Shop phone")}
                            type="tel"
                            inputMode="tel"
                            {...phoneField}
                            value={form.data.phone}
                            onChange={(e) => form.setData("phone", e.target.value)}
                            error={form.errors.phone}
                        />
                        <TextField id="field-city" label={t("City")} autoComplete="address-level2" value={form.data.city} onChange={(e) => form.setData("city", e.target.value)} error={form.errors.city} />
                        <TextField
                            id="field-address"
                            label={isClinic ? t("Address") : isResponder ? t("Address") : t("Pickup address")}
                            autoComplete="street-address"
                            value={form.data.address}
                            onChange={(e) => form.setData("address", e.target.value)}
                            error={form.errors.address}
                        />
                    </div>
                    {isShop && (
                        <>
                            {factArea("about", t("What you sell, in your own words"), t("Women's clothing and accessories from Turkey and Italy."), 3)}
                            <div className="grid grid-cols-1 gap-4 @lg:grid-cols-2">
                                {factField("opening_hours", t("Opening hours"), t("Every day 11:00–20:00"))}
                                {factField("reply_hours", t("When your team replies"), t("10:00–22:00, within an hour"))}
                            </div>
                        </>
                    )}

                    {/* Set once at sign-up and rarely again: one line until it needs changing. */}
                    <div className="flex flex-col gap-4 border-t border-separator pt-4">
                        <div className="flex flex-wrap items-center gap-x-3 gap-y-1">
                            <span className="flex min-w-[12rem] flex-1 flex-col">
                                <span className="text-footnote font-medium text-fg-2">{t("Country, currency and time zone")}</span>
                                <span className="text-callout text-fg">{[country.name, form.data.currency, form.data.timezone.replace(/_/g, " ")].join(" · ")}</span>
                            </span>
                            <button type="button" onClick={() => setRegionOpen((open) => !open)} aria-expanded={showRegion} className="hit-area text-footnote font-semibold text-accent hover:underline">
                                {showRegion ? t("Done") : t("Change")}
                            </button>
                        </div>
                        {showRegion && (
                            <div className="enter-fade flex flex-col gap-4">
                    <div className="grid grid-cols-1 gap-4 @lg:grid-cols-2">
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
                        {form.errors.currency && <p data-error className="px-1 text-footnote text-danger">{form.errors.currency}</p>}
                    </div>
                            </div>
                        )}
                    </div>
                </Card>
                {!isShop && (
                    <Card id="website" title={t("Your website")} description={isClinic ? t("The assistant may point patients to this address when it helps. The profile import also reads a few of its pages.") : t("The assistant may point customers to this address when it helps. The profile import also reads a few of its pages.")}>
                        <TextField
                            id="field-website"
                            label={t("Website address")}
                            type="url"
                            inputMode="url"
                            placeholder="https://"
                            maxLength={255}
                            value={form.data.website_url}
                            onChange={(e) => form.setData("website_url", e.target.value)}
                            error={errors.website_url}
                        />
                    </Card>
                )}
                </>
                )}

                {active === "products" && isShop && (
                <>
                <Card title={t("What do you sell?")} description={t("Worked out from your products, so products, orders and replies use the right words.")}>
                    {/* The result in one line. Picking by hand is tucked away: most shops never need it. */}
                    <div className="glass-well flex flex-wrap items-center gap-x-3 gap-y-2 rounded-xl px-4 py-3.5">
                        <span className="flex size-9 shrink-0 items-center justify-center rounded-lg bg-surface text-accent shadow-card">
                            {automatic ? <Sparkles className="size-4.5" aria-hidden="true" /> : <EffectiveIcon className="size-4.5" aria-hidden="true" />}
                        </span>
                        <span className="flex min-w-[10rem] flex-1 flex-col">
                            <span className="text-callout font-semibold text-fg">{effectiveTypes.length > 1 ? effectiveTypes.map(typeLabel).join(" · ") : effectiveType === "other" && automatic ? t("Any kind of goods") : typeLabel(effectiveType)}</span>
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
                            <p className="px-1 text-footnote text-fg-3">{t("Tick everything you sell, for example clothes and shoes.")}</p>
                            <div role="group" aria-label={t("What do you sell?")} className="grid grid-cols-1 gap-2.5 @sm:grid-cols-2 @2xl:grid-cols-3">
                                <TypeTile
                                    icon={Sparkles}
                                    label={t("Automatic")}
                                    detail={details.detectedTypes.length > 0 ? details.detectedTypes.map(typeLabel).join(" · ") : t("Any kind of goods")}
                                    selected={automatic}
                                    onSelect={() => form.setData((data) => ({ ...data, type: "auto", types: [] }))}
                                />
                                {SHOP_TYPES.map((type) => (
                                    <TypeTile
                                        key={type.value}
                                        icon={TYPE_ICONS[type.value]}
                                        label={t(type.label)}
                                        selected={form.data.types.includes(type.value)}
                                        onSelect={() => toggleType(type.value)}
                                    />
                                ))}
                            </div>
                            {form.errors.type && <p data-error className="px-1 text-footnote text-danger">{form.errors.type}</p>}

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

                <Card id="sizing" title={t("Sizing")}>
                    {factArea("size_guide", t("Size guide and how items fit"), t("S fits 36, M fits 38. Dresses run small: take one size up."), 5)}
                </Card>

                <Card id="extras" title={t("Extras")} description={t("Only what applies to you. The AI assistant answers buyers with it.")}>
                    {optionalFacts([
                        ["discounts_note", t("Discounts and bargaining"), t("Prices are fixed. Sales are announced on our page.")],
                        ["gift_wrapping", t("Gift wrapping"), t("Yes, free. Just ask when ordering.")],
                        ["preorders", t("Pre-orders and custom orders"), t("We order sold-out sizes in 2–3 weeks, half paid in advance.")],
                        ["wholesale", t("Wholesale"), t("From 10 pieces, ask our team for the price.")],
                    ])}
                </Card>
                </>
                )}

                {active === "delivery" && isShop && (
                <>
                <Card title={t("Delivery")} description={t("Buyers see these prices on your website, and the AI assistant uses them in chats.")}>
                    <div id="topic-delivery_fee">
                        <TextField
                            label={t("Usual delivery price")}
                            inputMode="decimal"
                            className="sm:max-w-sm"
                            value={form.data.delivery_fee}
                            onChange={(e) => form.setData("delivery_fee", e.target.value)}
                            error={form.errors.delivery_fee}
                            {...moneyAdornment}
                            placeholder="6"
                            hint={t("Filled in on new orders. You can change it per order.")}
                        />
                    </div>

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
                                {errors.delivery_slots && <p data-error className="px-1 text-footnote text-danger">{errors.delivery_slots}</p>}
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

                    <div className="flex flex-col gap-4 border-t border-separator pt-4">
                        <div className="grid grid-cols-1 gap-4 @lg:grid-cols-2">
                            {factField("delivery_time_city", cityTimeLabel, t("The next day"))}
                            {factField("delivery_time_elsewhere", t("Delivery time elsewhere"), t("2–3 working days"))}
                        </div>
                        {optionalFacts([["delivery_abroad", t("Delivery abroad"), t("No. Or the countries you send to and what it costs.")]])}
                    </div>
                </Card>
                </>
                )}

                {active === "payments" && isShop && (
                <>
                <Card title={t("Payment")}>
                    <div className="grid grid-cols-1 gap-4 @lg:grid-cols-2">
                        <fieldset className="flex flex-col gap-2.5 @lg:col-span-2">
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
                                                "pressable flex min-h-12 items-center justify-center gap-1.5 rounded-lg px-3 py-2 text-center text-footnote font-semibold ring-1 transition-colors duration-150 ring-inset",
                                                selected ? "bg-fg text-canvas ring-transparent" : "text-fg-2 ring-separator hover:bg-fg/4.5 hover:text-fg",
                                            )}
                                        >
                                            {selected && <Check className="size-4 shrink-0" aria-hidden="true" />}
                                            {t(choice.label)}
                                        </button>
                                    );
                                })}
                            </div>
                            {form.errors.payment_methods && <p data-error className="text-footnote text-danger">{form.errors.payment_methods}</p>}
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
                                className="@lg:col-span-2"
                            />
                        )}
                        <TextArea
                            label={t("Bank details for buyers")}
                            rows={3}
                            value={form.data.payment_details}
                            onChange={(e) => form.setData("payment_details", e.target.value)}
                            error={form.errors.payment_details}
                            placeholder={t("TBC: GE00TB0000000000000000\nBank of Georgia: GE00BG0000000000000000")}
                            className="@lg:col-span-2"
                        />
                    </div>
                </Card>
                </>
                )}

                {active === "returns" && isShop && (
                <>
                <Card title={t("Returns and trust")} description={t("The AI assistant tells buyers exactly this when they ask.")}>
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
                    <div id="topic-return_policy">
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
                    </div>
                    <p className="-mt-2 px-1 text-footnote text-fg-3">{t("Optional. The assistant uses only what you write here and never promises more.")}</p>
                    <div className="flex flex-col gap-4 border-t border-separator pt-4">
                        {optionalFacts([
                            ["authenticity", t("Are your items original?"), t("Yes, all original, bought from official suppliers.")],
                            ["warranty", t("Warranty"), t("Six months on the zipper and seams.")],
                        ])}
                    </div>
                </Card>
                </>
                )}

                {active === "answers" && isShop && (
                <>
                <div id="topic-faq">
                <Card
                    title={isClinic ? t("Questions patients often ask") : isResponder ? t("Questions customers often ask") : t("Common questions")}
                    description={isClinic || isResponder ? t("The AI assistant answers from it.") : t("Shown on your website, and the AI assistant answers from it.")}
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
                                        placeholder={isClinic ? t("Do you see children?") : isResponder ? t("Do you work on weekends?") : t("How long does delivery take?")}
                                    />
                                    <TextArea
                                        id={`faq-answer-${index}`}
                                        label={t("Answer")}
                                        rows={3}
                                        value={item.answer}
                                        maxLength={1000}
                                        onChange={(e) => change({ answer: e.target.value })}
                                        error={errors[`faq.${index}.answer`]}
                                        placeholder={isClinic ? t("Yes, from the age of 4, with a parent.") : isResponder ? t("Yes, Saturday 10:00–16:00.") : t("In Tbilisi the next day, elsewhere in 2–3 days.")}
                                    />
                                </li>
                            );
                        })}
                    </ol>
                    {form.data.faq.length < limits.faqItems && (
                        <button
                            type="button"
                            onClick={() => form.setData("faq", [...form.data.faq, { question: "", answer: "" }])}
                            className="pressable flex h-10 w-fit items-center gap-1.5 rounded-lg px-2 text-callout font-medium text-accent hover:bg-surface-2"
                        >
                            <Plus className="size-4" />
                            {t("Add a question")}
                        </button>
                    )}
                    {isShop && suggestions.length > 0 && form.data.faq.length < limits.faqItems && (
                        <div className="flex flex-col gap-2">
                            <span className="px-1 text-footnote font-medium text-fg-2">{t("Often asked")}</span>
                            <div className="flex flex-wrap gap-2">
                                {suggestions.map((question) => (
                                    <button
                                        key={question}
                                        type="button"
                                        onClick={() => suggest(question)}
                                        className="pressable flex min-h-9 items-center gap-1 rounded-full bg-surface-2 py-1.5 pr-3.5 pl-2.5 text-left text-footnote font-semibold text-fg-2 hover:text-fg"
                                    >
                                        <Plus className="size-3.5 shrink-0 text-accent" aria-hidden="true" />
                                        {question}
                                    </button>
                                ))}
                            </div>
                        </div>
                    )}
                    {isShop && (
                        <p className={cn("px-1 text-right text-caption tabular-nums", faqChars > limits.faqChars ? "text-danger" : "text-fg-3")}>
                            {faqChars}/{limits.faqChars}
                        </p>
                    )}
                    {faqTooLong && (
                        <p role="alert" className="px-1 text-footnote text-danger">
                            {t("All questions and answers together can be up to :count characters. Shorten some answers before saving.", { count: limits.faqChars })}
                        </p>
                    )}
                    {errors.faq && <p data-error className="px-1 text-footnote text-danger">{errors.faq}</p>}
                </Card>
                </div>
                </>
                )}

                {active === "assistant" && (
                <>
                <Card id="first-message" title={isClinic ? t("First message to patients") : t("First message to buyers")} description={t("What the assistant says the first time it answers someone")}>
                    {details.fixedIntro !== null ? (
                        <>
                            <p className="w-fit max-w-full rounded-2xl rounded-bl-md bg-accent-soft px-4 py-3 text-callout wrap-anywhere whitespace-pre-line text-fg">{details.fixedIntro}</p>
                            <p className="px-1 text-footnote text-pretty text-fg-3">
                                {t("Every new patient gets this message first, before the AI reads anything. It asks for their consent, so it is the same for all clinics and cannot be changed.")}
                            </p>
                        </>
                    ) : (
                        <>
                    <TextArea
                        label={t("Your message")}
                        rows={3}
                        value={form.data.ai_intro}
                        onChange={(e) => form.setData("ai_intro", e.target.value)}
                        maxLength={600}
                        error={errors.ai_intro}
                        hint={form.data.ai_intro.trim() === "" ? t("Leave it empty and the assistant starts with one short line, “This is the autoresponder of …”, then answers.") : t("If your text does not say how to reach a person, a short line about writing “operator” is added.")}
                    />
                    <div className="flex">
                        <span className="ml-auto text-caption text-fg-3 tabular-nums">{form.data.ai_intro.length}/600</span>
                    </div>
                        </>
                    )}
                </Card>

                {isShop && (
                <Card id="anything-else" title={t("Anything else")}>
                    {factArea("extra_info", t("Anything else the assistant should know"), t("For example: we are closed on public holidays."), 5)}
                </Card>
                )}
                </>
                )}

                {active === "data" && isShop && (
                <>
                <MorningSummaryCard
                    rows={summaryRows}
                    enabled={form.data.morning_summary}
                    onEnabledChange={(enabled) => form.setData("morning_summary", enabled)}
                    hour={form.data.morning_summary_hour}
                    onHourChange={(hour) => form.setData("morning_summary_hour", hour)}
                    topics={form.data.morning_summary_topics}
                    onTopicsChange={(topics) => form.setData("morning_summary_topics", topics)}
                    error={errors.morning_summary_topics}
                />
                </>
                )}
                    </form>

            {/* The shop's data: a full copy any time, and deleting everything for good. */}
            <Group
                title={isClinic ? t("Your clinic's data") : isResponder ? t("Your business's data") : t("Your shop's data")}
                footer={
                    isResponder
                        ? t("The export is one file with your AI knowledge and chats. Deleting the business removes all of it at once, with photos and videos, and cannot be undone.")
                        : isClinic
                        ? t("The export is one file with your services, AI knowledge and chats. Deleting the clinic removes all of it at once, with photos and videos, and cannot be undone.")
                        : t("The export is one file with your products, orders, customers, chats and finances. Deleting the shop removes all of it at once, with photos and videos, and cannot be undone.")
                }
                className={panel("data")}
            >
                <Row
                    icon={<Download />}
                    iconTint="bg-[#30b0c7]"
                    label={isClinic ? t("Export the clinic's data") : isResponder ? t("Export the business's data") : t("Export the shop's data")}
                    detail={t("Download everything as a file")}
                    onClick={() => window.location.assign(route("settings.shop.export"))}
                />
                <Row icon={<Trash2 />} iconTint="bg-danger" label={isClinic ? t("Delete the clinic") : isResponder ? t("Delete the business") : t("Delete the shop")} onClick={() => setDeleteOpen(true)} danger />
            </Group>
                </div>
            </div>

            {/* Edits in every section are saved together, from wherever the owner is. */}
            {form.isDirty && (
                <div data-save-bar className="enter-fade sticky bottom-[calc(var(--tabbar-height)+max(0.75rem,var(--safe-bottom))+0.75rem)] z-20 mt-5 flex items-center gap-2 rounded-xl bg-surface p-2.5 pl-4 shadow-raised ring-1 ring-line lg:bottom-5 lg:ml-[15.5rem] xl:ml-[19rem] lg:max-w-[44rem]">
                    <span className="min-w-0 flex-1 text-footnote font-medium text-pretty text-fg-2">{t("Unsaved changes")}</span>
                    {!draftShown && (
                        <Button variant="ghost" size="sm" onClick={discardEdits} disabled={form.processing}>
                            {t("Discard")}
                        </Button>
                    )}
                    <Button type="submit" form={FORM_ID} size="sm" loading={form.processing} className="min-w-24">
                        {t("Save")}
                    </Button>
                </div>
            )}

            <ConfirmDeletionSheet
                open={deleteOpen}
                onOpenChange={setDeleteOpen}
                title={isClinic ? t("Delete the clinic?") : isResponder ? t("Delete the business?") : t("Delete the shop?")}
                description={
                    isResponder
                        ? t("AI knowledge, chats with their photos and videos, the team and connected accounts are deleted at once. It cannot be undone. Export the data first if you want a copy. Enter your password to confirm.")
                        : isClinic
                        ? t("Services, AI knowledge, chats with their photos and videos, the team and connected accounts are deleted at once. It cannot be undone. Export the data first if you want a copy. Enter your password to confirm.")
                        : t("Products, orders, customers, chats with their photos and videos, finances, the team and connected accounts are deleted at once. It cannot be undone. Export the data first if you want a copy. Enter your password to confirm.")
                }
                action={route("settings.shop.destroy")}
                confirmLabel={isClinic ? t("Delete the clinic") : isResponder ? t("Delete the business") : t("Delete the shop")}
            />
        </Page>
    );
}

/** One choice in the "what do you sell" grid. */
function TypeTile({ icon: Icon, label, detail, selected, onSelect }: { icon: LucideIcon; label: string; detail?: string; selected: boolean; onSelect: () => void }) {
    return (
        <button
            type="button"
            role="checkbox"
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
