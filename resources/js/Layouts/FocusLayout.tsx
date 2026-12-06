import { usePage } from "@inertiajs/react";
import type { ReactNode } from "react";
import { setMoneyCurrency } from "@/lib/money";

/** A full-screen task in its own tab (the website editor): no tab bar or sidebar around it. */
export default function FocusLayout({ children }: { children: ReactNode }) {
    // Before the page renders: every formatMoney() on it shows the shop's currency.
    setMoneyCurrency(usePage().props.shop?.currency);

    return <>{children}</>;
}
