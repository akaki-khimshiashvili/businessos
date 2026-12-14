import { Head, Link, useForm } from "@inertiajs/react";
import { useEffect, useMemo, type FormEvent } from "react";
import { TermsConsent } from "@/Components/legal/TermsConsent";
import { Button } from "@/Components/ui/Button";
import { MenuSelect } from "@/Components/ui/MenuSelect";
import { SegmentedControl } from "@/Components/ui/SegmentedControl";
import { PasswordField, TextField } from "@/Components/ui/TextField";
import { AuthHeading } from "@/Layouts/AuthLayout";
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
    trial: { plan: string; clinicPlan: string; days: number; aiReplies: number };
    /** Georgia first, then by name. */
    countries: CountryOption[];
    /** Preselected by ?type=clinic. */
    businessType: BusinessType;
}

export default function Register({ trial, countries, businessType }: Props) {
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

    // The page takes on the clinic's colours as soon as "Clinic" is picked.
    useEffect(() => {
        if (isClinic) {
            document.documentElement.dataset.business = "clinic";
        } else {
            delete document.documentElement.dataset.business;
        }
    }, [isClinic]);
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
            <Head title={isClinic ? t("Create your clinic") : t("Create a shop")} />
            <AuthHeading
                title={isClinic ? t("Create your clinic") : t("Create your shop")}
                subtitle={t(
                    "Try :plan free for :days days, with :replies AI replies. No card needed.",
                    { plan: isClinic ? trial.clinicPlan : trial.plan, days: trial.days, replies: formatCount(trial.aiReplies) },
                )}
            />

            <form onSubmit={submit} className="flex flex-col gap-4" noValidate>
                <div className="flex flex-col gap-1.5">
                    <span className="px-1 text-footnote font-medium text-fg-2">{t("What do you run?")}</span>
                    <SegmentedControl<BusinessType>
                        label={t("What do you run?")}
                        value={form.data.business_type}
                        onChange={(type) => form.setData("business_type", type)}
                        options={[
                            { value: "shop", label: t("Online shop") },
                            { value: "clinic", label: t("Clinic") },
                        ]}
                    />
                </div>
                <TextField
                    label={isClinic ? t("Clinic name") : t("Shop name")}
                    name="shop_name"
                    autoComplete="organization"
                    placeholder={isClinic ? t("e.g. Smile Clinic") : t("e.g. Nino Boutique")}
                    value={form.data.shop_name}
                    onChange={(e) => form.setData("shop_name", e.target.value)}
                    error={form.errors.shop_name}
                    autoFocus
                />
                <MenuSelect
                    label={isClinic ? t("Where is your clinic?") : t("Where is your shop?")}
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
                <TextField
                    label={t("Your name")}
                    name="name"
                    autoComplete="name"
                    value={form.data.name}
                    onChange={(e) => form.setData("name", e.target.value)}
                    error={form.errors.name}
                />
                <TextField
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
                <TextField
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
                <PasswordField
                    label={t("Password")}
                    name="password"
                    autoComplete="new-password"
                    hint={t("At least 8 characters. Avoid common passwords.")}
                    value={form.data.password}
                    onChange={(e) => form.setData("password", e.target.value)}
                    error={form.errors.password}
                />
                <PasswordField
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
                    {isClinic ? t("Create clinic") : t("Create shop")}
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
