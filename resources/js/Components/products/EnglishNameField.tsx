import { Languages } from "lucide-react";
import { useState } from "react";
import { TextField } from "@/Components/ui/TextField";
import { cn } from "@/lib/cn";
import { useT } from "@/lib/i18n";
import { xsrfToken } from "@/lib/realtime";

/** Asks the AI for the English of a name (products.translate). */
export async function translateToEnglish(text: string): Promise<string> {
    const response = await fetch(route("products.translate"), {
        method: "POST",
        credentials: "same-origin",
        headers: {
            "Content-Type": "application/json",
            Accept: "application/json",
            "X-Requested-With": "XMLHttpRequest",
            "X-XSRF-TOKEN": xsrfToken(),
        },
        body: JSON.stringify({ texts: [text] }),
    });
    const data = await response.json().catch(() => ({}));
    const english = data.translations?.[text.trim()];

    if (!response.ok || typeof english !== "string") {
        throw new Error(data.message ?? "");
    }

    return english;
}

/**
 * The English name of a product or category, for the website's English version and buyers who write in English. A
 * "Translate" button fills it from the name with AI; the owner can always change it. Left empty, it is translated by
 * itself after saving (when translation is set up).
 */
export function EnglishNameField({
    source,
    value,
    onChange,
    error,
    canTranslate,
    maxLength,
    placeholder,
}: {
    source: string;
    value: string;
    onChange: (value: string) => void;
    error?: string;
    canTranslate: boolean;
    maxLength: number;
    placeholder?: string;
}) {
    const t = useT();
    const [busy, setBusy] = useState(false);
    const [failed, setFailed] = useState<string | null>(null);

    const translate = async () => {
        setBusy(true);
        setFailed(null);

        try {
            onChange(await translateToEnglish(source));
        } catch (exception) {
            setFailed(
                (exception instanceof Error && exception.message) ||
                    t("The translation did not come through. Try again in a minute."),
            );
        } finally {
            setBusy(false);
        }
    };

    return (
        <TextField
            label={t("Name in English")}
            value={value}
            onChange={(event) => onChange(event.target.value)}
            maxLength={maxLength}
            lang="en"
            error={error ?? failed ?? undefined}
            hint={
                canTranslate
                    ? t("Shown on the English version of your website. Leave it empty and AI fills it in after saving.")
                    : t("Shown on the English version of your website.")
            }
            placeholder={placeholder}
            trailing={
                canTranslate ? (
                    <button
                        type="button"
                        onClick={translate}
                        disabled={busy || source.trim() === ""}
                        className={cn(
                            "pressable mr-1.5 flex h-9 shrink-0 items-center gap-1.5 rounded-lg px-2.5 text-footnote font-semibold text-accent hover:bg-accent-soft disabled:opacity-50",
                            busy && "animate-pulse",
                        )}
                    >
                        <Languages className="size-4" />
                        {busy ? t("Translating…") : t("Translate")}
                    </button>
                ) : undefined
            }
        />
    );
}
