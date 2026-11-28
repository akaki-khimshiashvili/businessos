import { ArrowRight } from "lucide-react";
import type { MockBrand, MockRow } from "@/Components/guide/MockScreen";
import { useT } from "@/lib/i18n";

/** One step of a setup guide: what to do, what to press, and the screen it happens on. */
export interface GuideStep {
    title: string;
    text: string;
    /** What to press, in order, as the buttons are named on that screen. */
    path?: string[];
    screen: { brand: MockBrand; title: string; rows: MockRow[] };
}

/** The buttons to press, in order, as chips with arrows between them. */
export function PressPath({ path }: { path: string[] }) {
    const t = useT();

    return (
        <div className="flex flex-wrap items-center gap-x-1.5 gap-y-2">
            <span className="mr-1 text-footnote font-semibold text-fg-3">{t("Press")}:</span>
            {path.map((label, position) => (
                <span key={position} className="inline-flex items-center gap-1.5">
                    {position > 0 && <ArrowRight className="size-3.5 shrink-0 text-fg-3" aria-hidden="true" />}
                    <kbd className="rounded-lg bg-surface px-2 py-1 font-sans text-footnote text-fg shadow-[inset_0_0_0_1px_var(--line)]">{label}</kbd>
                </span>
            ))}
        </div>
    );
}
