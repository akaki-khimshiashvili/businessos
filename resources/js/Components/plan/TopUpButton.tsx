import { router } from "@inertiajs/react";
import { useState } from "react";
import { Button } from "@/Components/ui/Button";
import { useLocale, useT } from "@/lib/i18n";
import { formatMoney } from "@/lib/money";
import type { CurrencyCode } from "@/types/global";

/** Buys a pack of extra AI replies: at Flitt's checkout, or for free on local machines. */
export function TopUpButton({ price, currency, selfServe, viaFlitt }: { price: number; currency: CurrencyCode; selfServe: boolean; viaFlitt: boolean }) {
    const t = useT();
    const locale = useLocale();
    const [processing, setProcessing] = useState(false);
    const amount = formatMoney(price, locale, { currency });

    const add = () => router.post(route("settings.plan.top-up"), {}, { preserveScroll: true, onStart: () => setProcessing(true), onFinish: () => setProcessing(false) });

    return (
        <Button variant="secondary" size="sm" disabled={!selfServe} loading={processing} onClick={add} className="shrink-0 tabular-nums">
            {selfServe ? (viaFlitt ? t("Pay :price", { price: amount }) : amount) : t("Coming soon")}
        </Button>
    );
}
