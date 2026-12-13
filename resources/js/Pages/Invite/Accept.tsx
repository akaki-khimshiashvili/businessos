import { Head, Link, useForm, usePage } from "@inertiajs/react";
import { Stethoscope, Store } from "lucide-react";
import type { FormEvent } from "react";
import { Button, LinkButton } from "@/Components/ui/Button";
import { PasswordField, TextField } from "@/Components/ui/TextField";
import { TermsConsent } from "@/Components/legal/TermsConsent";
import { useT } from "@/lib/i18n";

interface Props {
    token: string;
    shopName: string;
    inviterName: string;
    email: string | null;
    phone: string | null;
    alreadyMember: boolean;
    role: "staff" | "doctor";
}

export default function Accept({
    token,
    shopName,
    inviterName,
    email,
    phone,
    alreadyMember,
    role,
}: Props) {
    const t = useT();
    const { auth } = usePage().props;
    const form = useForm({
        name: "",
        email: email ?? "",
        phone: phone?.replace(/^\+995/, "") ?? "",
        password: "",
        password_confirmation: "",
        terms: false,
    });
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

            <div className="mb-7 flex flex-col items-center gap-3 text-center">
                <div className="flex size-14 items-center justify-center rounded-xl bg-accent-soft text-accent">
                    {role === "doctor" ? <Stethoscope className="size-7" /> : <Store className="size-7" />}
                </div>
                <h1 className="text-title text-fg">
                    {t("Join :shop", { shop: shopName })}
                </h1>
                <p className="text-callout text-fg-2">
                    {role === "doctor"
                        ? t(":name invited you to see your patients’ visits in the clinic calendar.", { name: inviterName })
                        : t(":name invited you to help run the shop on BusinessOS.", { name: inviterName })}
                </p>
            </div>

            {errors.invite && (
                <p
                    role="alert"
                    className="mb-4 rounded-lg bg-danger-soft p-3 text-callout text-danger"
                >
                    {errors.invite}
                </p>
            )}

            {auth.user ? (
                alreadyMember ? (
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
                        <TextField
                            label={t("Your name")}
                            autoComplete="name"
                            value={form.data.name}
                            onChange={(e) =>
                                form.setData("name", e.target.value)
                            }
                            error={form.errors.name}
                            autoFocus
                        />
                        <TextField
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
                        <TextField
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
                        <PasswordField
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
                        <PasswordField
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
                            {t("Create account and join")}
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
