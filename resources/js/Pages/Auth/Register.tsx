import { Head, Link, useForm } from "@inertiajs/react";
import { ArrowRight, Bot, CalendarClock, Check, ShoppingBag, Stethoscope, type LucideIcon } from "lucide-react";
import { useMemo, useState, type FormEvent } from "react";
import { TurnstileWidget } from "@/Components/book/TurnstileWidget";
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
    trial: { plan: string; clinicPlan: string; appointmentsPlan: string; responderPlan: string; days: number; aiReplies: number };
    /** Georgia first, then by name. */
    countries: CountryOption[];
    /** Preselected by ?type=clinic or ?type=responder. */
    businessType: BusinessType;
    /** The kinds this server offers at sign-up (clinics only outside production). */
    signupTypes: BusinessType[];
    /** What an appointments business can be: the picker shown when that choice is made. */
    appointmentKinds?: { value: string; label: string }[];
    /** The Cloudflare Turnstile key; null while the captcha is off. */
    turnstile: { siteKey: string | null };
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
        value: "appointments",
        icon: CalendarClock,
        title: "Appointments",
        description: "Barbershop, salon, studio, trainer...",
        points: [
            "Services, specialists and their calendars",
            "AI books, moves and cancels appointments in chats",
            "A booking page for your clients",
            "Every specialist can sign in to their own calendar",
        ],
    },
    {
        value: "responder",
        icon: Bot,
        title: "AI responder",
        description: "Only answers questions. No booking or orders.",
        points: [
            "AI answers about your services, prices and info",
            "Fills in your details from Instagram, Facebook and your website",
            "Posts to Instagram and Facebook with insights",
            "No orders or stock: a person takes over when needed",
        ],
    },
];

export default function Register({ trial, countries, businessType, signupTypes, appointmentKinds = [], turnstile }: Props) {
    const t = useT();
    const [captchaToken, setCaptchaToken] = useState<string | null>(null);
    const [captchaReset, setCaptchaReset] = useState(0);
    const captchaPending = turnstile.siteKey !== null && captchaToken === null;
    const form = useForm({
        business_type: businessType,
        appointment_kind: "",
        name: "",
        shop_name: "",
        country: "GE",
        currency: "GEL" as CurrencyCode,
        email: "",
        phone: "",
        password: "",
        password_confirmation: "",
        terms: false,
        cf_turnstile_response: "",
    });

    const country = useMemo(() => countries.find((option) => option.code === form.data.country) ?? countries[0], [countries, form.data.country]);
    const isGeorgia = country.code === "GE";
    const isClinic = form.data.business_type === "clinic";
    const isAppointments = form.data.business_type === "appointments";
    const isResponder = form.data.business_type === "responder";
    const trialPlans: Record<BusinessType, string> = { shop: trial.plan, clinic: trial.clinicPlan, appointments: trial.appointmentsPlan, responder: trial.responderPlan };

    const offered = KINDS.filter((kind) => signupTypes.includes(kind.value));
    const chosen = offered.find((kind) => kind.value === form.data.business_type);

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
        form.transform((data) => ({ ...data, appointment_kind: data.business_type === "appointments" ? data.appointment_kind : "", cf_turnstile_response: captchaToken ?? "" }));
        form.post(route("register"), {
            onFinish: () => {
                form.reset("password", "password_confirmation");
                setCaptchaReset((current) => current + 1);
            },
        });
    };

    return (
        <>
            <Head title={isClinic ? t("Create your clinic") : isAppointments ? t("Create your business") : isResponder ? t("Create your AI responder") : t("Create a shop")} />
            <AuthHeading
                title={isClinic ? t("Create your clinic") : isAppointments ? t("Create your business") : isResponder ? t("Create your AI responder") : t("Create your shop")}
                subtitle={t(
                    "Try :plan free for :days days, with :replies AI replies. No card needed.",
                    { plan: trialPlans[form.data.business_type], days: trial.days, replies: formatCount(trial.aiReplies) },
                )}
            />

            <form onSubmit={submit} className="flex flex-col gap-4" noValidate>
                <div className="flex flex-col gap-1.5">
                    <span className="px-1 text-footnote font-medium text-fg-2">{t("What do you run?")}</span>
                    <div role="radiogroup" aria-label={t("What do you run?")} className="grid grid-cols-2 gap-2">
                        {offered.map((kind) => {
                            const selected = form.data.business_type === kind.value;

                            return (
                                <label
                                    key={kind.value}
                                    className={cn(
                                        "relative flex cursor-pointer flex-col gap-2 rounded-xl border p-3 transition-[background-color,border-color] duration-150 has-focus-visible:ring-2 has-focus-visible:ring-accent",
                                        selected ? "border-accent bg-accent-soft" : "border-separator bg-surface hover:bg-surface-2",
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
                                    <span className="flex items-start justify-between gap-2">
                                        <span className={cn("flex size-9 shrink-0 items-center justify-center rounded-lg", selected ? "bg-accent text-accent-fg" : "bg-surface-2 text-fg-2")}>
                                            <kind.icon className="size-[1.125rem]" aria-hidden="true" />
                                        </span>
                                        <span className={cn("flex size-5 shrink-0 items-center justify-center rounded-full border transition-[background-color,border-color] duration-150", selected ? "border-accent bg-accent text-accent-fg" : "border-separator text-transparent")}>
                                            <Check className="size-3" aria-hidden="true" />
                                        </span>
                                    </span>
                                    <span className="flex min-w-0 flex-col">
                                        <span className="text-callout font-semibold text-fg">{t(kind.title)}</span>
                                        <span className="text-footnote text-fg-2">{t(kind.description)}</span>
                                    </span>
                                </label>
                            );
                        })}
                    </div>
                    {chosen && (
                        <div aria-live="polite" className="flex flex-col gap-2 rounded-xl bg-surface-2 p-3">
                            <ul className="flex flex-col gap-1.5">
                                {chosen.points.map((point) => (
                                    <li key={point} className="flex items-start gap-2 text-footnote text-pretty text-fg-2">
                                        <Check className="mt-0.5 size-3.5 shrink-0 text-accent" aria-hidden="true" />
                                        {t(point)}
                                    </li>
                                ))}
                            </ul>
                            <span className="text-footnote font-medium text-fg-3">{t("Free trial: :plan", { plan: trialPlans[chosen.value] })}</span>
                        </div>
                    )}
                </div>
                {isAppointments && appointmentKinds.length > 0 && (
                    <MenuSelect
                        label={t("What kind of business is it?")}
                        value={form.data.appointment_kind}
                        onChange={(value) => form.setData("appointment_kind", value)}
                        groups={[{ options: appointmentKinds }]}
                        placeholder={t("Choose what you do")}
                    />
                )}
                {isAppointments && form.errors.appointment_kind && (
                    <p role="alert" className="-mt-2 px-1 text-footnote text-danger">
                        {form.errors.appointment_kind}
                    </p>
                )}
                <AuthField
                    label={isClinic ? t("Clinic name") : isAppointments ? t("Business name") : isResponder ? t("Business name") : t("Shop name")}
                    name="shop_name"
                    autoComplete="organization"
                    placeholder={isClinic ? t("e.g. Smile Clinic") : isAppointments ? t("e.g. Nino Beauty Studio") : isResponder ? t("e.g. Nino Beauty Studio") : t("e.g. Nino Boutique")}
                    value={form.data.shop_name}
                    onChange={(e) => form.setData("shop_name", e.target.value)}
                    error={form.errors.shop_name}
                    autoFocus
                    data-autofocus=""
                />
                <MenuSelect
                    label={isClinic ? t("Where is your clinic?") : isAppointments ? t("Where is your business?") : isResponder ? t("Where is your business?") : t("Where is your shop?")}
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

                {turnstile.siteKey !== null && (
                    <>
                        <TurnstileWidget siteKey={turnstile.siteKey} onToken={setCaptchaToken} resetKey={captchaReset} />
                        {(form.errors as Record<string, string | undefined>).captcha && (
                            <p role="alert" className="px-1 text-footnote text-danger">
                                {(form.errors as Record<string, string | undefined>).captcha}
                            </p>
                        )}
                    </>
                )}

                <Button
                    type="submit"
                    fullWidth
                    loading={form.processing}
                    disabled={captchaPending}
                    className="mt-2"
                >
                    <span className="group inline-flex items-center gap-2">
                        {isClinic ? t("Create clinic") : isAppointments ? t("Create business") : isResponder ? t("Create AI responder") : t("Create shop")}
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
