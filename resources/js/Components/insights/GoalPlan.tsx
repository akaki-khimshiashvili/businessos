import { router, usePage, usePoll } from "@inertiajs/react";
import { Check, ChevronDown, Copy } from "lucide-react";
import { useEffect, useState } from "react";
import { Button, LinkButton } from "@/Components/ui/Button";
import { TextArea } from "@/Components/ui/TextArea";
import { TextField } from "@/Components/ui/TextField";
import { cn } from "@/lib/cn";
import { useT } from "@/lib/i18n";
import { useMoneyAdornment } from "@/lib/shop";

export interface GoalPlanData {
    goal: string | null;
    budget: number | null;
    note: string | null;
    goals: string[];
    plays: {
        key: string;
        title: string;
        why: string;
        steps: string[];
        message: string;
        action: { label: string; href: string };
    }[];
    byAi: boolean;
    /** The AI is still tailoring the plan on screen. */
    writing: boolean;
}

const GOALS: Record<string, string> = {
    repeat_buyers: "Bring buyers back",
    new_buyers: "New buyers",
    more_sales: "More sales",
    move_slow_sellers: "Sell slow products",
    launch: "Launch something new",
};

const NOTE_LIMIT = 300;

/** The owner says what they want to reach; the app answers with up to three ways to get there. */
export function GoalPlan({ plan }: { plan: GoalPlanData }) {
    const t = useT();
    const [editing, setEditing] = useState(false);
    const { start, stop } = usePoll(
        3000,
        { only: ["ads"] },
        { autoStart: false },
    );

    useEffect(() => {
        if (plan.writing) {
            start();
        } else {
            stop();
        }

        return stop;
    }, [plan.writing, start, stop]);

    const showForm = editing || plan.goal === null;

    return (
        <section aria-labelledby="goal-plan" className="flex flex-col gap-3">
            <div className="flex flex-wrap items-baseline justify-between gap-x-3">
                <h2 id="goal-plan" className="text-title text-balance text-fg">
                    {t("Your goal")}
                </h2>
                {!showForm && (
                    <Button
                        size="sm"
                        variant="ghost"
                        onClick={() => setEditing(true)}
                    >
                        {t("Change")}
                    </Button>
                )}
            </div>

            {showForm ? (
                <GoalForm
                    plan={plan}
                    onDone={() => setEditing(false)}
                    onCancel={
                        plan.goal === null
                            ? undefined
                            : () => setEditing(false)
                    }
                />
            ) : (
                <>
                    <p className="text-callout text-pretty text-fg-2">
                        <span className="font-semibold text-fg">
                            {t(GOALS[plan.goal ?? ""] ?? "")}
                        </span>
                        {plan.note && ` · ${plan.note}`}
                    </p>
                    {plan.writing && (
                        <p
                            role="status"
                            className="text-footnote text-pretty text-fg-3"
                        >
                            {t(
                                "The AI is fitting this to your target. You can use it as it is meanwhile.",
                            )}
                        </p>
                    )}
                    {plan.plays.length === 0 ? (
                        <p className="rounded-xl bg-surface px-4 py-5 text-callout text-pretty text-fg-2 shadow-card">
                            {plan.goal === "move_slow_sellers"
                                ? t("Nothing is sitting unsold right now.")
                                : t(
                                      "There are not enough buyers yet for this. Try “New buyers”.",
                                  )}
                        </p>
                    ) : (
                        <ol className="grid items-start gap-3 lg:grid-cols-3">
                            {plan.plays.map((play, index) => (
                                <Play
                                    key={play.key}
                                    play={play}
                                    number={index + 1}
                                />
                            ))}
                        </ol>
                    )}
                </>
            )}
        </section>
    );
}

function GoalForm({
    plan,
    onDone,
    onCancel,
}: {
    plan: GoalPlanData;
    onDone: () => void;
    onCancel?: () => void;
}) {
    const t = useT();
    const moneyField = useMoneyAdornment();
    const errors = usePage().props.errors as Record<string, string> | undefined;
    const [goal, setGoal] = useState(plan.goal);
    const [note, setNote] = useState(plan.note ?? "");
    const [budget, setBudget] = useState(
        plan.budget !== null ? String(plan.budget) : "",
    );
    const [busy, setBusy] = useState(false);

    return (
        <form
            className="flex max-w-2xl flex-col gap-4 rounded-xl bg-surface p-4 shadow-card sm:p-5"
            onSubmit={(event) => {
                event.preventDefault();
                setBusy(true);
                router.post(
                    route("marketing.plan"),
                    {
                        goal,
                        note: note.trim() === "" ? null : note.trim(),
                        budget: budget.trim() === "" ? null : Number(budget),
                    },
                    {
                        preserveScroll: true,
                        onSuccess: onDone,
                        onFinish: () => setBusy(false),
                    },
                );
            }}
        >
            <fieldset>
                <legend className="mb-2 text-callout text-pretty text-fg-2">
                    {t("What do you want right now?")}
                </legend>
                <div className="flex flex-wrap gap-2">
                    {Object.keys(GOALS)
                        .filter((key) => plan.goals.includes(key))
                        .map((key) => (
                            <button
                                key={key}
                                type="button"
                                aria-pressed={goal === key}
                                onClick={() => setGoal(key)}
                                className={cn(
                                    "pressable min-h-11 rounded-lg border px-3.5 py-2 text-callout text-pretty transition-colors duration-150",
                                    goal === key
                                        ? "border-accent bg-accent-soft font-semibold text-accent"
                                        : "border-transparent bg-surface-2 text-fg-2 hover:text-fg",
                                )}
                            >
                                {t(GOALS[key])}
                            </button>
                        ))}
                </div>
            </fieldset>

            {goal !== null && (
                <>
                    <TextArea
                        label={t("Your target, in your own words (optional)")}
                        rows={2}
                        maxLength={NOTE_LIMIT}
                        value={note}
                        onChange={(event) => setNote(event.target.value)}
                        placeholder={t("For example: 20 orders before New Year")}
                        error={errors?.note}
                    />
                    <TextField
                        label={t("Monthly ad budget (optional)")}
                        type="number"
                        inputMode="numeric"
                        min={0}
                        step={1}
                        value={budget}
                        onChange={(event) => setBudget(event.target.value)}
                        {...moneyField}
                        error={errors?.budget}
                    />
                    <div className="flex flex-wrap gap-2">
                        <Button type="submit" loading={busy}>
                            {t("Make my plan")}
                        </Button>
                        {onCancel && (
                            <Button
                                type="button"
                                variant="ghost"
                                disabled={busy}
                                onClick={onCancel}
                            >
                                {t("Cancel")}
                            </Button>
                        )}
                    </div>
                </>
            )}
        </form>
    );
}

/** One method: why it fits this shop, what to do, the text to send, and the button that starts it. */
function Play({
    play,
    number,
}: {
    play: GoalPlanData["plays"][number];
    number: number;
}) {
    const t = useT();
    const [copied, setCopied] = useState(false);

    return (
        <li className="flex min-w-0 flex-col gap-3 rounded-xl bg-surface p-4 shadow-card sm:p-5">
            <div>
                <h3 className="text-headline text-pretty text-fg">
                    {number}. {play.title}
                </h3>
                <p className="mt-1 text-footnote text-pretty text-fg-2">
                    {play.why}
                </p>
            </div>
            <details className="group" open={number === 1}>
                <summary className="pressable flex min-h-9 cursor-pointer list-none items-center gap-1.5 text-footnote font-semibold text-fg-2 [&::-webkit-details-marker]:hidden">
                    <ChevronDown
                        className="size-4 transition-transform duration-150 group-open:rotate-180"
                        aria-hidden="true"
                    />
                    {t("Steps and ready text")}
                </summary>
                <div className="mt-2 flex flex-col gap-3">
            <ul className="flex list-disc flex-col gap-1 pl-4 text-footnote text-pretty text-fg marker:text-fg-3">
                {play.steps.map((step) => (
                    <li key={step}>{step}</li>
                ))}
            </ul>
            <div className="rounded-lg bg-surface-2 p-3">
                <p className="text-footnote text-pretty text-fg">
                    {play.message}
                </p>
                <button
                    type="button"
                    className="pressable mt-2 flex min-h-8 items-center gap-1.5 text-footnote font-semibold text-accent"
                    onClick={() => {
                        void navigator.clipboard
                            .writeText(play.message)
                            .then(() => {
                                setCopied(true);
                                window.setTimeout(() => setCopied(false), 2000);
                            });
                    }}
                >
                    {copied ? (
                        <Check className="size-4" aria-hidden="true" />
                    ) : (
                        <Copy className="size-4" aria-hidden="true" />
                    )}
                    <span aria-live="polite">
                        {copied ? t("Copied") : t("Copy the text")}
                    </span>
                </button>
            </div>
                </div>
            </details>
            <LinkButton
                href={play.action.href}
                size="sm"
                variant="secondary"
                className="self-start"
            >
                {play.action.label}
            </LinkButton>
        </li>
    );
}
