import { Link, usePage } from "@inertiajs/react";
import { ChevronRight, Gift, PauseCircle } from "lucide-react";
import { cn } from "@/lib/cn";
import { formatCount } from "@/lib/count";
import { useT } from "@/lib/i18n";

/**
 * The free trial, above every page for the owner: what is left (days and AI replies), or that it ended and the AI
 * waits for a plan. One tap leads to the plans. Not on the plan page itself, which says it in full.
 */
export function TrialBanner() {
    const t = useT();
    const { trial } = usePage().props;

    if (!trial || route().current("settings.plan")) {
        return null;
    }

    const paused = trial.ended || trial.repliesLeft === 0;
    const Icon = paused ? PauseCircle : Gift;

    const message = trial.ended
        ? t(
              "Your free trial has ended: the AI assistant is paused until you choose a plan.",
          )
        : trial.repliesLeft === 0
          ? t(
                "Your free trial AI replies are used up: the AI assistant is paused until you choose a plan.",
            )
          : t("Free trial of :plan: :days days and :replies AI replies left.", {
                plan: trial.plan,
                days: trial.daysLeft,
                replies: formatCount(trial.repliesLeft),
            });

    return (
        <Link
            href={route("settings.plan")}
            data-banner
            className={cn(
                "group mt-4 grid grid-cols-[auto_minmax(0,1fr)] items-center gap-x-3 gap-y-1 rounded-xl px-4 py-3 text-callout transition-colors duration-150 sm:flex lg:mt-6",
                paused
                    ? "bg-warning-soft text-warning hover:bg-warning/20"
                    : "bg-accent-soft text-accent hover:bg-accent/15",
            )}
        >
            <Icon className="size-5 shrink-0" aria-hidden="true" />
            <span className="min-w-0 flex-1 text-pretty">{message}</span>
            <span className="col-start-2 inline-flex shrink-0 items-center gap-0.5 justify-self-start font-semibold">
                {t("Choose a plan")}
                <ChevronRight
                    className="size-4 transition-transform duration-150 group-hover:translate-x-0.5"
                    aria-hidden="true"
                />
            </span>
        </Link>
    );
}
