import { Link, router } from "@inertiajs/react";
import { BarChart3, CalendarPlus, ChevronLeft, ChevronRight, CircleHelp, Clock, Landmark, Receipt, UserRound, UserX, Users } from "lucide-react";
import type { ReactNode } from "react";
import { RevenueChart } from "@/Components/charts/RevenueChart";
import { Notice } from "@/Components/clinic/shared";
import { Page } from "@/Components/Page";
import { PageHeader } from "@/Components/PageHeader";
import { LinkButton } from "@/Components/ui/Button";
import { Ambient, GLOSS, GlassPanel, PanelHeader } from "@/Components/ui/Glass";
import { MenuSelect } from "@/Components/ui/MenuSelect";
import { SegmentedControl } from "@/Components/ui/SegmentedControl";
import { cn } from "@/lib/cn";
import { longDate } from "@/lib/clinic";
import { categoryLabel, type ExpenseCategory } from "@/lib/finance";
import { useLocale, useT } from "@/lib/i18n";
import { formatMoney } from "@/lib/money";
import { useServiceIcon } from "@/lib/shop";
import { BreakdownRow, Delta, HBars, MarginBar, Metric, NextPayment, PeriodButton } from "./Index";

type Range = "week" | "month" | "year";

interface VisitRow {
    id: number;
    patientName: string;
    serviceName: string | null;
    doctorName: string | null;
    date: string;
    time: string;
    price: number | null;
}

interface DoctorRow {
    id: number;
    name: string;
    specialty: string | null;
    photoUrl: string | null;
    isActive: boolean;
    isMe: boolean;
    income: number;
    visits: number;
    noShows: number;
    noShowLoss: number;
    costs: number;
    left: number;
}

interface Report {
    range: Range;
    offset: number;
    label: string;
    isCurrent: boolean;
    summary: {
        income: number;
        visits: number;
        averageVisit: number;
        noShows: number;
        noShowLoss: number;
        noShowRate: number;
        cancelled: number;
        /** Past visits nobody marked as done or missed: not income yet. */
        unmarked: number;
        unmarkedAmount: number;
        /** Booked and still to come in the period. */
        expected: number;
        expectedVisits: number;
        withoutPrice: number;
        /** Null for someone who may not see costs (a doctor's own page). */
        expenses: number | null;
        profit: number | null;
    };
    previous: { income: number; visits: number; noShowLoss: number; profit: number | null };
    today: { income: number; visits: number; expected: number };
    series: { key: string; label: string; income: number; visits: number; isFuture: boolean }[];
    services: { name: string | null; visits: number; income: number }[];
    doctors: DoctorRow[] | null;
    sharedCosts: number | null;
    expensesByCategory: { category: ExpenseCategory; amount: number }[] | null;
    fixedCosts: { monthly: number; next: { name: string; amount: number; date: string; daysLeft: number } | null } | null;
    unmarkedVisits: VisitRow[];
    noShowVisits: VisitRow[];
}

interface BookingStats {
    today: number;
    week: number;
    /** Made by the same moment of last week. */
    weekBefore: number;
    month: number;
    monthBefore: number;
    monthCancelled: number;
    sources: { source: "assistant" | "online" | "staff"; week: number; month: number; value: number }[];
}

const SOURCES = { assistant: "AI assistant", online: "Website", staff: "Your team" } as const;

interface Props {
    report: Report;
    /** Bookings made lately, by the day they were made; not tied to the chosen period. */
    bookings: BookingStats;
    /** The whole business, one doctor (seen by the owner), or the signed-in person's own numbers. */
    scope: { kind: "business" | "doctor" | "mine"; doctor: { id: number; name: string; specialty: string | null; photoUrl: string | null } | null };
    /** Whose page can be opened from here; empty for a doctor. */
    people: { id: number; name: string; isMe: boolean }[];
}

/**
 * The finances of a business that takes bookings: all of it, one doctor's, or a doctor's own page. Income is counted
 * from visits marked as done; costs and profit only reach those who may see them.
 */
export default function MoneyBookings({ report, bookings, scope, people }: Props) {
    const t = useT();
    const locale = useLocale();
    const ServiceIcon = useServiceIcon();
    const gel = (amount: number) => formatMoney(amount, locale);
    const { summary, previous } = report;
    const isBusiness = scope.kind === "business";
    const profit = summary.profit;
    const showsCosts = profit !== null && summary.expenses !== null;

    const go = (range: Range, offset: number) => {
        const url = scope.kind === "doctor" && scope.doctor ? route("money.doctor", scope.doctor.id) : route(isBusiness ? "money.index" : "money.mine");
        router.get(url, { range, offset }, { preserveScroll: true, preserveState: true, replace: true, only: ["report"] });
    };

    const openPerson = (value: string) => {
        const period = { range: report.range, offset: report.offset };
        const person = people.find((one) => String(one.id) === value);
        router.get(person ? (person.isMe ? route("money.mine") : route("money.doctor", person.id)) : route("money.index"), period, { preserveScroll: true });
    };

    const previousLabel = { week: t("vs last week"), month: t("vs last month"), year: t("vs last year") }[report.range];
    const me = people.find((person) => person.isMe);
    const others = people.filter((person) => !person.isMe);
    const title = isBusiness ? t("Money") : scope.kind === "mine" ? t("My finances") : (scope.doctor?.name ?? t("Money"));
    const mainLabel = !showsCosts ? t("Income") : isBusiness ? t("Profit") : t("Left after own costs");

    return (
        <Page>
            <Ambient />
            <PageHeader
                title={title}
                subtitle={isBusiness ? undefined : scope.kind === "mine" ? t("Only your own visits") : (scope.doctor?.specialty ?? undefined)}
                actions={
                    showsCosts && (
                        <LinkButton href={route("money.expenses")} variant="secondary" size="sm" icon={<Receipt className="size-4" />}>
                            {t("Expenses")}
                        </LinkButton>
                    )
                }
            />

            {/* Whose money and which period: above everything they filter. */}
            <div className={cn("mb-6 grid gap-3 sm:items-end", people.length > 0 ? "sm:grid-cols-2 lg:grid-cols-[minmax(14rem,20rem)_1fr_auto]" : "sm:grid-cols-[1fr_auto]")}>
                {people.length > 0 && (
                    <MenuSelect
                        label={t("Whose finances")}
                        value={isBusiness ? "all" : String(scope.doctor?.id ?? "all")}
                        onChange={openPerson}
                        className="sm:max-lg:col-span-2"
                        searchPlaceholder={people.length > 8 ? t("Search doctors") : undefined}
                        maxRows={8}
                        groups={[
                            {
                                options: [
                                    { value: "all", label: t("The whole clinic"), icon: Users },
                                    ...(me ? [{ value: String(me.id), label: t("Me (:name)", { name: me.name }), icon: UserRound }] : []),
                                ],
                            },
                            ...(others.length > 0 ? [{ label: t("Doctors"), options: others.map((person) => ({ value: String(person.id), label: person.name, icon: UserRound })) }] : []),
                        ]}
                    />
                )}
                <SegmentedControl<Range>
                    label={t("Period")}
                    value={report.range}
                    onChange={(range) => go(range, 0)}
                    options={[
                        { value: "week", label: t("Week") },
                        { value: "month", label: t("Month") },
                        { value: "year", label: t("Year") },
                    ]}
                    className="h-11"
                />
                <div className="glass flex h-11 items-center justify-between gap-1 rounded-xl p-0.5 sm:min-w-72">
                    <PeriodButton label={t("Previous period")} onClick={() => go(report.range, report.offset + 1)} disabled={report.offset >= 60}>
                        <ChevronLeft className="size-5" />
                    </PeriodButton>
                    <span className="text-callout font-semibold text-fg">{report.label}</span>
                    <PeriodButton label={t("Next period")} onClick={() => go(report.range, report.offset - 1)} disabled={report.isCurrent}>
                        <ChevronRight className="size-5" />
                    </PeriodButton>
                </div>
            </div>

            <div className="flex flex-col gap-3 sm:gap-4">
                {summary.unmarked > 0 && (
                    <Notice
                        action={
                            // Folded, so the result stays on the first screen of a phone.
                            <details className="group pl-7">
                                <summary className="hit-area inline-flex cursor-pointer list-none items-center gap-1 text-footnote font-semibold text-accent hover:underline [&::-webkit-details-marker]:hidden">
                                    {t("Show these visits")}
                                    <ChevronRight className="size-4 transition-transform duration-150 group-open:rotate-90" aria-hidden="true" />
                                </summary>
                                <VisitLinks visits={report.unmarkedVisits} withDoctor={isBusiness} className="mt-2" />
                                {summary.unmarked > report.unmarkedVisits.length && <p className="mt-1 text-footnote text-fg-2">{t("The oldest :count are shown.", { count: report.unmarkedVisits.length })}</p>}
                            </details>
                        }
                    >
                        <span className="font-semibold">{t("Past visits not marked yet: :count (:amount)", { count: summary.unmarked, amount: gel(summary.unmarkedAmount) })}</span>
                        <span className="mt-0.5 block text-footnote text-fg-2">{t("They count as income after you press “Visit done”, or by themselves after midnight.")}</span>
                    </Notice>
                )}

                <div className="grid grid-cols-1 gap-3 sm:gap-4 lg:grid-cols-3">
                    <GlassPanel gloss className="lg:row-span-2">
                        <p className="text-footnote font-semibold text-fg-2">{mainLabel}</p>
                        <p
                            className={cn(
                                "mt-2 text-[clamp(2.25rem,9vw,3rem)] leading-none font-semibold tracking-[-0.035em] whitespace-nowrap tabular-nums",
                                (profit ?? 0) < 0 ? "text-danger" : "text-fg",
                            )}
                        >
                            {gel(profit ?? summary.income)}
                        </p>
                        <div className="mt-3">
                            <Delta current={profit ?? summary.income} previous={showsCosts ? (previous.profit ?? 0) : previous.income} caption={previousLabel} />
                        </div>
                        {showsCosts && isBusiness && summary.income > 0 && <MarginBar percent={Math.round((profit / summary.income) * 100)} className="mt-7" />}

                        <div className="min-h-7 flex-1" aria-hidden="true" />
                        <dl className="flex flex-col gap-2.5 border-t border-separator pt-5 text-callout">
                            {showsCosts && (
                                <>
                                    <BreakdownRow swatch="var(--chart-profit)" label={t("Income from visits")} value={gel(summary.income)} />
                                    <BreakdownRow swatch={GLOSS.rose} label={isBusiness ? t("Expenses") : t("Own costs")} value={`− ${gel(summary.expenses ?? 0)}`} muted />
                                </>
                            )}
                            {report.isCurrent && <BreakdownRow label={t("Today")} value={gel(report.today.income)} muted />}
                            {summary.expectedVisits > 0 && <BreakdownRow label={t("Still to come (:count visits)", { count: summary.expectedVisits })} value={gel(summary.expected)} muted />}
                        </dl>
                    </GlassPanel>

                    <div className="stat-strip grid-cols-2 lg:col-span-2 xl:grid-cols-4">
                        <Metric label={t("Income")} value={formatMoney(summary.income, locale, { whole: true })} footer={<Delta current={summary.income} previous={previous.income} compact />} />
                        <Metric label={t("Visits done")} value={String(summary.visits)} footer={<Delta current={summary.visits} previous={previous.visits} compact />} />
                        <Metric
                            label={t("Average visit")}
                            value={formatMoney(summary.averageVisit, locale, { whole: true })}
                            footer={summary.withoutPrice > 0 ? <p className="text-footnote text-warning">{t(":count without a price", { count: summary.withoutPrice })}</p> : undefined}
                        />
                        <Metric
                            label={t("Lost on no-shows")}
                            value={formatMoney(summary.noShowLoss, locale, { whole: true })}
                            valueTone={summary.noShowLoss > 0 ? "text-warning" : undefined}
                            footer={
                                <p className="text-footnote text-fg-3">
                                    {t(":count did not come (:rate%)", { count: summary.noShows, rate: summary.noShowRate.toLocaleString(locale === "ka" ? "ka-GE" : "en-US") })}
                                </p>
                            }
                        />
                    </div>

                    <GlassPanel gloss className="lg:col-span-2">
                        <PanelHeader icon={<BarChart3 />} title={report.range === "year" ? t("Income by month") : t("Income by day")} />
                        <div className="mt-4">
                            <RevenueChart
                                key={`${report.range}-${report.offset}`}
                                single
                                points={report.series.map((point) => ({ ...point, revenue: point.income, grossProfit: point.income }))}
                                periodLabel={report.label}
                            />
                        </div>
                    </GlassPanel>
                </div>

                <BookingsMade stats={bookings} />

                {report.doctors !== null && (
                    <GlassPanel gloss>
                        <PanelHeader icon={<Users />} title={t("By doctor")} />
                        <DoctorList rows={report.doctors} range={report.range} offset={report.offset} />
                        {(report.sharedCosts ?? 0) > 0 && (
                            <p className="mt-3 border-t border-separator pt-3 text-footnote text-fg-2">
                                {t("Shared costs of the whole clinic, not part of anyone’s row: :amount", { amount: gel(report.sharedCosts ?? 0) })}
                            </p>
                        )}
                    </GlassPanel>
                )}

                <div className="grid grid-cols-1 gap-3 sm:gap-4 md:grid-cols-2 [&>*]:min-w-0">
                    <GlassPanel gloss>
                        <PanelHeader icon={<ServiceIcon />} title={t("Income by service")} />
                        <HBars
                            className="mt-5"
                            rows={report.services.map((service, index) => ({
                                key: `${index}-${service.name ?? ""}`,
                                label: service.name ?? t("No service chosen"),
                                value: service.income,
                                display: gel(service.income),
                                detail: t(":count visits", { count: service.visits }),
                            }))}
                            empty={t("No visits marked as done in this period.")}
                        />
                    </GlassPanel>

                    <GlassPanel gloss>
                        <PanelHeader icon={<UserX />} title={t("Did not come")} />
                        {report.noShowVisits.length === 0 ? (
                            <p className="mt-5 text-footnote text-fg-3">{t("Everyone came in this period.")}</p>
                        ) : (
                            <VisitLinks visits={report.noShowVisits} withDoctor={isBusiness} className="mt-3" />
                        )}
                        {summary.noShows > report.noShowVisits.length && <p className="mt-2 text-footnote text-fg-3">{t("The latest :count are shown.", { count: report.noShowVisits.length })}</p>}
                    </GlassPanel>

                    {report.fixedCosts !== null && (
                        <GlassPanel gloss>
                            <PanelHeader
                                icon={<Clock />}
                                title={isBusiness ? t("Fixed costs") : t("Own fixed costs")}
                                trailing={
                                    <Link prefetch href={route("money.expenses")} className="hit-area text-footnote font-medium text-accent hover:underline">
                                        {t("Manage")}
                                    </Link>
                                }
                            />
                            <p className="mt-4 text-title text-fg tabular-nums">
                                {gel(report.fixedCosts.monthly)}
                                <span className="text-callout font-normal text-fg-3"> / {t("month")}</span>
                            </p>
                            {report.fixedCosts.next ? (
                                <NextPayment next={report.fixedCosts.next} />
                            ) : (
                                <p className="mt-2 text-footnote text-fg-3">
                                    {isBusiness ? t("Add rent, salaries or ads to see what is due next.") : t("When you add an expense, choose this doctor under “Whose cost”.")}
                                </p>
                            )}
                        </GlassPanel>
                    )}

                    {report.expensesByCategory !== null && (
                        <GlassPanel gloss>
                            <PanelHeader icon={<Landmark />} title={t("Where the money went")} />
                            <HBars
                                className="mt-5"
                                rows={report.expensesByCategory.map((row) => ({ key: row.category, label: t(categoryLabel(row.category, true)), value: row.amount, display: gel(row.amount) }))}
                                empty={t("No expenses in this period.")}
                            />
                        </GlassPanel>
                    )}
                </div>
            </div>

            <p className="mt-8 flex items-start gap-2 px-1 text-footnote text-pretty text-fg-3">
                <CircleHelp className="mt-0.5 size-4 shrink-0" aria-hidden="true" />
                <span>
                    {t("Income is the price of visits marked as done, on the day of the visit.")}{" "}
                    {showsCosts && (isBusiness ? t("Profit = income − expenses.") : t("Rent and other shared costs are not taken off here."))}
                </span>
            </p>
        </Page>
    );
}

/** How many bookings were made this week and month, and who made them: shows what the AI and the website bring. */
function BookingsMade({ stats }: { stats: BookingStats }) {
    const t = useT();
    const locale = useLocale();

    return (
        <GlassPanel gloss>
            <PanelHeader icon={<CalendarPlus />} title={t("Bookings made")} />
            <div className="mt-5 grid grid-cols-1 gap-6 lg:grid-cols-2 lg:gap-10">
                <dl className="grid grid-cols-2 gap-x-4 gap-y-5 content-start">
                    <Count label={t("This week")} value={stats.week} footer={<Delta current={stats.week} previous={stats.weekBefore} caption={t("vs this time last week")} />} />
                    <Count label={t("This month")} value={stats.month} footer={<Delta current={stats.month} previous={stats.monthBefore} caption={t("vs this time last month")} />} />
                    <Count label={t("Today")} value={stats.today} />
                    <Count label={t("Cancelled this month")} value={stats.monthCancelled} />
                </dl>
                <div>
                    <p className="text-footnote font-semibold text-fg-2">{t("Who made this month’s bookings")}</p>
                    <HBars
                        className="mt-4"
                        rows={
                            stats.month === 0
                                ? []
                                : stats.sources.map((row) => ({
                                      key: row.source,
                                      label: t(SOURCES[row.source]),
                                      value: row.month,
                                      display: `${row.month} (${Math.round((row.month / stats.month) * 100)}%)`,
                                      detail: formatMoney(row.value, locale, { whole: true }),
                                  }))
                        }
                        empty={t("No bookings made this month yet.")}
                    />
                </div>
            </div>
            <p className="mt-5 text-footnote text-pretty text-fg-3">{t("Counted on the day the booking was made, not the day of the visit. The amount is the price of those visits without the cancelled ones.")}</p>
        </GlassPanel>
    );
}

function Count({ label, value, footer }: { label: string; value: number; footer?: ReactNode }) {
    return (
        <div className="flex min-w-0 flex-col gap-1">
            <dt className="text-footnote text-fg-2">{label}</dt>
            <dd className="text-title font-semibold text-fg tabular-nums">{value}</dd>
            {footer && <dd>{footer}</dd>}
        </div>
    );
}

/** Visits that open in the calendar, one per line. */
function VisitLinks({ visits, withDoctor, className }: { visits: VisitRow[]; withDoctor: boolean; className?: string }) {
    const locale = useLocale();

    return (
        <ul className={cn("flex flex-col divide-y divide-separator", className)}>
            {visits.map((visit) => (
                <li key={visit.id}>
                    <Link href={route("calendar.index", { appointment: visit.id })} className="pressable flex min-h-12 items-center gap-3 rounded-lg py-2 hover:opacity-80">
                        <span className="flex min-w-0 flex-1 flex-col">
                            <span className="truncate text-callout text-fg">{[visit.patientName, visit.serviceName].filter(Boolean).join(" · ")}</span>
                            <span className="text-footnote text-fg-2">{[`${longDate(visit.date, locale)}, ${visit.time}`, withDoctor ? visit.doctorName : null].filter(Boolean).join(" · ")}</span>
                        </span>
                        {visit.price !== null && <span className="text-callout font-semibold whitespace-nowrap text-fg tabular-nums">{formatMoney(visit.price, locale)}</span>}
                        <ChevronRight className="size-4 shrink-0 text-fg-3" aria-hidden="true" />
                    </Link>
                </li>
            ))}
        </ul>
    );
}

/** Each doctor's result as a row that opens their page: income first, then what it is made of. */
function DoctorList({ rows, range, offset }: { rows: DoctorRow[]; range: Range; offset: number }) {
    const t = useT();
    const locale = useLocale();
    const gel = (amount: number) => formatMoney(amount, locale);
    const max = Math.max(...rows.map((row) => row.income), 1);

    if (rows.length === 0) {
        return <p className="mt-5 text-footnote text-fg-3">{t("No doctors yet.")}</p>;
    }

    return (
        <ul className="mt-3 flex flex-col divide-y divide-separator">
            {rows.map((row) => (
                <li key={row.id}>
                    <Link
                        prefetch
                        href={row.isMe ? route("money.mine", { range, offset }) : route("money.doctor", { doctor: row.id, range, offset })}
                        className="pressable group flex items-center gap-3 py-3.5"
                    >
                        <span className="flex size-10 shrink-0 items-center justify-center overflow-hidden rounded-full icon-tile">
                            {row.photoUrl ? <img src={row.photoUrl} alt="" loading="lazy" className="size-full object-cover" /> : <UserRound className="size-5" aria-hidden="true" />}
                        </span>
                        <span className="flex min-w-0 flex-1 flex-col gap-1.5">
                            <span className="flex items-baseline justify-between gap-3">
                                <span className="min-w-0 truncate text-callout font-medium text-fg group-hover:text-accent">
                                    {row.name}
                                    {row.isMe && <span className="ml-1.5 font-normal text-fg-3">({t("You")})</span>}
                                </span>
                                <span className="text-callout font-semibold whitespace-nowrap text-fg tabular-nums">{gel(row.income)}</span>
                            </span>
                            <span className="glass-well h-1.5 overflow-hidden rounded-full" aria-hidden="true">
                                <span className="block h-full rounded-full bg-chart-profit" style={{ width: `${row.income > 0 ? Math.max(2, (row.income / max) * 100) : 0}%` }} />
                            </span>
                            <span className="flex flex-wrap gap-x-3 gap-y-0.5 text-footnote text-fg-2 tabular-nums">
                                <span>{t(":count visits", { count: row.visits })}</span>
                                {row.noShows > 0 && <span className="text-warning">{t(":count did not come: −:amount", { count: row.noShows, amount: gel(row.noShowLoss) })}</span>}
                                {row.costs > 0 && <span>{t("Costs :costs, left :left", { costs: gel(row.costs), left: gel(row.left) })}</span>}
                            </span>
                        </span>
                        <ChevronRight className="size-4 shrink-0 text-fg-3" aria-hidden="true" />
                    </Link>
                </li>
            ))}
        </ul>
    );
}
