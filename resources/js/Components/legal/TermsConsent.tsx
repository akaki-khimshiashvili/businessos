import { Check } from "lucide-react";
import { useId } from "react";
import { cn } from "@/lib/cn";
import { useT } from "@/lib/i18n";

/**
 * "I agree to the Terms and the Privacy Policy": a real checkbox (keyboard and screen-reader friendly) with links that
 * open the documents in a new tab, so the form being filled in is not lost.
 */
export function TermsConsent({ checked, onChange, error }: { checked: boolean; onChange: (checked: boolean) => void; error?: string }) {
    const t = useT();
    const id = useId();
    const link = "font-semibold text-accent underline decoration-accent/35 underline-offset-2 hover:decoration-accent";

    return (
        <div className="flex flex-col gap-1.5">
            <label htmlFor={id} className="flex cursor-pointer items-start gap-3 px-1 text-footnote text-fg-2">
                <span className="relative mt-px flex size-5 shrink-0 items-center justify-center">
                    <input
                        id={id}
                        type="checkbox"
                        checked={checked}
                        onChange={(event) => onChange(event.target.checked)}
                        aria-invalid={error ? true : undefined}
                        aria-describedby={error ? `${id}-error` : undefined}
                        className={cn(
                            "peer size-5 cursor-pointer appearance-none rounded-md border-2 transition-colors duration-100",
                            checked ? "border-accent bg-accent" : error ? "border-danger" : "border-separator bg-surface",
                        )}
                    />
                    <Check className="pointer-events-none absolute size-3.5 text-accent-fg opacity-0 transition-opacity duration-100 peer-checked:opacity-100" strokeWidth={3} aria-hidden="true" />
                </span>
                <span>
                    {t("I agree to")}{" "}
                    <a href={route("legal.terms")} target="_blank" rel="noopener" className={link}>
                        {t("the Terms of Service")}
                    </a>{" "}
                    {t("and")}{" "}
                    <a href={route("legal.privacy")} target="_blank" rel="noopener" className={link}>
                        {t("the Privacy Policy")}
                    </a>
                    {t(".")}
                </span>
            </label>
            {error && (
                <p id={`${id}-error`} role="alert" className="px-1 text-footnote text-danger">
                    {error}
                </p>
            )}
        </div>
    );
}
