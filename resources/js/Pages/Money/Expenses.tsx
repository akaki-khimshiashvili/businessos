import { InfiniteScroll, router, useForm } from "@inertiajs/react";
import {
    BellRing,
    CalendarClock,
    Check,
    Plus,
    Receipt,
    Repeat,
    Wallet,
} from "lucide-react";
import {
    Fragment,
    useMemo,
    useState,
    type FormEvent,
    type ReactNode,
} from "react";
import { PageHeader } from "@/Components/PageHeader";
import { Button } from "@/Components/ui/Button";
import { EmptyState } from "@/Components/ui/EmptyState";
import {
    Ambient,
    GlassPanel,
    GlossIcon,
    type GlossTone,
} from "@/Components/ui/Glass";
import { SegmentedControl } from "@/Components/ui/SegmentedControl";
import { Select } from "@/Components/ui/Select";
import { Sheet } from "@/Components/ui/Sheet";
import { Spinner } from "@/Components/ui/Spinner";
import { TextField } from "@/Components/ui/TextField";
import { cn } from "@/lib/cn";
import {
    CATEGORIES,
    CATEGORY_ORDER,
    FREQUENCIES,
    daysBetween,
    firstDueFrom,
    nextDate,
    parseDate,
    type ExpenseCategory,
    type ExpenseFrequency,
} from "@/lib/finance";
import { useLocale, useT } from "@/lib/i18n";
import { formatGel, parseGel } from "@/lib/money";
import { dueText } from "./Index";

interface Schedule {
    id: number;
    name: string;
    category: ExpenseCategory;
    amount: number;
    amountInput: string;
    frequency: ExpenseFrequency;
    monthlyAmount: number;
    startsOn: string;
    endsOn: string | null;
    nextDueOn: string;
    nextDueLabel: string;
    daysLeft: number;
    isActive: boolean;
    note: string | null;
}

interface Upcoming {
    scheduleId: number;
    name: string;
    category: ExpenseCategory;
    amount: number;
    iso: string;
    date: string;
    daysLeft: number;
}

interface HistoryItem {
    id: number;
    date: string;
    iso: string;
    month: string;
    category: ExpenseCategory;
    amount: number;
    amountInput: string;
    note: string | null;
    fromSchedule: boolean;
}

interface Props {
    summary: {
        spentThisMonth: number;
        spentLastMonth: number;
        monthlyFixed: number;
        yearlyFixed: number;
        dueNext30Days: number;
        overdue: number;
        monthName: string;
    };
    next: Upcoming | null;
    upcoming: Upcoming[];
    schedules: Schedule[];
    byCategory: { category: ExpenseCategory; amount: number }[];
    history: { data: HistoryItem[] };
    today: string;
}

type SheetState =
    | { kind: "new" }
    | { kind: "expense"; expense: HistoryItem }
    | { kind: "schedule"; schedule: Schedule }
    | null;

export default function Expenses({
    summary,
    next,
    upcoming,
    schedules,
    byCategory,
    history,
    today,
}: Props) {
    const t = useT();
    const locale = useLocale();
    const gel = (tetri: number) => formatGel(tetri, locale);
    const [sheet, setSheet] = useState<SheetState>(null);
    const [paying, setPaying] = useState<number | null>(null);

    const schedulesById = useMemo(
        () => new Map(schedules.map((schedule) => [schedule.id, schedule])),
        [schedules],
    );
    const monthChange =
        summary.spentLastMonth > 0
            ? Math.round(
                  ((summary.spentThisMonth - summary.spentLastMonth) /
                      summary.spentLastMonth) *
                      100,
              )
            : null;

    const markPaid = (scheduleId: number) => {
        setPaying(scheduleId);
        router.post(
            route("money.recurring.paid", scheduleId),
            {},
            { preserveScroll: true, onFinish: () => setPaying(null) },
        );
    };

    const isEmpty = schedules.length === 0 && history.data.length === 0;

    return (
        <>
            <Ambient />
            <PageHeader
                back={{ href: route("money.index"), label: t("Money") }}
                title={t("Expenses")}
                actions={
                    <Button
                        size="sm"
                        onClick={() => setSheet({ kind: "new" })}
                        icon={<Plus className="size-4" strokeWidth={2.5} />}
                    >
                        {t("Add")}
                    </Button>
                }
            />

            {isEmpty ? (
                <EmptyState
                    icon={<Receipt />}
                    title={t("No expenses yet")}
                    description={t(
                        "Add rent, salaries, ads and other costs. Repeating ones remind you when the next payment is due.",
                    )}
                    action={
                        <Button
                            onClick={() => setSheet({ kind: "new" })}
                            icon={<Plus className="size-4.5" />}
                        >
                            {t("Add expense")}
                        </Button>
                    }
                />
            ) : (
                <div className="flex flex-col gap-7">
                    <div className="grid grid-cols-2 gap-3 max-[359px]:grid-cols-1 sm:gap-5 lg:grid-cols-4">
                        <SummaryTile
                            tone="steel"
                            icon={<Wallet />}
                            label={t("Spent in :month", {
                                month: summary.monthName,
                            })}
                            value={formatGel(summary.spentThisMonth, locale, {
                                whole: true,
                            })}
                            hint={
                                monthChange === null
                                    ? undefined
                                    : t(":sign:percent% vs last month", {
                                          sign: monthChange >= 0 ? "+" : "−",
                                          percent: Math.abs(monthChange),
                                      })
                            }
                        />
                        <SummaryTile
                            tone="blue"
                            icon={<Repeat />}
                            label={t("Fixed costs a month")}
                            value={formatGel(summary.monthlyFixed, locale, {
                                whole: true,
                            })}
                            hint={t(":amount a year", {
                                amount: gel(summary.yearlyFixed),
                            })}
                        />
                        <SummaryTile
                            tone="amber"
                            icon={<CalendarClock />}
                            label={t("Due in the next 30 days")}
                            value={formatGel(summary.dueNext30Days, locale, {
                                whole: true,
                            })}
                            hint={
                                summary.overdue > 0
                                    ? t(":count overdue", {
                                          count: summary.overdue,
                                      })
                                    : t("Nothing overdue")
                            }
                            hintTone={
                                summary.overdue > 0
                                    ? "text-danger font-semibold"
                                    : undefined
                            }
                        />
                        {next ? (
                            <GlassPanel
                                className={cn(
                                    "justify-between gap-4 max-sm:gap-3 max-sm:p-4",
                                    next.daysLeft < 0 &&
                                        "ring-2 ring-danger/50",
                                )}
                            >
                                <div className="flex flex-col items-start gap-1.5 sm:flex-row sm:items-center sm:gap-2.5">
                                    <GlossIcon
                                        tone={
                                            next.daysLeft < 0 ? "rose" : "green"
                                        }
                                        size="sm"
                                    >
                                        <BellRing />
                                    </GlossIcon>
                                    <h2 className="text-footnote font-semibold text-fg-2">
                                        {t("Next payment")}
                                    </h2>
                                </div>
                                <div>
                                    <p className="line-clamp-2 text-callout font-medium text-fg">
                                        {next.name}
                                    </p>
                                    <p className="text-title leading-tight text-fg tabular-nums">
                                        {gel(next.amount)}
                                    </p>
                                    <p
                                        className={cn(
                                            "text-footnote",
                                            next.daysLeft < 0
                                                ? "font-semibold text-danger"
                                                : "text-fg-2",
                                        )}
                                    >
                                        {dueText(t, next.daysLeft, next.date)}
                                    </p>
                                </div>
                            </GlassPanel>
                        ) : (
                            <SummaryTile
                                tone="green"
                                icon={<BellRing />}
                                label={t("Next payment")}
                                value="—"
                                hint={t("No repeating costs yet")}
                            />
                        )}
                    </div>

                    {/* Wide screens: what to pay and what repeats on the left, where it went and the history on the right. */}
                    <div className="grid grid-cols-1 gap-8 xl:grid-cols-12 xl:items-start">
                        <div className="flex flex-col gap-7 xl:col-span-7">
                            {upcoming.length > 0 && (
                                <Section
                                    title={t("Coming up")}
                                    footer={t(
                                        "Tap “Paid” when you pay: it is saved as an expense and the next date is set.",
                                    )}
                                >
                                    {upcoming.map((item) => {
                                        const schedule = schedulesById.get(
                                            item.scheduleId,
                                        );
                                        const payable =
                                            schedule?.nextDueOn === item.iso;

                                        return (
                                            <div
                                                key={`${item.scheduleId}-${item.iso}`}
                                                className="flex min-h-16 items-center gap-3 px-4 py-2.5"
                                            >
                                                <CategoryIcon
                                                    category={item.category}
                                                />
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        schedule &&
                                                        setSheet({
                                                            kind: "schedule",
                                                            schedule,
                                                        })
                                                    }
                                                    className="flex min-w-0 flex-1 flex-col text-left"
                                                >
                                                    <span className="line-clamp-2 text-callout text-fg">
                                                        {item.name}
                                                    </span>
                                                    <span
                                                        className={cn(
                                                            "text-footnote",
                                                            item.daysLeft < 0
                                                                ? "font-semibold text-danger"
                                                                : item.daysLeft <=
                                                                    3
                                                                  ? "text-warning"
                                                                  : "text-fg-3",
                                                        )}
                                                    >
                                                        {dueText(
                                                            t,
                                                            item.daysLeft,
                                                            item.date,
                                                        )}
                                                    </span>
                                                </button>
                                                <span className="shrink-0 text-callout font-semibold text-fg tabular-nums">
                                                    {gel(item.amount)}
                                                </span>
                                                {/* Round ✓ on phones so long labels never squeeze the name; full label from sm up. */}
                                                {payable ? (
                                                    <Button
                                                        size="sm"
                                                        variant={
                                                            item.daysLeft <= 0
                                                                ? "primary"
                                                                : "secondary"
                                                        }
                                                        loading={
                                                            paying ===
                                                            item.scheduleId
                                                        }
                                                        onClick={() =>
                                                            markPaid(
                                                                item.scheduleId,
                                                            )
                                                        }
                                                        icon={
                                                            <Check className="size-4.5" />
                                                        }
                                                        aria-label={t("Paid")}
                                                        className="max-sm:size-11 max-sm:rounded-full max-sm:px-0"
                                                    >
                                                        <span className="max-sm:hidden">
                                                            {t("Paid")}
                                                        </span>
                                                    </Button>
                                                ) : (
                                                    <span
                                                        className="w-11 shrink-0 sm:w-28"
                                                        aria-hidden="true"
                                                    />
                                                )}
                                            </div>
                                        );
                                    })}
                                </Section>
                            )}

                            <Section title={t("Repeating costs")}>
                                {schedules.length === 0 ? (
                                    <p className="px-4 py-4 text-footnote text-fg-3">
                                        {t(
                                            "Rent, salaries, ads budgets… add them once and see every next payment here.",
                                        )}
                                    </p>
                                ) : (
                                    schedules.map((schedule) => (
                                        <button
                                            key={schedule.id}
                                            type="button"
                                            onClick={() =>
                                                setSheet({
                                                    kind: "schedule",
                                                    schedule,
                                                })
                                            }
                                            className={cn(
                                                "flex min-h-16 w-full items-center gap-3 px-4 py-2.5 text-left transition-colors duration-100 hover:bg-surface-2/60 active:bg-surface-2",
                                                !schedule.isActive &&
                                                    "opacity-55",
                                            )}
                                        >
                                            <CategoryIcon
                                                category={schedule.category}
                                            />
                                            <span className="flex min-w-0 flex-1 flex-col">
                                                <span className="line-clamp-2 text-callout text-fg">
                                                    {schedule.name}
                                                </span>
                                                <span className="line-clamp-2 text-footnote text-fg-3">
                                                    {schedule.isActive
                                                        ? t(
                                                              ":frequency · next :date",
                                                              {
                                                                  frequency: t(
                                                                      FREQUENCIES[
                                                                          schedule
                                                                              .frequency
                                                                      ].label,
                                                                  ),
                                                                  date: schedule.nextDueLabel,
                                                              },
                                                          )
                                                        : t("Ended")}
                                                </span>
                                            </span>
                                            <span className="flex flex-col items-end">
                                                <span className="text-callout font-semibold text-fg tabular-nums">
                                                    {gel(schedule.amount)}
                                                </span>
                                                {schedule.frequency !==
                                                    "monthly" &&
                                                    schedule.isActive && (
                                                        <span className="text-caption text-fg-3 tabular-nums">
                                                            ≈{" "}
                                                            {t(
                                                                ":amount / month",
                                                                {
                                                                    amount: gel(
                                                                        schedule.monthlyAmount,
                                                                    ),
                                                                },
                                                            )}
                                                        </span>
                                                    )}
                                            </span>
                                        </button>
                                    ))
                                )}
                            </Section>
                        </div>

                        <div className="flex flex-col gap-7 xl:col-span-5">
                            <Section
                                title={t("Spending in :month by category", {
                                    month: summary.monthName,
                                })}
                            >
                                {byCategory.length === 0 ? (
                                    <p className="px-4 py-4 text-footnote text-fg-3">
                                        {t("Nothing spent this month yet.")}
                                    </p>
                                ) : (
                                    <div className="flex flex-col gap-3 p-4">
                                        {byCategory.map((row) => (
                                            <div
                                                key={row.category}
                                                className="flex flex-col gap-1.5"
                                            >
                                                <div className="flex items-baseline justify-between gap-3 text-footnote">
                                                    <span className="text-fg">
                                                        {t(
                                                            CATEGORIES[
                                                                row.category
                                                            ].label,
                                                        )}
                                                    </span>
                                                    <span className="font-semibold text-fg tabular-nums">
                                                        {gel(row.amount)}
                                                    </span>
                                                </div>
                                                <div className="glass-well h-2 overflow-hidden rounded-full">
                                                    <div
                                                        className="h-full rounded-full bg-chart-revenue"
                                                        style={{
                                                            width: `${Math.max(2, (row.amount / byCategory[0].amount) * 100)}%`,
                                                        }}
                                                    />
                                                </div>
                                            </div>
                                        ))}
                                    </div>
                                )}
                            </Section>

                            <section className="flex flex-col gap-2">
                                <h2 className="px-4 text-footnote font-semibold text-fg-2">
                                    {t("History")}
                                </h2>
                                <InfiniteScroll
                                    data="history"
                                    buffer={400}
                                    itemsElement="#expense-rows"
                                    className="glass overflow-hidden rounded-3xl"
                                    loading={() => (
                                        <div className="flex justify-center border-t border-separator py-4 text-fg-3">
                                            <Spinner />
                                        </div>
                                    )}
                                >
                                    <div id="expense-rows">
                                        {history.data.map((item, index) => (
                                            <Fragment key={item.id}>
                                                {(index === 0 ||
                                                    history.data[index - 1]
                                                        .month !==
                                                        item.month) && (
                                                    <div
                                                        className={cn(
                                                            "bg-surface-2/50 px-4 py-1.5 text-footnote font-semibold text-fg-2 capitalize",
                                                            index > 0 &&
                                                                "border-t border-separator",
                                                        )}
                                                    >
                                                        {item.month}
                                                    </div>
                                                )}
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        setSheet({
                                                            kind: "expense",
                                                            expense: item,
                                                        })
                                                    }
                                                    className="flex min-h-14 w-full items-center gap-3 border-t border-separator px-4 py-2 text-left transition-colors duration-100 first:border-t-0 hover:bg-surface-2/60 active:bg-surface-2"
                                                >
                                                    <CategoryIcon
                                                        category={item.category}
                                                    />
                                                    <span className="flex min-w-0 flex-1 flex-col">
                                                        <span className="flex items-center gap-1.5 text-callout text-pretty text-fg">
                                                            {item.note ??
                                                                t(
                                                                    CATEGORIES[
                                                                        item
                                                                            .category
                                                                    ].label,
                                                                )}
                                                            {item.fromSchedule && (
                                                                <Repeat
                                                                    className="size-3.5 shrink-0 text-fg-3"
                                                                    aria-label={t(
                                                                        "Repeating",
                                                                    )}
                                                                />
                                                            )}
                                                        </span>
                                                        <span className="text-footnote text-fg-3">
                                                            {item.date}
                                                        </span>
                                                    </span>
                                                    <span className="text-callout font-semibold text-fg tabular-nums">
                                                        {gel(item.amount)}
                                                    </span>
                                                </button>
                                            </Fragment>
                                        ))}
                                    </div>
                                </InfiniteScroll>
                            </section>
                        </div>
                    </div>
                </div>
            )}

            <ExpenseSheet
                state={sheet}
                today={today}
                onClose={() => setSheet(null)}
            />
        </>
    );
}

function Section({
    title,
    footer,
    children,
}: {
    title: string;
    footer?: string;
    children: ReactNode;
}) {
    return (
        <section className="flex flex-col gap-2">
            <h2 className="px-4 text-footnote font-semibold text-fg-2">
                {title}
            </h2>
            <div className="glass overflow-hidden rounded-3xl [&>*+*]:border-t [&>*+*]:border-separator">
                {children}
            </div>
            {footer && <p className="px-4 text-footnote text-fg-3">{footer}</p>}
        </section>
    );
}

function SummaryTile({
    tone,
    icon,
    label,
    value,
    hint,
    hintTone,
}: {
    tone: GlossTone;
    icon: ReactNode;
    label: string;
    value: string;
    hint?: string;
    hintTone?: string;
}) {
    return (
        <GlassPanel className="justify-between gap-4 max-sm:gap-3 max-sm:p-3.5">
            {/* Phones: icon above the label so long Georgian labels get the full tile width. */}
            <div className="flex flex-col items-start gap-1.5 sm:flex-row sm:items-center sm:gap-2.5">
                <GlossIcon tone={tone} size="sm">
                    {icon}
                </GlossIcon>
                <h2 className="min-w-0 text-footnote font-semibold text-fg-2">
                    {label}
                </h2>
            </div>
            <div>
                <p className="text-title leading-tight text-fg tabular-nums xl:text-[1.625rem]">
                    {value}
                </p>
                {hint && (
                    <p
                        className={cn(
                            "mt-0.5 text-footnote text-fg-3 max-sm:text-caption",
                            hintTone,
                        )}
                    >
                        {hint}
                    </p>
                )}
            </div>
        </GlassPanel>
    );
}

function CategoryIcon({ category }: { category: ExpenseCategory }) {
    const meta = CATEGORIES[category];
    const Icon = meta.icon;

    return (
        <span
            className={cn(
                "flex size-9 shrink-0 items-center justify-center rounded-[10px] text-white",
                meta.tint,
            )}
            aria-hidden="true"
        >
            <Icon className="size-[18px]" />
        </span>
    );
}

/* ------------------------------------------------------------------ */

type Mode = "once" | "repeat";

interface FormShape {
    mode: Mode;
    amount: string;
    category: ExpenseCategory;
    date: string;
    note: string;
    name: string;
    frequency: ExpenseFrequency;
    starts_on: string;
    ends_on: string;
}

function initialForm(state: SheetState, today: string): FormShape {
    const blank: FormShape = {
        mode: "once",
        amount: "",
        category: "ads",
        date: today,
        note: "",
        name: "",
        frequency: "monthly",
        starts_on: today,
        ends_on: "",
    };

    if (state?.kind === "expense") {
        return {
            ...blank,
            amount: state.expense.amountInput,
            category: state.expense.category,
            date: state.expense.iso,
            note: state.expense.note ?? "",
        };
    }

    if (state?.kind === "schedule") {
        const s = state.schedule;

        return {
            ...blank,
            mode: "repeat",
            amount: s.amountInput,
            category: s.category,
            name: s.name,
            frequency: s.frequency,
            starts_on: s.startsOn,
            ends_on: s.endsOn ?? "",
            note: s.note ?? "",
        };
    }

    return blank;
}

function ExpenseSheet({
    state,
    today,
    onClose,
}: {
    state: SheetState;
    today: string;
    onClose: () => void;
}) {
    const t = useT();
    const title =
        state?.kind === "schedule"
            ? t("Repeating cost")
            : state?.kind === "expense"
              ? t("Edit expense")
              : t("New expense");

    return (
        <Sheet
            open={state !== null}
            onOpenChange={(open) => !open && onClose()}
            title={title}
        >
            {state && (
                <ExpenseForm
                    key={
                        state.kind === "new"
                            ? "new"
                            : state.kind === "expense"
                              ? `e${state.expense.id}`
                              : `s${state.schedule.id}`
                    }
                    state={state}
                    today={today}
                    onDone={onClose}
                />
            )}
        </Sheet>
    );
}

function ExpenseForm({
    state,
    today,
    onDone,
}: {
    state: NonNullable<SheetState>;
    today: string;
    onDone: () => void;
}) {
    const t = useT();
    const locale = useLocale();
    const form = useForm<FormShape>(initialForm(state, today));
    const errors = form.errors as Record<string, string | undefined>;
    const isNew = state.kind === "new";
    const repeat = form.data.mode === "repeat";

    const preview = useMemo(() => {
        const amount = parseGel(form.data.amount);

        if (!repeat || amount === null) {
            return null;
        }

        const first = firstDueFrom(
            form.data.starts_on,
            form.data.frequency,
            today,
        );
        const end = form.data.ends_on ? parseDate(form.data.ends_on) : null;
        const now = parseDate(today);
        const monthly = Math.round(
            amount * FREQUENCIES[form.data.frequency].monthlyFactor,
        );
        const start = parseDate(form.data.starts_on);
        const after =
            first && start
                ? nextDate(first, form.data.frequency, start.getDate())
                : null;

        return {
            next: first && (!end || first <= end) ? first : null,
            after: after && (!end || after <= end) ? after : null,
            daysLeft: first && now ? daysBetween(now, first) : null,
            monthly,
            yearly: monthly * 12,
        };
    }, [
        repeat,
        form.data.amount,
        form.data.starts_on,
        form.data.frequency,
        form.data.ends_on,
        today,
    ]);

    const submit = (event: FormEvent) => {
        event.preventDefault();
        const options = { preserveScroll: true, onSuccess: onDone };

        form.transform((data) =>
            data.mode === "repeat"
                ? {
                      name: data.name,
                      amount: data.amount,
                      category: data.category,
                      frequency: data.frequency,
                      starts_on: data.starts_on,
                      ends_on: data.ends_on,
                      note: data.note,
                  }
                : {
                      amount: data.amount,
                      category: data.category,
                      date: data.date,
                      note: data.note,
                  },
        );

        if (state.kind === "schedule") {
            form.put(
                route("money.recurring.update", state.schedule.id),
                options,
            );
        } else if (state.kind === "expense") {
            form.put(route("money.expenses.update", state.expense.id), options);
        } else {
            form.post(
                repeat
                    ? route("money.recurring.store")
                    : route("money.expenses.store"),
                options,
            );
        }
    };

    const remove = () => {
        const name =
            state.kind === "schedule"
                ? state.schedule.name
                : state.kind === "expense"
                  ? (state.expense.note ?? t("this expense"))
                  : "";

        if (
            !window.confirm(t("Delete :name? This cannot be undone.", { name }))
        ) {
            return;
        }

        const url =
            state.kind === "schedule"
                ? route("money.recurring.destroy", state.schedule.id)
                : state.kind === "expense"
                  ? route("money.expenses.destroy", state.expense.id)
                  : null;

        if (url) {
            router.delete(url, { preserveScroll: true, onSuccess: onDone });
        }
    };

    const scheduleAction = (action: "paid" | "skip") => {
        if (state.kind !== "schedule") {
            return;
        }

        router.post(
            route(
                action === "paid"
                    ? "money.recurring.paid"
                    : "money.recurring.skip",
                state.schedule.id,
            ),
            {},
            { preserveScroll: true, onSuccess: onDone },
        );
    };

    const formatDate = (date: Date) =>
        `${String(date.getDate()).padStart(2, "0")}.${String(date.getMonth() + 1).padStart(2, "0")}.${date.getFullYear()}`;

    return (
        <form onSubmit={submit} className="flex flex-col gap-5 pt-2" noValidate>
            {isNew && (
                <SegmentedControl<Mode>
                    label={t("Type")}
                    value={form.data.mode}
                    onChange={(mode) => {
                        form.setData("mode", mode);
                        form.clearErrors();
                    }}
                    options={[
                        {
                            value: "once",
                            label: (
                                <>
                                    <Receipt />
                                    {t("One-time")}
                                </>
                            ),
                        },
                        {
                            value: "repeat",
                            label: (
                                <>
                                    <Repeat />
                                    {t("Repeats")}
                                </>
                            ),
                        },
                    ]}
                />
            )}

            {repeat && (
                <TextField
                    label={t("What is it?")}
                    value={form.data.name}
                    onChange={(e) => form.setData("name", e.target.value)}
                    error={errors.name}
                    placeholder={t("e.g. Warehouse rent")}
                    autoFocus={isNew}
                />
            )}

            <TextField
                label={repeat ? t("Amount each time") : t("Amount")}
                inputMode="decimal"
                value={form.data.amount}
                onChange={(e) => form.setData("amount", e.target.value)}
                error={errors.amount}
                placeholder="0"
                autoFocus={isNew && !repeat}
                trailing={
                    <span
                        className="pr-4 text-body text-fg-3"
                        aria-hidden="true"
                    >
                        ₾
                    </span>
                }
                className="[&_input]:text-title [&_input]:font-semibold"
            />

            <fieldset className="flex flex-col gap-1.5">
                <legend className="mb-1.5 px-1 text-footnote font-medium text-fg-2">
                    {t("Category")}
                </legend>
                <div className="grid grid-cols-3 gap-2">
                    {CATEGORY_ORDER.map((category) => {
                        const meta = CATEGORIES[category];
                        const Icon = meta.icon;
                        const selected = form.data.category === category;

                        return (
                            <button
                                key={category}
                                type="button"
                                role="radio"
                                aria-checked={selected}
                                onClick={() =>
                                    form.setData("category", category)
                                }
                                className={cn(
                                    "pressable flex min-h-16 flex-col items-center justify-center gap-1 rounded-xl border px-1 py-2 text-caption font-medium",
                                    selected
                                        ? "border-accent bg-accent-soft text-accent"
                                        : "border-transparent bg-surface-2 text-fg-2 hover:text-fg",
                                )}
                            >
                                <span
                                    className={cn(
                                        "flex size-7 items-center justify-center rounded-lg text-white",
                                        meta.tint,
                                    )}
                                >
                                    <Icon className="size-4" />
                                </span>
                                <span className="text-center leading-tight">
                                    {t(meta.label)}
                                </span>
                            </button>
                        );
                    })}
                </div>
                {errors.category && (
                    <p className="px-1 text-footnote text-danger">
                        {errors.category}
                    </p>
                )}
            </fieldset>

            {repeat ? (
                <>
                    <Select
                        label={t("How often")}
                        value={form.data.frequency}
                        onChange={(e) =>
                            form.setData(
                                "frequency",
                                e.target.value as ExpenseFrequency,
                            )
                        }
                        error={errors.frequency}
                    >
                        {(Object.keys(FREQUENCIES) as ExpenseFrequency[]).map(
                            (frequency) => (
                                <option key={frequency} value={frequency}>
                                    {t(FREQUENCIES[frequency].label)}
                                </option>
                            ),
                        )}
                    </Select>
                    <div className="grid grid-cols-2 gap-3">
                        <TextField
                            label={t("First payment")}
                            type="date"
                            value={form.data.starts_on}
                            onChange={(e) =>
                                form.setData("starts_on", e.target.value)
                            }
                            error={errors.starts_on}
                        />
                        <TextField
                            label={t("Ends (optional)")}
                            type="date"
                            value={form.data.ends_on}
                            min={form.data.starts_on}
                            onChange={(e) =>
                                form.setData("ends_on", e.target.value)
                            }
                            error={errors.ends_on}
                        />
                    </div>

                    {preview && (
                        <div
                            className="enter-fade grid grid-cols-3 gap-2 rounded-2xl bg-accent-soft p-3 text-center"
                            aria-live="polite"
                        >
                            <PreviewCell
                                label={t("Next payment")}
                                value={
                                    preview.next
                                        ? formatDate(preview.next)
                                        : "—"
                                }
                                hint={
                                    preview.daysLeft !== null && preview.next
                                        ? preview.daysLeft === 0
                                            ? t("today")
                                            : t("in :count days", {
                                                  count: preview.daysLeft,
                                              })
                                        : undefined
                                }
                            />
                            <PreviewCell
                                label={t("Per month")}
                                value={`≈ ${formatGel(preview.monthly, locale)}`}
                                hint={
                                    preview.after
                                        ? t("then :date", {
                                              date: formatDate(preview.after),
                                          })
                                        : undefined
                                }
                            />
                            <PreviewCell
                                label={t("Per year")}
                                value={formatGel(preview.yearly, locale)}
                            />
                        </div>
                    )}
                </>
            ) : (
                <TextField
                    label={t("Date")}
                    type="date"
                    value={form.data.date}
                    onChange={(e) => form.setData("date", e.target.value)}
                    error={errors.date}
                />
            )}

            <TextField
                label={t("Note (optional)")}
                value={form.data.note}
                onChange={(e) => form.setData("note", e.target.value)}
                error={errors.note}
                placeholder={repeat ? undefined : t("e.g. Boxes and tape")}
            />

            <Button type="submit" fullWidth loading={form.processing}>
                {isNew ? t("Save") : t("Save changes")}
            </Button>

            {state.kind === "schedule" && state.schedule.isActive && (
                <div className="grid grid-cols-2 gap-3">
                    <Button
                        variant="secondary"
                        onClick={() => scheduleAction("paid")}
                        icon={<Check className="size-4.5" />}
                    >
                        {t("Mark paid")}
                    </Button>
                    <Button
                        variant="secondary"
                        onClick={() => scheduleAction("skip")}
                    >
                        {t("Skip this one")}
                    </Button>
                </div>
            )}

            {!isNew && (
                <Button
                    variant="ghost"
                    onClick={remove}
                    className="text-danger hover:bg-danger-soft"
                >
                    {state.kind === "schedule"
                        ? t("Delete repeating cost")
                        : t("Delete expense")}
                </Button>
            )}
        </form>
    );
}

function PreviewCell({
    label,
    value,
    hint,
}: {
    label: string;
    value: string;
    hint?: string;
}) {
    return (
        <div className="flex flex-col gap-0.5">
            <span className="text-caption text-fg-2">{label}</span>
            <span className="text-callout font-semibold text-fg tabular-nums">
                {value}
            </span>
            {hint && <span className="text-caption text-fg-3">{hint}</span>}
        </div>
    );
}
