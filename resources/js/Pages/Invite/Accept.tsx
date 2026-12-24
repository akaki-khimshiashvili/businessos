import { Head, Link, useForm, usePage } from "@inertiajs/react";
import { ArrowRight, Stethoscope, Store, Users } from "lucide-react";
import type { FormEvent } from "react";
import { Button, LinkButton } from "@/Components/ui/Button";
import { AuthField, AuthPasswordField } from "@/Components/ui/AuthField";
import { AuthHeading } from "@/Layouts/AuthLayout";
import { TermsConsent } from "@/Components/legal/TermsConsent";
import { RoleGuide } from "@/Components/team/RoleGuide";
import { AppointmentsTerms, useT } from "@/lib/i18n";

interface Props {
    token: string;
    shopName: string;
    inviterName: string;
    email: string | null;
    phone: string | null;
    alreadyMember: boolean;
    /** The invite went to another address than the signed-in person's. */
    forAnotherEmail: boolean;
    role: "staff" | "doctor";
    businessType: "shop" | "clinic" | "appointments" | "responder";
}

export default function Accept(props: Props) {
    return (
        <AppointmentsTerms.Provider value={props.businessType === "appointments"}>
            <AcceptBody {...props} />
        </AppointmentsTerms.Provider>
    );
}

function AcceptBody({
    token,
    shopName,
    inviterName,
    email,
    phone,
    alreadyMember,
    forAnotherEmail,
    role,
    businessType,
}: Props) {
    const t = useT();
    const isAppointments = businessType === "appointments";
    const hasBookings = businessType === "clinic" || isAppointments;
    const { auth } = usePage().props;
    const form = useForm({
        name: "",
        email: email ?? "",
        phone: phone?.replace(/^\+995/, "") ?? "",
        password: "",
        password_confirmation: "",
        terms: false,
    });
    const switchForm = useForm({});
    const errors = form.errors as Record<string, string | undefined>;

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post(route("invites.accept", token), {
            onFinish: () => form.reset("password", "password_confirmation"),
        });
    };

    return (
        <>
            <Head title={t("Join :shop", { shop: shopName })} />

            <AuthHeading
                align="center"
                icon={
                    <div className="flex size-14 items-center justify-center rounded-2xl border border-line bg-surface-2/70 text-fg">
                        {role === "doctor" && !isAppointments ? <Stethoscope className="size-6" aria-hidden="true" /> : role === "doctor" ? <Users className="size-6" aria-hidden="true" /> : <Store className="size-6" aria-hidden="true" />}
                    </div>
                }
                title={t("Join :shop", { shop: shopName })}
                subtitle={
                    role === "doctor"
                        ? t(":name invited you to see your patients’ visits in the clinic calendar.", { name: inviterName })
                        : hasBookings
                          ? t(":name invited you to run the front desk of the clinic on BusinessOS.", { name: inviterName })
                          : t(":name invited you to help run the shop on BusinessOS.", { name: inviterName })
                }
            />

            {hasBookings && <RoleGuide role={role === "doctor" ? "doctor" : "operator"} defaultOpen={auth.user !== null && !forAnotherEmail} className="mb-5" />}

            {errors.invite && (
                <p
                    role="alert"
                    data-rise
                    className="mb-4 rounded-lg bg-danger-soft p-3 text-callout text-danger"
                >
                    {errors.invite}
                </p>
            )}

            {auth.user ? (
                forAnotherEmail ? (
                    <div className="flex flex-col gap-3">
                        <div className="rounded-xl border border-line bg-surface-2/70 p-4 text-center text-callout text-pretty text-fg-2">
                            <p className="font-semibold break-words text-fg">{t("This invite is for :email", { email: email ?? "" })}</p>
                            <p className="mt-1 break-words">
                                {t("You are signed in as :email. To join with the invited address, continue below: you will be signed out in this browser and can choose your own password.", {
                                    email: auth.user.email,
                                })}
                            </p>
                        </div>
                        <Button fullWidth loading={switchForm.processing} onClick={() => switchForm.post(route("invites.switch", token))}>
                            {t("Continue with the invited address")}
                        </Button>
                        {alreadyMember ? (
                            <LinkButton href={route("home")} variant="secondary" fullWidth>
                                {t("Stay signed in and open the app")}
                            </LinkButton>
                        ) : (
                            <Button variant="secondary" fullWidth loading={form.processing} onClick={() => form.post(route("invites.accept", token))}>
                                {t("Join as :email", { email: auth.user.email })}
                            </Button>
                        )}
                    </div>
                ) : alreadyMember ? (
                    <LinkButton href={route("home")} fullWidth>
                        {t("You are already on this team. Open the app")}
                    </LinkButton>
                ) : (
                    <form onSubmit={submit} className="flex flex-col gap-3">
                        <p className="text-center text-footnote text-fg-3">
                            {t("Signed in as :email", {
                                email: auth.user.email,
                            })}
                        </p>
                        <Button
                            type="submit"
                            fullWidth
                            loading={form.processing}
                        >
                            {t("Join the team")}
                        </Button>
                    </form>
                )
            ) : (
                <>
                    <form
                        onSubmit={submit}
                        className="flex flex-col gap-4"
                        noValidate
                    >
                        <AuthField
                            label={t("Your name")}
                            autoComplete="name"
                            value={form.data.name}
                            onChange={(e) =>
                                form.setData("name", e.target.value)
                            }
                            error={form.errors.name}
                            autoFocus
                        />
                        <AuthField
                            label={t("Email")}
                            type="email"
                            inputMode="email"
                            autoComplete="email"
                            autoCapitalize="none"
                            value={form.data.email}
                            onChange={(e) =>
                                form.setData("email", e.target.value)
                            }
                            error={form.errors.email}
                            hint={t("We send login codes here.")}
                        />
                        <AuthField
                            label={t("Mobile phone (optional)")}
                            type="tel"
                            inputMode="tel"
                            autoComplete="tel-national"
                            prefix="+995"
                            placeholder="555 12 34 56"
                            value={form.data.phone}
                            onChange={(e) =>
                                form.setData("phone", e.target.value)
                            }
                            error={form.errors.phone}
                        />
                        <AuthPasswordField
                            label={t("Password")}
                            autoComplete="new-password"
                            hint={t(
                                "At least 8 characters. Avoid common passwords.",
                            )}
                            value={form.data.password}
                            onChange={(e) =>
                                form.setData("password", e.target.value)
                            }
                            error={form.errors.password}
                        />
                        <AuthPasswordField
                            label={t("Repeat password")}
                            autoComplete="new-password"
                            value={form.data.password_confirmation}
                            onChange={(e) =>
                                form.setData(
                                    "password_confirmation",
                                    e.target.value,
                                )
                            }
                            error={form.errors.password_confirmation}
                        />
                        <TermsConsent checked={form.data.terms} onChange={(checked) => form.setData("terms", checked)} error={errors.terms} />
                        <Button
                            type="submit"
                            fullWidth
                            loading={form.processing}
                            className="mt-2"
                        >
                            <span className="group inline-flex items-center gap-2">
                                {t("Create account and join")}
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
            )}
        </>
    );
}
