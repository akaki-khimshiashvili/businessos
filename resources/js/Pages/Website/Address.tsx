import { useForm } from "@inertiajs/react";
import { CircleAlert, CircleCheck, Globe, Loader } from "lucide-react";
import { useEffect, useState, type FormEvent } from "react";
import { Page } from "@/Components/Page";
import { PageHeader } from "@/Components/PageHeader";
import { Button } from "@/Components/ui/Button";
import { Toggle } from "@/Components/ui/Toggle";
import { cn } from "@/lib/cn";
import { useT } from "@/lib/i18n";

interface Props {
    /** The address name today; null before the website exists. */
    current: string | null;
    isPublic: boolean;
    /** Made from the shop's name (Georgian spelled in Latin), or the closest free name when that one is taken. */
    suggestion: string | null;
    shopName: string | null;
    /** Whether the address changes by itself when the shop is renamed. */
    followName: boolean;
    host: { key: "netlify" | "local"; pattern: string };
}

type Availability = "idle" | "checking" | "free" | "taken";

/** Lower case, spaces as dashes, only what a web address can hold. Mirrors ChooseWebsiteAddressRequest::normalize. */
const tidy = (value: string) =>
    value
        .toLowerCase()
        .replace(/[\s_]+/g, "-")
        .replace(/[^a-z0-9-]/g, "")
        .replace(/-{2,}/g, "-")
        .slice(0, 40);

export default function WebsiteAddress({ current, isPublic, suggestion, shopName, followName, host }: Props) {
    const t = useT();
    const isNew = current === null;
    const form = useForm({ subdomain: current ?? suggestion ?? "", follow_name: followName });
    const [availability, setAvailability] = useState<Availability>("idle");
    const [alternatives, setAlternatives] = useState<string[]>([]);
    const [prefix, suffix] = host.pattern.split("{name}");
    const name = form.data.subdomain.replace(/^-+|-+$/g, "");
    const unchanged = name === current;

    // Asks whether the name is free a moment after typing stops.
    useEffect(() => {
        if (name.length < 3 || unchanged) {
            setAvailability("idle");
            setAlternatives([]);

            return;
        }

        setAvailability("checking");
        const controller = new AbortController();
        const timer = window.setTimeout(async () => {
            try {
                const response = await fetch(route("website.address.check", { name }, false), { headers: { Accept: "application/json" }, signal: controller.signal });
                const result = (await response.json()) as { available: boolean; alternatives: string[] };
                setAvailability(result.available ? "free" : "taken");
                setAlternatives(result.alternatives ?? []);
            } catch {
                // Aborted by the next key press, or offline: saving checks again anyway.
            }
        }, 350);

        return () => {
            window.clearTimeout(timer);
            controller.abort();
        };
    }, [name, unchanged]);

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.transform((data) => ({ subdomain: name, follow_name: data.follow_name }));
        form.put(route("website.address.update"), { preserveScroll: true });
    };

    return (
        <Page narrow>
            <PageHeader
                title={isNew ? t("Your website") : t("Website address")}
                back={isNew ? { href: route("more"), label: t("More") } : { href: route("website.index"), label: t("Website") }}
            />

            <form onSubmit={submit} className="flex flex-col gap-6 rounded-xl bg-surface p-5 shadow-card sm:p-8" noValidate>
                <div className="flex flex-col gap-2">
                    <span className="flex size-12 items-center justify-center rounded-xl bg-accent-soft text-accent">
                        <Globe className="size-6" />
                    </span>
                    <h2 className="mt-2 text-title text-fg">{t("Choose your website's address")}</h2>
                    <p className="text-callout text-pretty text-fg-2">{t("This is the link you share with buyers. Latin letters, numbers and dashes.")}</p>
                </div>

                <div className="flex flex-col gap-1.5">
                    <label htmlFor="subdomain" className="px-1 text-footnote font-medium text-fg-2">
                        {t("Name")}
                    </label>
                    <div
                        className={cn(
                            "flex h-14 items-center overflow-hidden rounded-lg border bg-surface-2 transition-[border-color,background-color,box-shadow] duration-150 ease-out",
                            "focus-within:border-accent focus-within:bg-surface focus-within:shadow-[0_0_0_4px_var(--accent-soft)]",
                            form.errors.subdomain || availability === "taken" ? "border-danger" : "border-transparent",
                        )}
                    >
                        <input
                            id="subdomain"
                            value={form.data.subdomain}
                            onChange={(event) => form.setData("subdomain", tidy(event.target.value))}
                            autoCapitalize="none"
                            autoCorrect="off"
                            spellCheck={false}
                            autoFocus={isNew}
                            maxLength={40}
                            placeholder="ninos-boutique"
                            aria-invalid={form.errors.subdomain ? true : undefined}
                            aria-describedby="subdomain-status"
                            className="h-full min-w-0 flex-1 bg-transparent px-4 text-headline text-fg outline-none placeholder:text-fg-3"
                        />
                        {host.key === "netlify" && <span className="shrink-0 pr-4 text-callout text-fg-3 select-none">{suffix}</span>}
                    </div>
                    <p id="subdomain-status" className="flex min-h-6 flex-wrap items-center gap-1.5 px-1 text-footnote" aria-live="polite">
                        {form.errors.subdomain ? (
                            <span className="flex items-center gap-1.5 text-danger">
                                <CircleAlert className="size-4 shrink-0" />
                                {form.errors.subdomain}
                            </span>
                        ) : availability === "checking" ? (
                            <span className="flex items-center gap-1.5 text-fg-3">
                                <Loader className="size-4 animate-spin" />
                                {t("Checking…")}
                            </span>
                        ) : availability === "free" ? (
                            <span className="flex items-center gap-1.5 text-success">
                                <CircleCheck className="size-4" />
                                {t("Free")}
                            </span>
                        ) : availability === "taken" ? (
                            <span className="flex items-center gap-1.5 text-danger">
                                <CircleAlert className="size-4" />
                                {t("Taken")}
                            </span>
                        ) : isNew && suggestion && name === suggestion ? (
                            <span className="text-fg-3">{t("Suggested from your shop's name")}</span>
                        ) : null}
                    </p>
                    {availability === "taken" && alternatives.length > 0 && (
                        <div className="flex flex-wrap items-center gap-2 px-1">
                            <span className="text-footnote text-fg-3">{t("Free:")}</span>
                            {alternatives.map((alternative) => (
                                <button
                                    key={alternative}
                                    type="button"
                                    onClick={() => form.setData("subdomain", alternative)}
                                    className="pressable h-8 max-w-full truncate rounded-full bg-success-soft px-3 text-footnote font-semibold text-success"
                                >
                                    {alternative}
                                </button>
                            ))}
                        </div>
                    )}
                </div>

                {/* The whole link, as buyers will see it. */}
                <div className="rounded-xl bg-surface-2 px-4 py-4">
                    <p className="text-[0.8rem] font-medium break-all text-fg-3">
                        {prefix}
                        <span className="font-semibold text-fg">{name || "…"}</span>
                        {suffix}
                    </p>
                    <p className="mt-1.5 text-footnote text-pretty text-fg-3">
                        {host.key === "netlify" ? t("Hosted free on Netlify.") : t("Hosted on BusinessOS for now. Add a Netlify token to get a .netlify.app address.")}
                    </p>
                </div>

                <Toggle
                    checked={form.data.follow_name}
                    onChange={(checked) => form.setData("follow_name", checked)}
                    label={t("Follow the shop's name")}
                    description={
                        shopName
                            ? t("When you rename the shop in Settings, the address changes with it (or to the closest free one). Now: :name", { name: shopName })
                            : t("When you rename the shop in Settings, the address changes with it (or to the closest free one).")
                    }
                />

                {!isNew && isPublic && !unchanged && (
                    <p className="flex gap-2 rounded-xl bg-warning-soft px-4 py-3 text-footnote text-pretty text-warning">
                        <CircleAlert className="mt-0.5 size-4 shrink-0" />
                        {t("Changing it breaks the old link: links already shared in chats and posts stop working.")}
                    </p>
                )}

                <Button type="submit" size="lg" fullWidth loading={form.processing} disabled={name.length < 3 || availability === "taken" || (!isNew && unchanged && form.data.follow_name === followName)}>
                    {isNew ? t("Continue") : t("Save address")}
                </Button>
            </form>
        </Page>
    );
}
