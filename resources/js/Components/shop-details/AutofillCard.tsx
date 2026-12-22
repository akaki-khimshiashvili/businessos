import { router, usePage, usePoll } from "@inertiajs/react";
import { CircleCheck, Globe, Sparkles, TriangleAlert } from "lucide-react";
import { useEffect, useRef, useState, type FormEvent } from "react";
import { BrandIcon } from "@/Components/icons/BrandIcon";
import { Card } from "@/Components/shop-details/Card";
import { Button, LinkButton } from "@/Components/ui/Button";
import { TextField } from "@/Components/ui/TextField";
import { useT } from "@/lib/i18n";
import { useIsResponder } from "@/lib/shop";

type Provider = "instagram" | "facebook";
type FaqItem = { question: string; answer: string };

export interface Autofill {
    connections: { provider: Provider; name: string }[];
    configured: Record<Provider, boolean>;
    websiteUrl: string | null;
    fetches: { left: number; limit: number };
    draft: null | {
        status: "reading" | "ready" | "failed";
        error: string | null;
        /** Changes with every new read, so each draft is put into the form once. */
        key: string;
        data: null | {
            facts: Record<string, string | null>;
            returnPolicy: string | null;
            city: string | null;
            address: string | null;
            phone: string | null;
            faq: FaqItem[];
            aiIntro: string | null;
        };
    };
}

/** The text fields a draft may fill, plus the questions. */
type Fillable = { faq: FaqItem[]; ai_intro: string; website_url: string } & Record<string, unknown>;

/** What a draft put into the form, so discarding can take it out again. */
interface Filled {
    key: string;
    count: number;
    fields: Record<string, { before: string; after: string }>;
    questions: FaqItem[];
}

const PROVIDER_LABELS: Record<Provider, string> = { instagram: "Connect Instagram", facebook: "Connect Facebook" };

const isBlankRow = (item: FaqItem) => item.question.trim() === "" && item.answer.trim() === "";
const faqLength = (items: FaqItem[]) => items.reduce((total, item) => total + Array.from(item.question.trim()).length + Array.from(item.answer.trim()).length, 0);

interface Props<T extends Fillable> {
    autofill: Autofill;
    /** A clinic or AI responder: what was found (services, knowledge) is checked and saved on its own review page. */
    reviews: boolean;
    data: T;
    setData: (update: (data: T) => T) => void;
    limits: { faqItems: number; faqChars: number };
    websiteError?: string;
    /** Id of the page's form, for the Save button inside the card. */
    formId: string;
    saving: boolean;
    /** The form has edits that leaving the page would lose. */
    unsaved: boolean;
}

/**
 * Fills Shop details in from the shop's Instagram, Facebook and website. The AI's draft goes into empty fields only and
 * nothing is stored until the owner presses Save.
 */
export function AutofillCard<T extends Fillable>({ autofill, reviews, data, setData, limits, websiteError, formId, saving, unsaved }: Props<T>) {
    const t = useT();
    const isResponder = useIsResponder();
    const { draft } = autofill;
    const reading = draft?.status === "reading";
    const { start, stop } = usePoll(3000, { only: ["autofill"] }, { autoStart: false });

    useEffect(() => {
        if (reading) {
            start();
        } else {
            stop();
        }

        return stop;
    }, [reading, start, stop]);

    // A read that finishes while the owner waits here takes them to what was found. Unsaved edits keep them on the page.
    const ready = draft?.status === "ready";
    const waited = useRef(false);
    useEffect(() => {
        if (reading) {
            waited.current = true;
        } else if (waited.current && reviews && ready) {
            waited.current = false;

            if (!unsaved) {
                router.visit(route("profile-import.show"));
            }
        }
    }, [reading, ready, reviews, unsaved]);

    const [filled, setFilled] = useState<Filled | null>(null);
    const merged = useRef<string | null>(null);

    useEffect(() => {
        if (draft?.status !== "ready" || draft.data === null || merged.current === draft.key) {
            return;
        }

        merged.current = draft.key;
        const found = draft.data;
        const fields: Filled["fields"] = {};
        const offer = (field: string, value: string | null, isFree = String(data[field] ?? "").trim() === "") => {
            if (value && isFree) {
                fields[field] = { before: String(data[field] ?? ""), after: value };
            }
        };

        for (const [field, value] of Object.entries(found.facts)) {
            offer(field, value);
        }

        offer("return_policy", found.returnPolicy);
        offer("city", found.city);
        offer("address", found.address);
        offer("phone", found.phone);

        const questions: FaqItem[] = [];
        const rows = data.faq.filter((item) => !isBlankRow(item));

        // Answers kept from before without a question would stop the save once the list is sent: then nothing is added.
        if (rows.every((item) => item.question.trim() !== "")) {
            const known = new Set(rows.map((item) => item.question.trim().toLowerCase()));

            for (const item of found.faq) {
                const next = [...rows, ...questions, { question: item.question, answer: item.answer }];

                if (!known.has(item.question.trim().toLowerCase()) && next.length <= limits.faqItems && faqLength(next) <= limits.faqChars) {
                    questions.push({ question: item.question, answer: item.answer });
                    known.add(item.question.trim().toLowerCase());
                }
            }
        }

        setData((current) => ({
            ...current,
            ...Object.fromEntries(Object.entries(fields).map(([field, value]) => [field, value.after])),
            ...(questions.length > 0 ? { faq: [...rows, ...questions] } : {}),
            // The website may have been found on the profile while reading.
            ...(current.website_url.trim() === "" && autofill.websiteUrl ? { website_url: autofill.websiteUrl } : {}),
        }));
        setFilled({ key: draft.key, count: Object.keys(fields).length + questions.length, fields, questions });
    }, [draft, data, setData, limits, autofill.websiteUrl]);

    const [dismissing, setDismissing] = useState(false);
    const dismiss = () => router.delete(route("settings.shop.autofill.dismiss"), { preserveScroll: true, onStart: () => setDismissing(true), onFinish: () => setDismissing(false) });

    const discard = () => {
        if (filled) {
            setData((current) => {
                const restored = Object.fromEntries(
                    Object.entries(filled.fields)
                        // What the owner has changed since stays as they wrote it.
                        .filter(([field, value]) => current[field] === value.after)
                        .map(([field, value]) => [field, value.before]),
                );
                const faq = current.faq.filter((item) => !filled.questions.some((added) => added.question === item.question && added.answer === item.answer));

                return { ...current, ...restored, faq: faq.length > 0 ? faq : [{ question: "", answer: "" }] };
            });
        }

        dismiss();
    };

    const [starting, setStarting] = useState(false);
    const [websiteOpen, setWebsiteOpen] = useState(false);
    const [connecting, setConnecting] = useState<Provider | null>(null);
    const pageError = usePage().props.errors?.website_url as string | undefined;

    const read = (event?: FormEvent) => {
        event?.preventDefault();
        const website = data.website_url.trim();

        router.post(route("settings.shop.autofill.start"), website === "" ? {} : { website_url: website }, {
            preserveScroll: true,
            onStart: () => setStarting(true),
            onFinish: () => setStarting(false),
            onSuccess: (page) => {
                const saved = (page.props.autofill as Autofill | null)?.websiteUrl;

                if (saved) {
                    setData((current) => ({ ...current, website_url: saved }));
                }
            },
        });
    };

    const connect = (provider: Provider) =>
        router.post(route("settings.channels.connect", provider), { return: "shop" }, { onStart: () => setConnecting(provider), onFinish: () => setConnecting(null) });

    if (reading) {
        return (
            <Card title={t("Let us fill this in for you")}>
                <div className="flex flex-col gap-4" aria-live="polite" aria-busy="true">
                    <p className="flex items-center gap-2 text-callout font-medium text-fg">
                        <Sparkles className="size-4.5 shrink-0 text-accent" aria-hidden="true" />
                        {t("Reading your accounts. This takes a minute.")}
                    </p>
                    {[0, 1, 2].map((index) => (
                        <div key={index} className="flex animate-pulse flex-col gap-2 motion-reduce:animate-none" aria-hidden="true">
                            <div className="h-4 w-1/3 rounded bg-surface-2" />
                            <div className="h-10 rounded-lg bg-surface-2" />
                        </div>
                    ))}
                </div>
            </Card>
        );
    }

    if (draft?.status === "ready" && reviews) {
        return (
            <Card title={t("Let us fill this in for you")}>
                <p className="flex items-start gap-2 rounded-xl bg-success-soft px-4 py-3 text-callout text-pretty text-fg" role="status">
                    <CircleCheck className="mt-0.5 size-5 shrink-0 text-success" aria-hidden="true" />
                    {isResponder ? t("We read your accounts and prepared what the AI should know. Check it and save.") : t("We read your accounts and prepared your services and what the AI should know. Check them and save.")}
                </p>
                <div className="flex flex-col gap-2 sm:flex-row">
                    <LinkButton href={route("profile-import.show")} size="sm">
                        {t("Check and save")}
                    </LinkButton>
                    <Button variant="secondary" size="sm" onClick={dismiss} loading={dismissing}>
                        {t("Discard")}
                    </Button>
                </div>
            </Card>
        );
    }

    if (draft?.status === "ready") {
        if (filled === null || filled.key !== draft.key) {
            return null;
        }

        return (
            <Card title={t("Let us fill this in for you")}>
                <p className="flex items-start gap-2 rounded-xl bg-success-soft px-4 py-3 text-callout text-pretty text-fg" role="status">
                    <CircleCheck className="mt-0.5 size-5 shrink-0 text-success" aria-hidden="true" />
                    {filled.count > 0
                        ? t("We filled in :count fields, in the sections with a blue dot. Check them and press Save.", { count: filled.count })
                        : t("We read your accounts and found nothing new to fill in. What you have written stays as it is.")}
                </p>
                <div className="flex flex-col gap-2 sm:flex-row">
                    {filled.count > 0 ? (
                        <>
                            <Button type="submit" form={formId} size="sm" loading={saving} disabled={dismissing}>
                                {t("Save")}
                            </Button>
                            <Button variant="secondary" size="sm" onClick={discard} loading={dismissing} disabled={saving}>
                                {t("Discard")}
                            </Button>
                        </>
                    ) : (
                        <Button variant="secondary" size="sm" onClick={dismiss} loading={dismissing}>
                            {t("Close")}
                        </Button>
                    )}
                </div>
            </Card>
        );
    }

    const failed = draft?.status === "failed";
    const connected = autofill.connections;
    const missing = (["instagram", "facebook"] as const).filter((provider) => autofill.configured[provider] && !connected.some((connection) => connection.provider === provider));
    const hasAccount = connected.length > 0;
    const hasWebsite = data.website_url.trim() !== "" || autofill.websiteUrl !== null;
    const websiteProblem = websiteError ?? pageError;
    const showWebsite = websiteOpen || Boolean(websiteProblem);
    const noneLeft = autofill.fetches.left === 0;
    const canRead = hasAccount || hasWebsite;

    return (
        <section className="flex flex-col gap-4 rounded-xl bg-accent-soft p-5 sm:p-6">
            <div className="flex flex-col gap-4 sm:flex-row sm:items-center">
                <span className="flex size-11 shrink-0 items-center justify-center rounded-xl bg-surface text-accent shadow-card">
                    <Sparkles className="size-5.5" aria-hidden="true" />
                </span>
                <div className="min-w-0 flex-1">
                    <h2 className="text-headline text-pretty text-fg">{hasAccount ? t("Let AI fill this in from your page") : t("Fill in automatically from Instagram, Facebook and your website")}</h2>
                    <p className="mt-1 text-footnote text-pretty text-fg-2">
                        {hasAccount
                            ? t("One press: the AI reads your page and fills in every empty field it can. You check it and save.")
                            : t("Connect your page, and the AI reads it and fills in every empty field it can. You check it and save.")}
                    </p>
                </div>
                {canRead && (
                    <Button type="submit" form="autofill-form" className="shrink-0" loading={starting} disabled={connecting !== null || noneLeft} icon={hasAccount ? <Sparkles className="size-4.5" /> : <Globe className="size-4.5" />}>
                        {failed ? t("Try again") : hasAccount ? t("Fill in from my accounts") : t("Read my website")}
                    </Button>
                )}
            </div>

            {failed && (
                <div className="flex items-start gap-2 rounded-lg bg-danger-soft px-4 py-3 text-footnote text-danger" role="alert">
                    <TriangleAlert className="mt-0.5 size-4 shrink-0" aria-hidden="true" />
                    <span className="min-w-0 break-words">{draft.error ? t(draft.error) : t("Something went wrong while reading the accounts. Please try again.")}</span>
                </div>
            )}

            <div className="flex flex-wrap items-center gap-2">
                {connected.map((connection) => (
                    <span key={connection.provider} className="flex min-h-9 max-w-full items-center gap-2 rounded-lg bg-surface px-3 py-1.5 text-footnote font-medium text-fg shadow-card">
                        <BrandIcon brand={connection.provider} className="size-4.5 shrink-0" />
                        <span className="min-w-0 break-words">{connection.name}</span>
                        <CircleCheck className="size-4 shrink-0 text-success" role="img" aria-label={t("Connected")} />
                    </span>
                ))}
                {missing.map((provider) => (
                    <Button key={provider} variant="secondary" size="sm" onClick={() => connect(provider)} loading={connecting === provider} disabled={starting || (connecting !== null && connecting !== provider)} icon={<BrandIcon brand={provider} className="size-4.5" aria-hidden="true" />}>
                        {t(PROVIDER_LABELS[provider])}
                    </Button>
                ))}
                {!showWebsite && (
                    <button type="button" onClick={() => setWebsiteOpen(true)} className="pressable flex min-h-9 max-w-full items-center gap-2 rounded-lg px-3 py-1.5 text-left text-footnote font-semibold text-accent hover:bg-surface">
                        <Globe className="size-4 shrink-0" aria-hidden="true" />
                        <span className="min-w-0 break-all">{data.website_url.trim() || t("Add your website")}</span>
                    </button>
                )}
            </div>

            <form id="autofill-form" onSubmit={read} className={showWebsite ? "enter-fade" : "hidden"} noValidate>
                {showWebsite && (
                    <TextField
                        label={t("Website address")}
                        type="url"
                        inputMode="url"
                        placeholder="https://"
                        maxLength={255}
                        autoFocus={websiteOpen}
                        value={data.website_url}
                        onChange={(event) => {
                            const value = event.target.value;
                            setData((current) => ({ ...current, website_url: value }));
                        }}
                        error={websiteProblem}
                        className="sm:max-w-md"
                    />
                )}
            </form>

            {canRead && (
                <p className="text-caption text-pretty text-fg-3 tabular-nums">
                    {noneLeft
                        ? t("You have used all :limit fetches for this month. They renew on the 1st.", { limit: autofill.fetches.limit })
                        : t(":left of :limit fetches left this month", { left: autofill.fetches.left, limit: autofill.fetches.limit })}
                </p>
            )}
        </section>
    );
}
