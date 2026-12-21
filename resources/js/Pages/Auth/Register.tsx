import { Head, Link, useForm } from "@inertiajs/react";
import { ArrowRight, Bot, Check, ShoppingBag, Stethoscope, type LucideIcon } from "lucide-react";
import { useMemo, type FormEvent } from "react";
import { TermsConsent } from "@/Components/legal/TermsConsent";
import { Button } from "@/Components/ui/Button";
import { MenuSelect } from "@/Components/ui/MenuSelect";
import { SegmentedControl } from "@/Components/ui/SegmentedControl";
import { AuthField, AuthPasswordField } from "@/Components/ui/AuthField";
import { AuthHeading } from "@/Layouts/AuthLayout";
import { cn } from "@/lib/cn";
import { useT } from "@/lib/i18n";
import { formatCount } from "@/lib/count";
import type { BusinessType, CurrencyCode } from "@/types/global";

export interface CountryOption {
    code: string;
    name: string;
    callingCode: string;
    currency: CurrencyCode;
    currencies: CurrencyCode[];
}

const CURRENCY_NAMES: Record<CurrencyCode, string> = { GEL: "Georgian lari", USD: "US dollar", EUR: "Euro" };

/** The free trial every new shop gets. */
interface Props {
    trial: { plan: string; clinicPlan: string; responderPlan: string; days: number; aiReplies: number };
    /** Georgia first, then by name. */
    countries: CountryOption[];
    /** Preselected by ?type=clinic or ?type=responder. */
    businessType: BusinessType;
    /** The kinds this server offers at sign-up (clinics only outside production). */
    signupTypes: BusinessType[];
}

/** The kinds of business the owner picks from, in the order they are listed. Which of them are shown comes from the server (`signupTypes`). */
const KINDS: { value: BusinessType; icon: LucideIcon; title: string; description: string; points: string[] }[] = [
    {
        value: "shop",
        icon: ShoppingBag,
        title: "Online shop",
        description: "Sell from your chats.",
        points: [
            "Products, stock and orders",
            "AI answers buyers and takes orders in chats",
            "Customers, finances and sales",
            "Posts and your own website",
        ],
    },
    {
        value: "clinic",
        icon: Stethoscope,
        title: "Clinic",
        description: "Book patients from your chats.",
        points: [
            "Services, doctors and their calendars",
            "AI books, moves and cancels appointments in chats",
            "A booking page for your patients",
            "Every doctor signs in to their own calendar",
        ],
    },
    {
        value: "responder",
        icon: Bot,
        title: "AI responder",
        description: "Answer customers' questions.",
        points: [
            "AI answers about your services, prices and info",
            "Fills in your details from Instagram, Facebook and your website",
            "Posts to Instagram and Facebook with insights",
            "No orders or stock: a person takes over when needed",
        ],
    },
];

export default function Register({ trial, countries, businessType, signupTypes }: Props) {
    const t = useT();
    const form = useForm({
        business_type: businessType,
        name: "",
        shop_name: "",
        country: "GE",
        currency: "GEL" as CurrencyCode,
        email: "",
        phone: "",
        password: "",
        password_confirmation: "",
        terms: false,
    });

    const country = useMemo(() => countries.find((option) => option.code === form.data.country) ?? countries[0], [countries, form.data.country]);
    const isGeorgia = country.code === "GE";
    const isClinic = form.data.business_type === "clinic";
    const isResponder = form.data.business_type === "responder";
    const trialPlans: Record<BusinessType, string> = { shop: trial.plan, clinic: trial.clinicPlan, responder: trial.responderPlan };

    const phoneExample = isGeorgia ? "555 12 34 56" : "";

    /** Georgia sells in lari; elsewhere the owner picks dollars or euros, starting from the country's usual one. */
    const chooseCountry = (code: string) => {
        const next = countries.find((option) => option.code === code);

        if (next) {
            form.setData((data) => ({ ...data, country: code, currency: next.currency }));
        }
    };

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post(route("register"), {
            onFinish: () => form.reset("password", "password_confirmation"),
        });
    };

    return (
        <>
            <Head title={isClinic ? t("Create your clinic") : isResponder ? t("Create your AI responder") : t("Create a shop")} />
            <AuthHeading
                title={isClinic ? t("Create your clinic") : isResponder ? t("Create your AI responder") : t("Create your shop")}
                subtitle={t(
                    "Try :plan free for :days days, with :replies AI replies. No card needed.",
                    { plan: trialPlans[form.data.business_type], days: trial.days, replies: formatCount(trial.aiReplies) },
                )}
            />

            <form onSubmit={submit} className="flex flex-col gap-4" noValidate>
                <div className="flex flex-col gap-1.5">
                    <span className="px-1 text-footnote font-medium text-fg-2">{t("What do you run?")}</span>
                    <div role="radiogroup" aria-label={t("What do you run?")} className="grid gap-3">
                        {KINDS.filter((kind) => signupTypes.includes(kind.value)).map((kind) => {
                            const selected = form.data.business_type === kind.value;

                            return (
                                <label
                                    key={kind.value}
                                    className={cn(
                                        "relative flex cursor-pointer flex-col gap-3 rounded-2xl border p-4 transition-[background-color,border-color,box-shadow] duration-150 has-focus-visible:ring-2 has-focus-visible:ring-accent",
                                        selected ? "border-accent bg-accent-soft shadow-sm" : "border-separator bg-surface hover:bg-surface-2",
                                    )}
                                >
                                    <input
                                        type="radio"
                                        name="business_type"
                                        value={kind.value}
                                        checked={selected}
                                        onChange={() => form.setData("business_type", kind.value)}
                                        className="sr-only"
                                    />
                                    <span className="flex items-center gap-3">
                                        <span className={cn("flex size-10 shrink-0 items-center justify-center rounded-xl", selected ? "bg-accent text-accent-fg" : "bg-surface-2 text-fg-2")}>
                                            <kind.icon className="size-5" aria-hidden="true" />
                                        </span>
                                        <span className="flex min-w-0 flex-1 flex-col">
                                            <span className="text-callout font-semibold text-fg">{t(kind.title)}</span>
                                            <span className="text-footnote text-fg-2">{t(kind.description)}</span>
                                        </span>
                                        <span className={cn("flex size-6 shrink-0 items-center justify-center rounded-full border transition-[background-color,border-color] duration-150", selected ? "border-accent bg-accent text-accent-fg" : "border-separator text-transparent")}>
                                            <Check className="size-3.5" aria-hidden="true" />
                                        </span>
                                    </span>
                                    <ul className="flex flex-col gap-1.5">
                                        {kind.points.map((point) => (
                                            <li key={point} className="flex items-start gap-2 text-footnote text-pretty text-fg-2">
                                                <span className={cn("mt-1.5 size-1.5 shrink-0 rounded-full", selected ? "bg-accent" : "bg-fg-3")} aria-hidden="true" />
                                                {t(point)}
                                            </li>
                                        ))}
                                    </ul>
                                    <span className="text-footnote font-medium text-fg-3">{t("Free trial: :plan", { plan: trialPlans[kind.value] })}</span>
                                </label>
                            );
                        })}
                    </div>
                </div>
                <AuthField
                    label={isClinic ? t("Clinic name") : isResponder ? t("Business name") : t("Shop name")}
                    name="shop_name"
                    autoComplete="organization"
                    placeholder={isClinic ? t("e.g. Smile Clinic") : isResponder ? t("e.g. Nino Beauty Studio") : t("e.g. Nino Boutique")}
                    value={form.data.shop_name}
                    onChange={(e) => form.setData("shop_name", e.target.value)}
                    error={form.errors.shop_name}
                    autoFocus
                    data-autofocus=""
                />
                <MenuSelect
                    label={isClinic ? t("Where is your clinic?") : isResponder ? t("Where is your business?") : t("Where is your shop?")}
                    value={form.data.country}
                    onChange={chooseCountry}
                    groups={[{ options: countries.map((option) => ({ value: option.code, label: option.name })) }]}
                />
                {form.errors.country && (
                    <p role="alert" className="-mt-2 px-1 text-footnote text-danger">
                        {form.errors.country}
                    </p>
                )}
                {!isGeorgia && country.currencies.length > 1 && (
                    <div className="flex flex-col gap-1.5">
                        <span className="px-1 text-footnote font-medium text-fg-2">{t("Currency")}</span>
                        <SegmentedControl<CurrencyCode>
                            label={t("Currency")}
                            value={form.data.currency}
                            onChange={(currency) => form.setData("currency", currency)}
                            options={country.currencies.map((currency) => ({ value: currency, label: `${currency} · ${t(CURRENCY_NAMES[currency])}` }))}
                        />
                        <p className="px-1 text-footnote text-fg-3">{t("Your prices and your plan are in this currency. You can change it later in settings.")}</p>
                    </div>
                )}
                <AuthField
                    label={t("Your name")}
                    name="name"
                    autoComplete="name"
                    value={form.data.name}
                    onChange={(e) => form.setData("name", e.target.value)}
                    error={form.errors.name}
                />
                <AuthField
                    label={t("Email")}
                    name="email"
                    type="email"
                    inputMode="email"
                    autoComplete="email"
                    autoCapitalize="none"
                    hint={t("We send login codes here.")}
                    value={form.data.email}
                    onChange={(e) => form.setData("email", e.target.value)}
                    error={form.errors.email}
                />
                <AuthField
                    label={t("Mobile phone (optional)")}
                    name="phone"
                    type="tel"
                    inputMode="tel"
                    autoComplete="tel-national"
                    prefix={`+${country.callingCode}`}
                    placeholder={phoneExample}
                    value={form.data.phone}
                    onChange={(e) => form.setData("phone", e.target.value)}
                    error={form.errors.phone}
                />
                <AuthPasswordField
                    label={t("Password")}
                    name="password"
                    autoComplete="new-password"
                    hint={t("At least 8 characters. Avoid common passwords.")}
                    value={form.data.password}
                    onChange={(e) => form.setData("password", e.target.value)}
                    error={form.errors.password}
                />
                <AuthPasswordField
                    label={t("Repeat password")}
                    name="password_confirmation"
                    autoComplete="new-password"
                    value={form.data.password_confirmation}
                    onChange={(e) =>
                        form.setData("password_confirmation", e.target.value)
                    }
                    error={form.errors.password_confirmation}
                />

                <TermsConsent checked={form.data.terms} onChange={(checked) => form.setData("terms", checked)} error={form.errors.terms} />

                <Button
                    type="submit"
                    fullWidth
                    loading={form.processing}
                    className="mt-2"
                >
                    <span className="group inline-flex items-center gap-2">
                        {isClinic ? t("Create clinic") : isResponder ? t("Create AI responder") : t("Create shop")}
                        <ArrowRight className="size-[1.125rem] transition-transform duration-200 ease-out group-hover:translate-x-0.5" aria-hidden="true" />
                    </span>
                </Button>
            </form>

            <p className="mt-8 text-center text-callout text-fg-2">
                {t("Already have an account?")}{" "}
                <Link prefetch
                    href={route("login")}
                    className="font-semibold text-accent hover:underline"
                >
                    {t("Log in")}
                </Link>
            </p>
        </>
    );
}
