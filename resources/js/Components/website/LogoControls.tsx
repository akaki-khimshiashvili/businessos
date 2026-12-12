import { ImagePlus, Trash2 } from "lucide-react";
import { useState } from "react";
import { Button } from "@/Components/ui/Button";
import { useT } from "@/lib/i18n";
import { xsrfToken } from "@/lib/realtime";

export type EditorLogo = { id: string; image: string; tone: "dark" | "light" | null };

/** The most a logo file may weigh (mirrors UploadLogoRequest). */
const MAX_BYTES = 5 * 1024 * 1024;

/** The shop's logo: upload, replace or remove, with what makes a good one. It shows where the shop's name would. */
export function LogoControls({ logo, name, onChange }: { logo: EditorLogo | null; name: string; onChange: (logo: EditorLogo | null) => void }) {
    const t = useT();
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);

    const upload = async (file: File) => {
        setError(null);

        if (file.size > MAX_BYTES) {
            setError(t("The logo file can be up to 5 MB."));

            return;
        }

        setBusy(true);
        const body = new FormData();
        body.append("logo", file);

        try {
            const response = await fetch(route("website.logo.store"), {
                method: "POST",
                body,
                credentials: "same-origin",
                headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest", "X-XSRF-TOKEN": xsrfToken() },
            });
            const data = await response.json().catch(() => null);

            if (response.ok && data?.id) {
                onChange(data as EditorLogo);
            } else {
                setError(data?.message ?? t("The upload did not go through. Try again."));
            }
        } catch {
            setError(t("The upload did not go through. Try again."));
        } finally {
            setBusy(false);
        }
    };

    return (
        <div className="flex flex-col gap-2.5">
            <span className="px-1 text-footnote font-semibold text-fg-2">{t("Logo")}</span>
            {logo && (
                // Both pages it can appear on, at the size the bar draws it.
                <div className="grid grid-cols-2 gap-2">
                    {(["light", "dark"] as const).map((page) => (
                        <div key={page} className={`flex h-16 min-w-0 items-center justify-center rounded-xl px-3 ring-1 ring-separator ${page === "light" ? "bg-white" : "bg-[#141414]"}`}>
                            <img
                                src={logo.image}
                                alt={name}
                                className={`h-10 w-auto max-w-full object-contain ${logo.tone === page ? `rounded-md px-2 py-1 ${page === "light" ? "bg-[#141414]" : "bg-white"}` : ""}`}
                            />
                        </div>
                    ))}
                </div>
            )}
            <div className="flex flex-wrap items-center gap-2">
                <label
                    className={`pressable flex h-11 cursor-pointer items-center gap-2 rounded-lg bg-surface-2 px-4 text-callout font-semibold text-fg focus-within:shadow-[0_0_0_3px_var(--accent-soft)] ${busy ? "pointer-events-none opacity-60" : ""}`}
                >
                    <ImagePlus className="size-4.5" aria-hidden="true" />
                    {busy ? t("Uploading…") : logo ? t("Change logo") : t("Upload a logo")}
                    <input
                        type="file"
                        accept="image/png,image/jpeg,image/webp"
                        className="sr-only"
                        disabled={busy}
                        onChange={(event) => {
                            const file = event.target.files?.[0];
                            // The same file can be picked again after removing it.
                            event.target.value = "";

                            if (file) {
                                void upload(file);
                            }
                        }}
                    />
                </label>
                {logo && (
                    <Button variant="ghost" onClick={() => onChange(null)} icon={<Trash2 className="size-4.5" />}>
                        {t("Remove")}
                    </Button>
                )}
            </div>
            {error && (
                <p className="px-1 text-footnote text-danger" role="alert">
                    {error}
                </p>
            )}
            <p className="px-1 text-footnote text-pretty text-fg-3">
                {t("Best: a PNG with a transparent background, wider than it is tall, at least 400 px wide. JPG and WebP work too, but their background shows as a box. Up to 5 MB.")}
            </p>
        </div>
    );
}
