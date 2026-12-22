import { confirmDialog } from '@/Components/ui/Dialogs';
import { router, useForm } from '@inertiajs/react';
import { Check, Copy, ExternalLink, Plus, Trash2 } from 'lucide-react';
import { useState, type FormEvent, type ReactNode } from 'react';
import { ClinicWebsiteCard, type ClinicWebsitePanel } from '@/Components/clinic/WebsiteCard';
import { HoursEditor } from '@/Components/clinic/HoursEditor';
import { Notice } from '@/Components/clinic/shared';
import { TimeOffSheet } from '@/Components/clinic/TimeOffSheet';
import { Page } from '@/Components/Page';
import { PageHeader } from '@/Components/PageHeader';
import { Button } from '@/Components/ui/Button';
import { MenuSelect } from '@/Components/ui/MenuSelect';
import { Toggle } from '@/Components/ui/Toggle';
import type { TimeOffReason, WeekRange } from '@/lib/clinic';
import { useLocale, useT } from '@/lib/i18n';

type Rules = {
    enabled: boolean;
    days_ahead: number;
    min_notice_minutes: number;
    slot_step_minutes: number;
    buffer_minutes: number;
    confirmation: 'auto' | 'manual';
    assignment: 'least_busy' | 'earliest' | 'order';
    max_upcoming_per_patient: number;
    cancel_notice_hours: number;
    sick_policy: 'ask' | 'auto_same_time';
    hours: WeekRange[];
    doctors_set_prices: boolean;
    sms_enabled: boolean;
};

type PageSettings = { enabled: boolean; slug: string | null; suggestion: string; url: string | null; base: string };

interface Props {
    rules: Rules;
    sms: { available: boolean; monthlyLimit: number };
    page: PageSettings;
    clinicWebsite: ClinicWebsitePanel;
    today: string;
    holidays: { id: number; fromDate: string; toDate: string; label: string; reason: TimeOffReason; reasonLabel: string; note: string | null }[];
    options: { slotSteps: number[]; confirmations: string[]; assignments: string[]; sickPolicies: string[]; maxDaysAhead: number };
}

const DAYS = [0, 1, 2, 3, 7, 14, 30, 60, 90, 180];
const NOTICE = [0, 30, 60, 120, 240, 720, 1440, 2880];
const BUFFERS = [0, 5, 10, 15, 20, 30];
const MAX_UPCOMING = [1, 2, 3, 4, 5, 10];
const CANCEL = [0, 2, 6, 12, 24, 48, 72];

/** The offered choices plus the saved one, if it is none of them. */
const withCurrent = (choices: number[], current: number) => [...new Set([...choices, current])].sort((a, b) => a - b);

function useDuration() {
    const t = useT();

    return (minutes: number): string => {
        if (minutes >= 1440 && minutes % 1440 === 0) {
            return minutes === 1440 ? t('1 day') : t(':count days', { count: minutes / 1440 });
        }

        if (minutes >= 60 && minutes % 60 === 0) {
            return minutes === 60 ? t('1 hour') : t(':count hours', { count: minutes / 60 });
        }

        return t(':count minutes', { count: minutes });
    };
}

export default function BookingSettings({ rules, sms, page, clinicWebsite, today, holidays }: Props) {
    const t = useT();
    const locale = useLocale();
    const duration = useDuration();
    const form = useForm<Rules & { booking_slug: string; booking_page_enabled: boolean }>({ ...rules, booking_slug: page.slug ?? '', booking_page_enabled: page.enabled });
    const [addingHoliday, setAddingHoliday] = useState(false);
    const data = form.data;
    const errors = Object.values(form.errors as Record<string, string>);

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.put(route('booking.settings.update'), { preserveScroll: true, onSuccess: () => form.setDefaults() });
    };

    const select = <K extends keyof Rules>(key: K, label: string, options: { value: Rules[K] & (string | number); label: string }[], hint?: string) => (
        <div className="flex flex-col gap-2">
            <MenuSelect
                label={label}
                value={String(data[key])}
                onChange={(value) => form.setData((current) => ({ ...current, [key]: typeof data[key] === 'number' ? Number(value) : value }))}
                groups={[{ options: options.map((option) => ({ value: String(option.value), label: option.label })) }]}
            />
            {hint && <p className="text-footnote text-pretty text-fg-3">{hint}</p>}
        </div>
    );

    const clock = (minutes: number) => `${String(Math.floor(minutes / 60)).padStart(2, '0')}:${String(minutes % 60).padStart(2, '0')}`;
    const exampleStarts = [0, 1, 2].map((index) => clock(600 + index * data.slot_step_minutes)).join(', ');
    const exampleNext = clock(600 + Math.ceil((30 + data.buffer_minutes) / data.slot_step_minutes) * data.slot_step_minutes);
    const ahead = (days: number): string =>
        days === 0
            ? t('Only today')
            : days === 1
              ? t('Until tomorrow')
              : days % 30 === 0
                ? (days === 30 ? t('1 month ahead') : t(':count months ahead', { count: days / 30 }))
                : days % 7 === 0
                  ? (days === 7 ? t('1 week ahead') : t(':count weeks ahead', { count: days / 7 }))
                  : t(':count days ahead', { count: days });
    const dayLabel = (offset: number): string => {
        const day = new Date();
        day.setDate(day.getDate() + offset);

        // Browsers' Intl often lacks Georgian names, so they are written out.
        if (locale === 'ka') {
            const weekdays = ['კვირა', 'ორშაბათი', 'სამშაბათი', 'ოთხშაბათი', 'ხუთშაბათი', 'პარასკევი', 'შაბათი'];
            const months = ['იანვარი', 'თებერვალი', 'მარტი', 'აპრილი', 'მაისი', 'ივნისი', 'ივლისი', 'აგვისტო', 'სექტემბერი', 'ოქტომბერი', 'ნოემბერი', 'დეკემბერი'];

            return `${weekdays[day.getDay()]}, ${day.getDate()} ${months[day.getMonth()]}`;
        }

        return new Intl.DateTimeFormat('en', { weekday: 'long', day: 'numeric', month: 'long' }).format(day);
    };
    const earliest = clock(600 + data.min_notice_minutes);
    const cancelOffset = 900 - data.cancel_notice_hours * 60;
    const cancelDays = cancelOffset >= 0 ? 0 : Math.ceil(-cancelOffset / 1440);
    const cancelHint =
        data.cancel_notice_hours === 0
            ? t('They can cancel up to the last minute.')
            : cancelDays === 0
              ? t('For example: a visit at 15:00 can be cancelled until :time.', { time: clock(cancelOffset) })
              : cancelDays === 1
                ? t('For example: a visit at 15:00 can be cancelled until 15:00 the day before.')
                : t('For example: a visit at 15:00 can be cancelled until 15:00, :count days before.', { count: cancelDays });
    const assignmentHint = { least_busy: t('The patient gets the specialist with the fewest visits that day.'), earliest: t('The patient gets the specialist with the earliest free time.'), order: t('The patient gets the first free specialist in your list.') }[data.assignment];
    const notice = data.min_notice_minutes === 0 ? null : duration(data.min_notice_minutes);
    const reach = data.days_ahead === 0 ? t('Patients can book today only') : data.days_ahead === 1 ? t('Patients can book today and tomorrow') : t('Patients can book up to :ahead', { ahead: ahead(data.days_ahead) });
    const summary = !data.enabled
        ? t('Patients cannot book through the AI assistant. Your team books every visit.')
        : [
              notice ? t(':window, at least :notice ahead.', { window: reach, notice }) : t(':window, even for right now.', { window: reach }),
              data.confirmation === 'auto' ? t('A booking is confirmed at once.') : t('A booking waits until your team confirms it.'),
              data.cancel_notice_hours === 0 ? t('They can cancel at any time.') : t('They can cancel up to :notice before the visit.', { notice: duration(data.cancel_notice_hours * 60) }),
          ].join(' ');
    const example = data.enabled ? t('For example: at 10:00 today the earliest time a patient can pick is :time, and the last day is :date.', { time: earliest, date: dayLabel(data.days_ahead) }) : null;

    return (
        <Page>
            <PageHeader title={t('Booking settings')} subtitle={t('How visits are booked and when the clinic is open.')} back={{ href: route('more'), label: t('More'), mobileOnly: true }} />

            <div className="mb-8">
                <ClinicWebsiteCard panel={clinicWebsite} only="clinicWebsite" />
            </div>

            <div className="grid items-start gap-8 xl:grid-cols-2">
                <form onSubmit={submit} className="contents" noValidate>
                    <div className="flex min-w-0 flex-col gap-6">
                        <p aria-live="polite" className="rounded-xl bg-accent-soft px-5 py-4 text-headline leading-relaxed text-pretty text-fg">
                            {summary}
                            {example && <span className="mt-2 block text-callout text-fg-2">{example}</span>}
                        </p>

                        <Card title={t('Patient bookings')} description={t('These limits are for patients. Your team can book any time.')}>
                            <Toggle checked={data.enabled} onChange={(enabled) => form.setData('enabled', enabled)} label={t('Patients can book')} description={t('Through the AI assistant in chats.')} />
                            <div className="flex flex-col gap-6">
                                {select('days_ahead', t('How far ahead can they book'), withCurrent(DAYS, data.days_ahead).map((days) => ({ value: days, label: ahead(days) })), t('The last day they can pick: :date', { date: dayLabel(data.days_ahead) }))}
                                {select('min_notice_minutes', t('Shortest notice'), withCurrent(NOTICE, data.min_notice_minutes).map((minutes) => ({ value: minutes, label: minutes === 0 ? t('No notice needed') : duration(minutes) })), data.min_notice_minutes === 0 ? t('They can pick a time right away.') : t('For example: if it is 10:00 now, the earliest time they can pick is :time.', { time: earliest }))}
                                {select('confirmation', t('Confirmation'), [
                                    { value: 'auto', label: t('Confirmed at once') },
                                    { value: 'manual', label: t('Your team confirms') },
                                ], data.confirmation === 'auto' ? t('The visit is booked as soon as the patient picks a time.') : t('The patient sees “waiting for confirmation” until your team confirms it.'))}
                                {select('cancel_notice_hours', t('Cancel no later than'), withCurrent(CANCEL, data.cancel_notice_hours).map((hours) => ({ value: hours, label: hours === 0 ? t('Any time') : t(':notice before', { notice: duration(hours * 60) }) })), cancelHint)}
                                {select('max_upcoming_per_patient', t('Coming visits per patient'), withCurrent(MAX_UPCOMING, data.max_upcoming_per_patient).map((count) => ({ value: count, label: String(count) })), t('For example: a patient who already has :count coming visits must cancel one or wait before booking another.', { count: data.max_upcoming_per_patient }))}
                                {select('assignment', t('When no doctor is asked for'), [
                                    { value: 'least_busy', label: t('The least busy doctor') },
                                    { value: 'earliest', label: t('Whoever is free soonest') },
                                    { value: 'order', label: t('In the order of the list') },
                                ], assignmentHint)}
                            </div>
                        </Card>

                        <PageCard page={page} slug={data.booking_slug} enabled={data.booking_page_enabled} bookingOpen={data.enabled} onEnabled={(value) => form.setData('booking_page_enabled', value)} />

                        {sms.available && (
                            <Card title={t('Text messages')}>
                                <Toggle checked={data.sms_enabled} onChange={(on) => form.setData('sms_enabled', on)} label={t('Text message to the client')} description={t('The client gets an SMS when the booking is confirmed, with a link to cancel it.')} />
                                {data.sms_enabled && <p className="text-footnote text-fg-3">{t('Your plan includes :count text messages a month.', { count: sms.monthlyLimit })}</p>}
                            </Card>
                        )}

                        <Card title={t('Doctors and prices')}>
                            <Toggle checked={data.doctors_set_prices} onChange={(on) => form.setData('doctors_set_prices', on)} label={t('Doctors set their own prices')} description={t('Off: only you set prices, a doctor chooses their services, time and note. On: a doctor may also set their own price for each service.')} />
                        </Card>

                        <Card title={t('Times in the calendar')} description={t('Which times patients can pick, and how visits sit next to each other in your calendar.')}>
                            <div className="grid gap-5 sm:grid-cols-2">
                                <div className="flex flex-col gap-2">
                                    {select('slot_step_minutes', t('How often a visit can start'), [5, 10, 15, 20, 30, 60].map((minutes) => ({ value: minutes, label: duration(minutes) })))}
                                    <p className="text-footnote text-pretty text-fg-3">{t('For example: :times.', { times: exampleStarts })}</p>
                                </div>
                                <div className="flex flex-col gap-2">
                                    {select('buffer_minutes', t('Break after each visit'), withCurrent(BUFFERS, data.buffer_minutes).map((minutes) => ({ value: minutes, label: minutes === 0 ? t('No break') : duration(minutes) })))}
                                    <p className="text-footnote text-pretty text-fg-3">
                                        {data.buffer_minutes === 0
                                            ? t('For example: a 30-minute visit starts at 10:00 and ends at 10:30, so the next visit can start at :next.', { next: exampleNext })
                                            : t('For example: a 30-minute visit starts at 10:00 and ends at 10:30. With a :break break the next visit can start at :next.', { break: duration(data.buffer_minutes), next: exampleNext })}
                                    </p>
                                </div>
                            </div>
                        </Card>

                        <Card title={t('When a doctor is sick')}>
                            {select('sick_policy', t('Their visits'), [
                                { value: 'ask', label: t('Show me a plan to approve') },
                                { value: 'auto_same_time', label: t('Move to a free doctor at the same time') },
                            ])}
                            <p className="text-footnote text-pretty text-fg-3">{t('A visit’s time never changes by itself. A new time is only set after you confirm it.')}</p>
                        </Card>
                    </div>

                    <div className="flex min-w-0 flex-col gap-6">
                        <Card title={t('Opening hours')} description={t('Doctors without their own hours work these.')}>
                            <HoursEditor hours={data.hours} onChange={(hours) => form.setData('hours', hours)} />
                        </Card>

                        <Card title={t('Holidays and closed days')} description={t('Nobody can be booked on these days.')}>
                            {holidays.length === 0 ? (
                                <p className="text-footnote text-fg-3">{t('No closed days coming.')}</p>
                            ) : (
                                <ul className="divide-y divide-separator rounded-xl shadow-[inset_0_0_0_1px_var(--line)]">
                                    {holidays.map((holiday) => (
                                        <li key={holiday.id} className="flex items-center gap-3 px-4 py-2">
                                            <span className="flex min-w-0 flex-1 flex-col">
                                                <span className="text-callout font-semibold text-fg">{holiday.label}</span>
                                                <span className="text-footnote text-fg-2">{[holiday.reasonLabel, holiday.note].filter(Boolean).join(' · ')}</span>
                                            </span>
                                            <button
                                                type="button"
                                                onClick={() => confirmDialog({ message: t('Remove this time off?'), confirmLabel: t('Remove') }).then((accepted) => accepted && router.delete(route('time-off.destroy', holiday.id), { preserveScroll: true, preserveState: true }))}
                                                aria-label={t('Remove')}
                                                className="pressable flex size-10 items-center justify-center rounded-lg text-fg-3 hover:bg-danger-soft hover:text-danger"
                                            >
                                                <Trash2 className="size-4.5" />
                                            </button>
                                        </li>
                                    ))}
                                </ul>
                            )}
                            <Button variant="secondary" className="self-start" onClick={() => setAddingHoliday(true)} icon={<Plus className="size-4.5" />}>
                                {t('Add a closed day')}
                            </Button>
                        </Card>
                    </div>

                    <div className="flex flex-col gap-3 xl:col-span-2">
                        {errors.length > 0 && <Notice tone="danger">{errors[0]}</Notice>}
                        {/* Stays in reach above the phone tab bar while there is something to save. */}
                        <div className={form.isDirty ? 'sticky bottom-[calc(var(--tabbar-height)+var(--safe-bottom)+1.25rem)] z-20 lg:bottom-5' : undefined}>
                            <Button type="submit" size="lg" loading={form.processing} disabled={!form.isDirty} className="w-full shadow-raised sm:w-72">
                                {form.isDirty ? t('Save changes') : t('Saved')}
                            </Button>
                        </div>
                    </div>
                </form>
            </div>

            <TimeOffSheet open={addingHoliday} title={t('Add a closed day')} date={today} doctors={[]} doctorId={null} canCloseClinic reason="holiday" onDone={() => setAddingHoliday(false)} />
        </Page>
    );
}

function Card({ title, description, children }: { title: string; description?: string; children: ReactNode }) {
    return (
        <section className="flex flex-col gap-4 rounded-xl bg-surface p-5 shadow-card sm:p-6">
            <div className="flex flex-col gap-1">
                <h2 className="text-headline text-fg">{title}</h2>
                {description && <p className="text-footnote text-pretty text-fg-3">{description}</p>}
            </div>
            {children}
        </section>
    );
}

/**
 * The public booking page: its address, a switch, and the link to share. The address is checked as it is typed.
 */
function PageCard({ page, slug, enabled, bookingOpen, onEnabled }: { page: PageSettings; slug: string; enabled: boolean; bookingOpen: boolean; onEnabled: (value: boolean) => void }) {
    const t = useT();
    const [copied, setCopied] = useState(false);
    const shown = slug || page.suggestion;
    const link = `${page.base}${shown}`;
    const saved = page.slug !== null && page.slug === slug;

    const copy = async () => {
        await navigator.clipboard?.writeText(link).catch(() => undefined);
        setCopied(true);
        window.setTimeout(() => setCopied(false), 1800);
    };

    return (
        <Card title={t('Online booking page')} description={t('A page where patients see your services and doctors and pick a free time. Share its link or put it on your website.')}>
            {!page.enabled && (
                <Button type="button" onClick={() => router.post(route('booking.publish'), {}, { preserveScroll: true })}>
                    {t('Create my booking page')}
                </Button>
            )}
            <Toggle checked={enabled} onChange={onEnabled} label={t('Page is on')} description={enabled ? t('Anyone with the link can book.') : t('Off: the link shows nothing.')} />
            {!bookingOpen && enabled && <Notice>{t('Patient bookings are off above, so the page will say that booking is closed.')}</Notice>}
            {saved && page.url && enabled && (
                <div className="flex flex-wrap items-center gap-2">
                    <span className="min-w-0 flex-1 truncate text-footnote text-fg-2" dir="ltr">{page.url}</span>
                    <Button type="button" variant="secondary" size="sm" onClick={copy} icon={copied ? <Check className="size-4" /> : <Copy className="size-4" />}>
                        {copied ? t('Copied') : t('Copy')}
                    </Button>
                    <a href={page.url} target="_blank" rel="noopener noreferrer" className="pressable inline-flex h-9 items-center gap-1.5 rounded-lg bg-surface-2 px-3.5 text-footnote font-semibold text-fg shadow-[inset_0_0_0_1px_var(--line)] hover:bg-surface-3">
                        <ExternalLink className="size-4" />
                        {t('Open')}
                    </a>
                </div>
            )}
            <p className="text-footnote text-pretty text-fg-3">{t('Save changes below to apply the switch.')}</p>
        </Card>
    );
}
