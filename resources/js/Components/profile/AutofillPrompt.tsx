import { usePage } from "@inertiajs/react";
import { ArrowRight, Sparkles } from "lucide-react";
import { LinkButton } from "@/Components/ui/Button";
import { useT } from "@/lib/i18n";
import { useIsResponder } from "@/lib/shop";

/** On an empty Services or AI knowledge page: the quick way to fill them, which lives on Business details. Owners only. */
export function AutofillPrompt() {
    const t = useT();
    const { can } = usePage().props;
    const isResponder = useIsResponder();

    if (!can.manageShop) {
        return null;
    }

    return (
        <section className="enter-fade mb-6 flex flex-col gap-4 rounded-xl bg-accent-soft p-5 sm:flex-row sm:items-center sm:p-6">
            <span className="flex size-11 shrink-0 items-center justify-center rounded-xl bg-surface text-accent shadow-card">
                <Sparkles className="size-5.5" aria-hidden="true" />
            </span>
            <div className="min-w-0 flex-1">
                <h2 className="text-headline text-pretty text-fg">{t("Fill in automatically from Instagram, Facebook and your website")}</h2>
                <p className="mt-1 text-footnote text-pretty text-fg-2">{isResponder ? t("The AI finds what your customers should know there. You check it and save, no typing needed.") : t("The AI finds your services, prices and info there. You check them and save, no typing needed.")}</p>
            </div>
            <LinkButton href={`${route("settings.shop")}#autofill`} className="shrink-0" icon={<ArrowRight className="size-4.5" />}>
                {t("Fill in automatically")}
            </LinkButton>
        </section>
    );
}
