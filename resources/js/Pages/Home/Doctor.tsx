import { Link, usePage } from '@inertiajs/react';
import { CalendarCheck, CalendarClock, CalendarDays, Coffee, ListChecks, Plus, Sparkles, Wallet, type LucideIcon } from 'lucide-react';
import { StatusBadge } from '@/Components/clinic/shared';
import { Page } from '@/Components/Page';
import { PageHeader } from '@/Components/PageHeader';
import { EmptyState } from '@/Components/ui/EmptyState';
import { LinkButton } from '@/Components/ui/Button';
import { longDate, type Appointment } from '@/lib/clinic';
import { useLiveVisits } from '@/lib/liveVisits';
import { cn } from '@/lib/cn';
import { useLocale, useT } from '@/lib/i18n';

interface Today {
    date: string;
    /** The hour on the clinic's clock, for the greeting. */
    hour: number;
    doctorName: string;
    visits: Appointment[];
    nextId: number | null;
    left: number;
    done: number;
    tomorrow: number;
    following: { date: string; time: string; patientName: string } | null;
}

interface Props {
    today: Today | null;
    canBook: boolean;
}

/**
 * A doctor's own home: a greeting, how the day looks, the next patient and today's visits, and a button to book one.
 */
export default function DoctorHome({ today, canBook }: Props) {
    const t = useT();
    const locale = useLocale();
    const { auth, can } = usePage().props;
    useLiveVisits(['today']);

    const firstName = auth.user?.name?.split(/\s+/)[0];
    const hour = today?.hour ?? new Date().getHours();
    const greeting = hour < 5 ? t('Good evening') : hour < 12 ? t('Good morning') : hour < 18 ? t('Good afternoon') : t('Good evening');
    const book = canBook ? (
        <LinkButton href={route('calendar.index', { new: 1 })} size="sm" icon={<Plus className="size-4" />}>
            {t('New appointment')}
        </LinkButton>
    ) : undefined;

    return (
        <Page narrow>
            <PageHeader title={firstName ? `${greeting}, ${firstName}` : greeting} subtitle={today ? longDate(today.date, locale) : undefined} actions={book} />

            {today === null ? (
                <EmptyState icon={<CalendarDays />} title={t('Your calendar is not set up yet')} description={t('Ask the clinic owner to link your login to your name in the list of doctors.')} />
            ) : (
                <div className="flex flex-col gap-6">
                    <div className="grid grid-cols-2 gap-3">
                        <Figure icon={CalendarCheck} label={t('Visits today')} value={today.visits.length} />
                        <Figure icon={CalendarClock} label={t('Tomorrow')} value={today.tomorrow} />
                    </div>

                    <Spotlight today={today} canBook={canBook} />

                    {today.visits.length > 0 && (
                        <section className="flex flex-col gap-2">
                            <h2 className="flex items-center gap-2 px-1 text-footnote font-semibold text-fg-2">
                                <ListChecks className="size-4" aria-hidden="true" />
                                {t('Today’s schedule')}
                            </h2>
                            <ul className="divide-y divide-separator overflow-hidden rounded-2xl bg-surface shadow-card">
                                {today.visits.map((visit) => {
                                    const over = visit.status === 'completed' || visit.status === 'no_show';

                                    return (
                                        <li key={visit.id}>
                                            <Link href={route('calendar.index', { appointment: visit.id })} className={cn('pressable flex items-center gap-4 px-4 py-3.5 transition-colors hover:bg-surface-2/60', over && 'opacity-60')}>
                                                <span className="w-14 shrink-0 text-callout font-semibold text-fg tabular-nums">{visit.time}</span>
                                                <span className="flex min-w-0 flex-1 flex-col">
                                                    <span className="truncate text-callout text-fg">{visit.patientName}</span>
                                                    {visit.serviceName && <span className="truncate text-footnote text-fg-3">{visit.serviceName}</span>}
                                                </span>
                                                {visit.id === today.nextId ? <span className="rounded-full bg-accent-soft px-2.5 py-1 text-caption font-semibold text-accent">{t('Next')}</span> : <StatusBadge status={visit.status} />}
                                            </Link>
                                        </li>
                                    );
                                })}
                            </ul>
                        </section>
                    )}

                    <div className="flex flex-wrap gap-2">
                        <LinkButton href={route('calendar.index')} variant="secondary" icon={<CalendarDays className="size-4.5" />}>
                            {t('Open the calendar')}
                        </LinkButton>
                        {can.own_money && (
                            <LinkButton href={route('money.mine')} variant="secondary" icon={<Wallet className="size-4.5" />}>
                                {t('My finances')}
                            </LinkButton>
                        )}
                    </div>
                </div>
            )}
        </Page>
    );
}

function Figure({ icon: Icon, label, value, accent = false }: { icon: LucideIcon; label: string; value: number; accent?: boolean }) {
    return (
        <div className="flex flex-col gap-1.5 rounded-2xl bg-surface px-4 py-3.5 shadow-card">
            <span className="flex items-center gap-1.5 text-footnote text-fg-3">
                <Icon className={cn('size-4 shrink-0', accent && 'text-accent')} aria-hidden="true" />
                <span className="min-w-0 truncate">{label}</span>
            </span>
            <span className={cn('text-large-title font-semibold tabular-nums', accent ? 'text-accent' : 'text-fg')}>{value}</span>
        </div>
    );
}

/** The next patient as one big card; with none left, a calm note and what comes next. */
function Spotlight({ today, canBook }: { today: Today; canBook: boolean }) {
    const t = useT();
    const locale = useLocale();
    const next = today.visits.find((visit) => visit.id === today.nextId);

    if (next) {
        return (
            <Link href={route('calendar.index', { appointment: next.id })} className="pressable flex flex-col gap-1.5 rounded-2xl bg-accent-soft px-5 py-4 shadow-card">
                <span className="flex items-center gap-1.5 text-footnote font-semibold text-accent">
                    <Sparkles className="size-4" aria-hidden="true" />
                    {t('Next visit')}
                </span>
                <span className="text-large-title font-semibold text-fg tabular-nums">
                    {next.time}–{next.endTime}
                </span>
                <span className="text-callout text-fg">{[next.patientName, next.serviceName].filter(Boolean).join(' · ')}</span>
            </Link>
        );
    }

    return (
        <div className="flex flex-col items-start gap-3 rounded-2xl bg-surface px-5 py-5 shadow-card">
            <div className="flex items-center gap-3">
                <span className="flex size-10 shrink-0 items-center justify-center rounded-full icon-tile">
                    <Coffee className="size-5" aria-hidden="true" />
                </span>
                <p className="text-headline text-fg">{today.visits.length === 0 ? t('No visits today') : t('All of today’s visits are done. Well done!')}</p>
            </div>
            <div className="flex flex-col gap-1">
                <p className="text-callout text-fg-2">
                    {today.following
                        ? t('Your next visit is on :date at :time with :patient.', { date: longDate(today.following.date, locale), time: today.following.time, patient: today.following.patientName })
                        : t('Enjoy the quiet, or book a visit yourself.')}
                </p>
            </div>
            {canBook && (
                <LinkButton href={route('calendar.index', { new: 1 })} variant="secondary" size="sm" icon={<Plus className="size-4" />}>
                    {t('New appointment')}
                </LinkButton>
            )}
        </div>
    );
}
