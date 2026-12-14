import { cn } from "@/lib/cn";
import { formatCount } from "@/lib/count";
import { useT } from "@/lib/i18n";

/** The AI replies: the plan's replies used this month, the plan's allowance, extra replies left, and when the month starts again. */
export interface AiUsage {
    used: number;
    allowance: number;
    /** Extra replies bought and not used yet. They never expire. */
    credits: number;
    resetsOn: string;
    /** The free trial's replies: for the whole trial, not per month; resetsOn is the day it ends. */
    trial?: boolean;
}

/**
 * The plan's AI replies this month against its allowance, then the extra replies left. The bar turns amber near the end
 * and red only when both the month's replies and the extra ones are used up.
 */
export function UsageMeter({
    usage,
    className,
}: {
    usage: AiUsage;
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
                "glass-well flex flex-col gap-2.5 rounded-xl p-4",
                className,
            )}
        >
            <div className="flex items-baseline justify-between gap-3">
                <span className="text-footnote font-semibold text-fg-2">
                    {usage.trial
                        ? t("Free trial AI replies")
                        : t("AI replies this month")}
                </span>
                <span className="text-callout font-semibold text-fg tabular-nums">
                    {t(":used of :allowance", {
                        used: formatCount(usage.used),
                        allowance: formatCount(usage.allowance),
                    })}
                </span>
            </div>
            <div
                className="h-2 overflow-hidden rounded-full bg-surface-3"
                role="progressbar"
                aria-label={t("AI replies this month")}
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
                        {t("Extra AI replies")}
                    </span>
                    <span className="text-callout font-semibold text-fg tabular-nums">
                        {t(":count left", { count: formatCount(usage.credits) })}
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
                              "Used up: your team answers until you choose a plan.",
                          )
                        : t(
                              "For the whole trial, until :date. Every AI reply and AI suggestion counts.",
                              { date: usage.resetsOn },
                          )
                    : usedUp
                      ? t(
                            "Used up: your team answers until :date, or buy extra replies.",
                            { date: usage.resetsOn },
                        )
                      : onCredits
                        ? t(
                              "This month’s replies are used: the assistant now uses your extra replies. They do not expire.",
                          )
                        : usage.credits > 0
                          ? t(
                                "Extra replies do not expire: they are used only after this month’s replies run out.",
                            )
                          : t(
                                "Every AI reply and AI suggestion counts. When they run out, your team answers until :date.",
                                { date: usage.resetsOn },
                            )}
            </p>
        </div>
    );
}
