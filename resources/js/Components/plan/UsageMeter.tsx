import { Link } from "@inertiajs/react";
import { ChevronRight } from "lucide-react";
import { cn } from "@/lib/cn";
import { useT } from "@/lib/i18n";

/** The AI chats: the plan's chats used this month, the plan's allowance, extra chats left, and when the month starts again. */
export interface AiUsage {
    used: number;
    allowance: number;
    /** Extra chats bought and not used yet. They never expire. */
    credits: number;
    resetsOn: string;
    /** The free trial's chats: for the whole trial, not per month; resetsOn is the day it ends. */
    trial?: boolean;
}

/**
 * The plan's AI chats this month against its allowance, then the extra chats left. The bar turns amber near the end
 * and red only when both the month's chats and the extra ones are used up. `planLink` adds a way to the plan page.
 */
export function UsageMeter({
    usage,
    planLink = false,
    className,
}: {
    usage: AiUsage;
    planLink?: boolean;
    className?: string;
}) {
    const t = useT();
    const share =
        usage.allowance > 0 ? Math.min(1, usage.used / usage.allowance) : 1;
    const monthUsed = usage.used >= usage.allowance;
    const usedUp = monthUsed && usage.credits === 0;
    const onCredits = monthUsed && usage.credits > 0;

    return (
        <div
            className={cn(
                "glass-well flex flex-col gap-2.5 rounded-2xl p-4",
                className,
            )}
        >
            <div className="flex items-baseline justify-between gap-3">
                <span className="text-footnote font-semibold text-fg-2">
                    {usage.trial
                        ? t("Free trial AI chats")
                        : t("AI chats this month")}
                </span>
                <span className="text-callout font-semibold text-fg tabular-nums">
                    {t(":used of :allowance", {
                        used: usage.used,
                        allowance: usage.allowance,
                    })}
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
                    className={cn(
                        "h-full rounded-full transition-[width] duration-300 ease-out",
                        usedUp
                            ? "bg-danger"
                            : share >= 0.8
                              ? "bg-warning"
                              : "bg-success",
                    )}
                    style={{ width: `${share * 100}%` }}
                />
            </div>

            {usage.credits > 0 && (
                <div className="flex items-baseline justify-between gap-3 border-t border-separator pt-2.5">
                    <span className="text-footnote font-semibold text-fg-2">
                        {t("Extra AI chats")}
                    </span>
                    <span className="text-callout font-semibold text-fg tabular-nums">
                        {t(":count left", { count: usage.credits })}
                    </span>
                </div>
            )}

            <p
                className={cn(
                    "text-footnote",
                    usedUp ? "text-danger" : "text-fg-3",
                )}
            >
                {usage.trial
                    ? usedUp
                        ? t(
                              "Used up: new chats come to you until you choose a plan. Chats the assistant already started keep going.",
                          )
                        : t(
                              "For the whole trial, until :date. A chat counts once, from the buyer’s first message until you press “Finished”.",
                              { date: usage.resetsOn },
                          )
                    : usedUp
                      ? t(
                            "Used up: new chats come to you until :date, or buy extra chats. Chats the assistant already started keep going.",
                            { date: usage.resetsOn },
                        )
                      : onCredits
                        ? t(
                              "This month’s chats are used: the assistant now uses your extra chats. They do not expire.",
                          )
                        : usage.credits > 0
                          ? t(
                                "Extra chats do not expire: they are used only after this month’s chats run out.",
                            )
                          : t(
                                "A chat counts once, from the buyer’s first message until you press “Finished”. When they run out, new chats come to you until :date.",
                                { date: usage.resetsOn },
                            )}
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
