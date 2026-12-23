import { Link, useForm } from "@inertiajs/react";
import { Clock } from "lucide-react";
import { useState } from "react";
import { Card } from "@/Components/shop-details/Card";
import { Button } from "@/Components/ui/Button";
import { SegmentedControl } from "@/Components/ui/SegmentedControl";
import { TextArea } from "@/Components/ui/TextArea";
import { useT } from "@/lib/i18n";

type Locale = "ka" | "en" | "ru";

export interface FirstMessage {
    languages: {
        locale: Locale;
        /** What patients read now, before the consent question. */
        greeting: string;
        /** The consent question BusinessOS adds under a clinic's own greeting. */
        question: string;
        /** The clinic's own approved text (not the standard one). */
        own: boolean;
    }[];
    /** The change BusinessOS has not answered yet. */
    pending: { id: number; texts: Partial<Record<Locale, string>>; sentOn: string } | null;
    maxChars: number;
}

const LANGUAGES: Record<Locale, string> = { ka: "ქართული", en: "English", ru: "Русский" };

/**
 * A clinic's first message to patients. It is not edited here: the clinic writes what it wants instead, and BusinessOS
 * approves it. The consent question stays under every version.
 */
export function FirstMessageCard({ current, message }: { current: string; message: FirstMessage }) {
    const t = useT();
    const [open, setOpen] = useState(false);
    const [locale, setLocale] = useState<Locale>("ka");
    const form = useForm<{ texts: Record<Locale, string> }>({
        texts: Object.fromEntries(message.languages.map((language) => [language.locale, language.own ? language.greeting : ""])) as Record<Locale, string>,
    });
    const errors = form.errors as Record<string, string | undefined>;
    const language = message.languages.find((item) => item.locale === locale) ?? message.languages[0];
    const empty = Object.values(form.data.texts).every((text) => text.trim() === "");

    const send = () =>
        form.post(route("settings.shop.first-message"), {
            preserveScroll: true,
            onSuccess: () => setOpen(false),
            // Shows the language that has the mistake.
            onError: (failed) => {
                const wrong = message.languages.find((item) => `texts.${item.locale}` in failed);

                if (wrong) {
                    setLocale(wrong.locale);
                }
            },
        });

    return (
        <Card id="first-message" title={t("First message to patients")} description={t("What the assistant says the first time it answers someone")}>
            <Bubble>{current}</Bubble>
            <p className="px-1 text-footnote text-pretty text-fg-3">
                {t("Every new patient gets this message first, before the AI reads anything. To change it, send us your text: patients get it once BusinessOS approves it.")}
            </p>

            {message.pending !== null ? (
                <div className="flex flex-col gap-3 rounded-xl bg-surface-2 p-4">
                    <p className="flex items-center gap-2 text-callout font-semibold text-fg">
                        <Clock className="size-4.5 shrink-0 text-fg-3" aria-hidden />
                        {t("Waiting for approval")}
                        <span className="ml-auto text-footnote font-normal text-fg-3">{message.pending.sentOn}</span>
                    </p>
                    {message.languages.map(({ locale: key }) => {
                        const text = message.pending?.texts[key];

                        return text === undefined ? null : (
                            <div key={key} className="flex flex-col gap-0.5">
                                <span className="text-caption text-fg-3">{LANGUAGES[key]}</span>
                                <p className="text-callout wrap-anywhere whitespace-pre-line text-fg">{text}</p>
                            </div>
                        );
                    })}
                    <Link href={route("support.show", message.pending.id)} className="w-fit text-footnote font-semibold text-accent hover:opacity-80">
                        {t("Open the request")}
                    </Link>
                </div>
            ) : open ? (
                <div className="flex flex-col gap-4">
                    <SegmentedControl label={t("Language")} value={locale} onChange={(value) => setLocale(value as Locale)} options={message.languages.map((item) => ({ value: item.locale, label: LANGUAGES[item.locale] }))} />
                    <div className="flex flex-col gap-1.5">
                        <TextArea
                            key={locale}
                            label={t("Your message")}
                            rows={4}
                            value={form.data.texts[locale]}
                            onChange={(event) => form.setData("texts", { ...form.data.texts, [locale]: event.target.value })}
                            maxLength={message.maxChars}
                            placeholder={language.greeting}
                            error={errors[`texts.${locale}`] ?? errors.texts}
                            hint={t("Leave a language empty and its patients get the standard message.")}
                        />
                        <span className="ml-auto text-caption text-fg-3 tabular-nums">
                            {form.data.texts[locale].length}/{message.maxChars}
                        </span>
                    </div>
                    <div className="flex flex-col gap-1.5">
                        <span className="px-1 text-footnote font-medium text-fg-2">{t("This is always added at the end")}</span>
                        <Bubble>{language.question}</Bubble>
                    </div>
                    <div className="flex flex-wrap gap-2">
                        <Button onClick={send} loading={form.processing} disabled={empty}>
                            {t("Send for approval")}
                        </Button>
                        <Button variant="secondary" disabled={form.processing} onClick={() => setOpen(false)}>
                            {t("Cancel")}
                        </Button>
                    </div>
                </div>
            ) : (
                <Button variant="secondary" className="w-fit" onClick={() => setOpen(true)}>
                    {t("Ask to change it")}
                </Button>
            )}
        </Card>
    );
}

function Bubble({ children }: { children: string }) {
    return <p className="w-fit max-w-full rounded-2xl rounded-bl-md bg-accent-soft px-4 py-3 text-callout wrap-anywhere whitespace-pre-line text-fg">{children}</p>;
}
