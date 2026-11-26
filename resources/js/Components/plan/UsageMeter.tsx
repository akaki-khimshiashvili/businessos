import { Link } from "@inertiajs/react";
import { ChevronRight } from "lucide-react";
import { cn } from "@/lib/cn";
import { useT } from "@/lib/i18n";

/** This month's AI chats: taken on so far, the allowance (plan plus top-ups), and the day it starts again. */
export interface AiUsage {
    used: number;
    allowance: number;
    resetsOn: string;
}

/**
 * This month's AI chats against the allowance: a bar that turns amber near the end and red when used up, with what
 * happens then. `planLink` adds a way to the plan page.
 */
export function UsageMeter({ usage, planLink = false, className }: { usage: AiUsage; planLink?: boolean; className?: string }) {
    const t = useT();
    const share = usage.allowance > 0 ? Math.min(1, usage.used / usage.allowance) : 1;
    const usedUp = usage.used >= usage.allowance;
    const nearlyUsed = share >= 0.8;

    return (
        <div className={cn("glass-well flex flex-col gap-2.5 rounded-2xl p-4", className)}>
            <div className="flex items-baseline justify-between gap-3">
                <span className="text-footnote font-semibold text-fg-2">{t("AI chats this month")}</span>
                <span className="text-callout font-semibold text-fg tabular-nums">
                    {t(":used of :allowance", { used: usage.used, allowance: usage.allowance })}
                </span>
            </div>
            <div
                className="h-2 overflow-hidden rounded-full bg-surface-3"
                role="progressbar"
                aria-label={t("AI chats this month")}
                aria-valuemin={0}
                aria-valuemax={usage.allowance}
                aria-valuenow={Math.min(usage.used, usage.allowance)}
            >
                <div
                    className={cn("h-full rounded-full transition-[width] duration-300 ease-out", usedUp ? "bg-danger" : nearlyUsed ? "bg-warning" : "bg-success")}
                    style={{ width: `${share * 100}%` }}
                />
            </div>
            <p className={cn("text-footnote", usedUp ? "text-danger" : "text-fg-3")}>
                {usage.allowance === 0
                    ? t("Your plan has no AI chats: you answer buyers yourself.")
                    : usedUp
                      ? t("Used up: new chats come to you until :date. Chats the assistant already started keep going.", { date: usage.resetsOn })
                      : t("A chat counts once, from the buyer’s first message until you press “Finished”. When they run out, new chats come to you until :date.", { date: usage.resetsOn })}
            </p>
            {planLink && (
                <Link
                    href={route("settings.plan")}
                    className="hit-area inline-flex items-center gap-0.5 self-start text-footnote font-semibold text-accent transition-colors duration-100 hover:text-accent-hover"
                >
                    {t("Plan and AI chats")}
                    <ChevronRight className="size-4" aria-hidden="true" />
                </Link>
            )}
        </div>
    );
}
