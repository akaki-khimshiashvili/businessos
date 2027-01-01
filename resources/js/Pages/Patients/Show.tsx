import { Link, router, useForm } from '@inertiajs/react';
import { CalendarPlus, ChevronDown, ChevronRight, FileX, MessagesSquare, Phone, Printer, ShieldCheck, ShieldX, Trash2, TriangleAlert } from 'lucide-react';
import { useEffect, useState, type ReactNode } from 'react';
import { StatusBadge } from '@/Components/clinic/shared';
import { ChannelMark } from '@/Components/icons/ChannelMark';
import type { Consent } from '@/Components/inbox/consent';
import { Page } from '@/Components/Page';
import { PageHeader } from '@/Components/PageHeader';
import { Badge } from '@/Components/ui/Badge';
import { Button, LinkButton, buttonClasses } from '@/Components/ui/Button';
import { confirmDialog } from '@/Components/ui/Dialogs';
import { EmptyState } from '@/Components/ui/EmptyState';
import { TextArea } from '@/Components/ui/TextArea';
import { fullDate, longDate, type Status } from '@/lib/clinic';
import { cn } from '@/lib/cn';
import { useLocale, useT } from '@/lib/i18n';
import { formatMoney } from '@/lib/money';

interface ConsentRecord {
    id: number;
    answer: 'granted' | 'declined' | 'withdrawn' | 'underage';
    label: string;
    question: string | null;
    askedAt: string | null;
    reply: string;
    repliedAt: string | null;
    savedAt: string | null;
    name: string | null;
    account: string | null;
    accountId: string | null;
    phone: string | null;
    channel: string | null;
    clinicName: string | null;
    clinicAccount: string | null;
    messageIds: string[];
    version: string;
    /** The page behind the link, as it was then. Rendered on the server from the app's own Markdown. */
    pageHtml: string | null;
}

interface Moment {
    date: string;
    time: string;
    doctorName: string | null;
}

interface Visit extends Moment {
    id: number;
    /** Only when the visit is someone else's, booked with this person's phone. */
    patientName: string | null;
    serviceName: string | null;
    status: Status;
    /** Null also for those who do not see money. */
    price: number | null;
    note: string | null;
    url: string;
}

interface Visits {
    numbers: { done: number; noShows: number; cancelled: number; next: Moment | null; paid: number | null };
    coming: Visit[];
    past: Visit[];
    /** Of visits deleted after `retentionDays`: only what was done, when and by whom. */
    earlier: { date: string; serviceName: string | null; doctorName: string | null; patientName: string | null }[];
    retentionDays: number;
}

interface Chat {
    id: number;
    channel: string;
    at: string;
    open: boolean;
    url: string | null;
}

interface Props {
    person: {
        key: string;
        name: string | null;
        account: string | null;
        phone: string | null;
        tel: string | null;
        channel: string | null;
        consent: Consent | null;
        wantsDeletion: boolean;
        chatUrl: string | null;
        newVisitUrl: string | null;
    };
    /** Null for someone without a contact in the clinic: they have no visits yet. */
    visits: Visits | null;
    notes: { text: string | null } | null;
    chats: Chat[];
    /** Newest first. */
    records: ConsentRecord[];
    /** Only the clinic's owner. */
    canDelete: boolean;
    canDeleteAll: boolean;
}

const CHANNEL_NAMES: Record<string, string> = { instagram: 'Instagram', facebook: 'Facebook', whatsapp: 'WhatsApp' };

/** One patient: their visits, the team's notes, their chats and what they answered about the AI assistant. */
export default function PatientShow({ person, visits, notes, chats, records, canDelete, canDeleteAll }: Props) {
    const t = useT();
    const [deleting, setDeleting] = useState<'record' | 'all' | null>(null);
    const name = person.name ?? t('Patient');
    const hasRecords = records.length > 0;
    // Nothing was ever said about the AI by someone who only booked.
    const showConsent = chats.length > 0 || hasRecords;
    usePrintableRecords();

    const deleteRecords = async () => {
        if (await confirmDialog({ title: t('Delete the consent record?'), message: t('You will no longer have proof of what this patient answered. This cannot be undone. If they write again, they will be asked again.'), confirmLabel: t('Delete') })) {
            router.delete(route('patients.records.destroy', person.key), { onStart: () => setDeleting('record'), onFinish: () => setDeleting(null) });
        }
    };

    const deleteAll = async () => {
        if (await confirmDialog({ title: t('Delete all data of :name?', { name }), message: t('Their chats, consent records, your notes, the history of services and contact details are deleted for good. Booked visits stay in the calendar.'), confirmLabel: t('Delete everything') })) {
            router.delete(route('patients.destroy', person.key), { onStart: () => setDeleting('all'), onFinish: () => setDeleting(null) });
        }
    };

    return (
        <Page>
            <PageHeader
                back={{ href: route('patients.index'), label: t('Patients') }}
                title={name}
                subtitle={[person.channel ? CHANNEL_NAMES[person.channel] : null, person.account !== name ? person.account : null, person.phone].filter(Boolean).join(' · ')}
                actions={
                    <>
                        {person.tel && (
                            <a href={person.tel} className={buttonClasses('secondary', 'sm')}>
                                <Phone className="size-4" aria-hidden="true" />
                                {t('Call')}
                            </a>
                        )}
                        {person.chatUrl && (
                            <LinkButton href={person.chatUrl} size="sm" variant="secondary" icon={<MessagesSquare className="size-4" />}>
                                {t('Open chat')}
                            </LinkButton>
                        )}
                        {person.newVisitUrl && (
                            <LinkButton href={person.newVisitUrl} size="sm" icon={<CalendarPlus className="size-4" />}>
                                {t('New visit')}
                            </LinkButton>
                        )}
                    </>
                }
            />

            <div className="flex flex-col gap-5">
                {person.wantsDeletion && (
                    <p role="status" className="flex items-start gap-3 rounded-xl bg-danger-soft px-4 py-3.5 text-callout text-pretty text-fg">
                        <TriangleAlert className="mt-0.5 size-5 shrink-0 text-danger" aria-hidden="true" />
                        <span>
                            {canDelete
                                ? t('This patient asked for their data to be deleted. Reply in the chat first: once the data is deleted, the chat is gone.')
                                : t('This patient asked for their data to be deleted. Only the clinic’s owner can delete it.')}
                        </span>
                    </p>
                )}

                {visits && (
                    <>
                        <Numbers numbers={visits.numbers} days={visits.retentionDays} />
                        {visits.coming.length > 0 && <VisitList title={t('Coming visits')} visits={visits.coming} />}
                        <div className="flex flex-col gap-2">
                            {visits.past.length > 0 ? (
                                <VisitList title={t('Past visits')} visits={visits.past} />
                            ) : (
                                visits.coming.length === 0 && visits.earlier.length === 0 && <p className="rounded-xl bg-surface px-4 py-3.5 text-callout text-fg-2 shadow-card sm:px-5">{t('No visits yet.')}</p>
                            )}
                        </div>
                        <div className="flex flex-col gap-2">
                            {visits.earlier.length > 0 && <EarlierServices services={visits.earlier} />}
                            <p className="px-1 text-footnote text-pretty text-fg-3">{t(':days days after a visit its notes, price and time are deleted. Only the service, the date and the doctor stay, so the next doctor knows what was done.', { days: visits.retentionDays })}</p>
                        </div>
                    </>
                )}

                {notes && <Notes key={person.key} person={person.key} saved={notes.text ?? ''} />}

                {chats.length > 0 && <Chats chats={chats} />}

                {showConsent && (
                    <details className="group rounded-xl bg-surface shadow-card print:shadow-none">
                        <summary className="flex min-h-14 cursor-pointer list-none items-center gap-3 px-4 py-3 sm:px-5 print:hidden [&::-webkit-details-marker]:hidden">
                            <span className="min-w-0 flex-1">
                                <span className="block text-headline text-fg">{t('Consent to the AI assistant')}</span>
                                {person.consent && <span className="block text-footnote text-fg-3">{[person.consent.label, person.consent.date].filter(Boolean).join(' · ')}</span>}
                            </span>
                            <ChevronDown className="size-5 shrink-0 text-fg-3 transition-transform duration-150 group-open:rotate-180" aria-hidden="true" />
                        </summary>

                        <div className="flex flex-col gap-4 border-t border-separator bg-canvas p-3 sm:p-4 print:border-0 print:p-0">
                            {hasRecords ? (
                                <>
                                    <Button size="sm" variant="secondary" className="self-start print:hidden" onClick={() => window.print()} icon={<Printer className="size-4" />}>
                                        {t('Print or save as PDF')}
                                    </Button>
                                    <div className="print-area flex flex-col gap-5">
                                        {records.map((record) => (
                                            <RecordCard key={record.id} record={record} />
                                        ))}
                                    </div>
                                </>
                            ) : (
                                <EmptyState icon={<FileX />} title={person.consent?.label ?? t('No answer about AI yet')} description={t('There is no saved answer from this patient, so the AI does not read their messages.')} />
                            )}
                        </div>
                    </details>
                )}

                {!canDelete ? (
                    <p className="px-1 text-footnote text-fg-3">{t('Only the clinic’s owner can delete a patient’s data.')}</p>
                ) : (
                    (hasRecords || canDeleteAll) && (
                        <section aria-labelledby="delete-title" className="flex flex-col gap-3 rounded-xl bg-surface p-4 shadow-card sm:p-5">
                            <div>
                                <h2 id="delete-title" className="text-headline text-fg">
                                    {t('Delete data')}
                                </h2>
                                {showConsent && <p className="mt-1 text-footnote text-pretty text-fg-2">{t('Consent records are never deleted automatically. Only you, the owner, can delete them.')}</p>}
                            </div>
                            <div className="flex flex-wrap gap-2">
                                {hasRecords && (
                                    <Button variant="secondary" size="sm" loading={deleting === 'record'} disabled={deleting !== null} onClick={deleteRecords} icon={<ShieldX className="size-4" />}>
                                        {t('Delete only the record')}
                                    </Button>
                                )}
                                {canDeleteAll && (
                                    <Button variant="danger-soft" size="sm" loading={deleting === 'all'} disabled={deleting !== null} onClick={deleteAll} icon={<Trash2 className="size-4" />}>
                                        {t('Delete all their data')}
                                    </Button>
                                )}
                            </div>
                        </section>
                    )
                )}
            </div>
        </Page>
    );
}

function Numbers({ numbers, days }: { numbers: Visits['numbers']; days: number }) {
    const t = useT();
    const locale = useLocale();

    const figures: { label: string; value: string | number; danger?: boolean }[] = [
        { label: t('Visits done'), value: numbers.done },
        { label: t('Did not come (:days days)', { days }), value: numbers.noShows, danger: numbers.noShows > 0 },
        { label: t('Cancelled (:days days)', { days }), value: numbers.cancelled },
        ...(numbers.paid === null ? [] : [{ label: t('Paid (:days days)', { days }), value: formatMoney(numbers.paid, locale) }]),
    ];

    return (
        <dl className="grid grid-cols-2 gap-2 sm:grid-cols-4">
            {figures.map((figure) => (
                <div key={figure.label} className="flex flex-col-reverse justify-end gap-0.5 rounded-xl bg-surface px-4 py-3 shadow-card">
                    <dt className="text-footnote text-fg-3">{figure.label}</dt>
                    <dd className={cn('text-headline tabular-nums', figure.danger ? 'text-danger' : 'text-fg')}>{figure.value}</dd>
                </div>
            ))}
            <div className="col-span-full flex flex-col-reverse gap-0.5 rounded-xl bg-surface px-4 py-3 shadow-card">
                <dt className="text-footnote text-fg-3">{t('Next visit')}</dt>
                <dd className="text-headline text-fg tabular-nums">
                    {numbers.next ? [longDate(numbers.next.date, locale), numbers.next.time, numbers.next.doctorName].filter(Boolean).join(' · ') : t('None booked')}
                </dd>
            </div>
        </dl>
    );
}

function VisitList({ title, visits }: { title: string; visits: Visit[] }) {
    const t = useT();
    const locale = useLocale();

    return (
        <section className="flex flex-col gap-2">
            <h2 className="px-1 text-footnote font-medium text-fg-3">{title}</h2>
            <ul className="divide-y divide-separator overflow-hidden rounded-xl bg-surface shadow-card">
                {visits.map((visit) => (
                    <li key={visit.id}>
                        <Link href={visit.url} className="flex items-center gap-3 px-4 py-3 hover:bg-surface-2/60 sm:px-5">
                            <span className="flex min-w-0 flex-1 flex-col gap-1">
                                <span className="flex flex-wrap items-center justify-between gap-2">
                                    <span className="text-callout font-semibold text-fg tabular-nums">
                                        {longDate(visit.date, locale)}, {visit.time}
                                    </span>
                                    <StatusBadge status={visit.status} />
                                </span>
                                <span className="text-footnote wrap-break-word text-fg-2">
                                    {[visit.patientName, visit.serviceName, visit.doctorName, visit.price === null ? null : visit.price === 0 ? t('Free') : formatMoney(visit.price, locale)].filter(Boolean).join(' · ')}
                                </span>
                                {visit.note && <span className="text-footnote whitespace-pre-line text-fg-3 [overflow-wrap:anywhere]">{visit.note}</span>}
                            </span>
                            <ChevronRight className="size-4 shrink-0 text-fg-3" aria-hidden="true" />
                        </Link>
                    </li>
                ))}
            </ul>
        </section>
    );
}

/** What is left of deleted visits. There is nothing more to open. */
function EarlierServices({ services }: { services: Visits['earlier'] }) {
    const t = useT();
    const locale = useLocale();

    return (
        <section className="flex flex-col gap-2">
            <h2 className="px-1 text-footnote font-medium text-fg-3">{t('Earlier services')}</h2>
            <ul className="divide-y divide-separator overflow-hidden rounded-xl bg-surface shadow-card">
                {services.map((service, index) => (
                    <li key={index} className="flex flex-col gap-0.5 px-4 py-3 sm:flex-row sm:items-baseline sm:justify-between sm:gap-4 sm:px-5">
                        <span className="text-callout font-semibold wrap-break-word text-fg">{service.serviceName ?? t('Visit')}</span>
                        <span className="text-footnote text-fg-2 tabular-nums sm:text-right">{[service.patientName, service.doctorName, fullDate(service.date, locale)].filter(Boolean).join(' · ')}</span>
                    </li>
                ))}
            </ul>
        </section>
    );
}

/** What the team keeps about the patient for itself. */
function Notes({ person, saved }: { person: string; saved: string }) {
    const t = useT();
    const form = useForm({ notes: saved });

    return (
        <form
            className="flex flex-col gap-3 rounded-xl bg-surface p-4 shadow-card sm:p-5"
            onSubmit={(event) => {
                event.preventDefault();
                form.patch(route('patients.notes', person), { preserveScroll: true, onSuccess: () => form.setDefaults() });
            }}
        >
            <TextArea
                label={t('Notes for the team')}
                hint={t('Patients do not see these notes. Do not write diagnoses or other health details here: these notes are not deleted automatically.')}
                value={form.data.notes}
                onChange={(event) => form.setData('notes', event.target.value)}
                error={form.errors.notes}
                maxLength={2000}
                rows={3}
            />
            {form.isDirty && (
                <Button type="submit" size="sm" className="self-start" loading={form.processing}>
                    {t('Save note')}
                </Button>
            )}
        </form>
    );
}

function Chats({ chats }: { chats: Chat[] }) {
    const t = useT();

    return (
        <section className="flex flex-col gap-2">
            <h2 className="px-1 text-footnote font-medium text-fg-3">{t('Chats')}</h2>
            <ul className="divide-y divide-separator overflow-hidden rounded-xl bg-surface shadow-card">
                {chats.map((chat) => {
                    const line = (
                        <>
                            <ChannelMark channel={chat.channel} />
                            <span className="min-w-0 flex-1">
                                <span className="block text-callout font-semibold text-fg">{CHANNEL_NAMES[chat.channel] ?? chat.channel}</span>
                                <span className="block text-footnote text-fg-3 tabular-nums">{chat.at}</span>
                            </span>
                            {!chat.open && <Badge tone="neutral">{t('Done')}</Badge>}
                        </>
                    );

                    return (
                        <li key={chat.id}>
                            {chat.url ? (
                                <Link href={chat.url} className="flex min-h-14 items-center gap-3 px-4 py-3 hover:bg-surface-2/60 sm:px-5">
                                    {line}
                                    <ChevronRight className="size-4 shrink-0 text-fg-3" aria-hidden="true" />
                                </Link>
                            ) : (
                                <div className="flex min-h-14 items-center gap-3 px-4 py-3 sm:px-5">{line}</div>
                            )}
                        </li>
                    );
                })}
            </ul>
        </section>
    );
}

/** Prints the records with their section and the page behind each link opened, also from the browser's own print menu. */
function usePrintableRecords() {
    useEffect(() => {
        let closed: HTMLDetailsElement[] = [];
        const open = () => {
            closed = [...document.querySelectorAll<HTMLDetailsElement>('.print-area details:not([open]), details:not([open]):has(.print-area)')];
            closed.forEach((details) => (details.open = true));
        };
        const close = () => closed.forEach((details) => (details.open = false));

        window.addEventListener('beforeprint', open);
        window.addEventListener('afterprint', close);

        return () => {
            window.removeEventListener('beforeprint', open);
            window.removeEventListener('afterprint', close);
        };
    }, []);
}

/** The question and the answer as they looked in the chat, with who, when and what was behind the link. */
function RecordCard({ record }: { record: ConsentRecord }) {
    const t = useT();
    const agreed = record.answer === 'granted';
    const Icon = agreed ? ShieldCheck : ShieldX;

    const details: [string, ReactNode][] = [
        [t('Patient'), record.name],
        [t('Phone'), record.phone],
        [t('Account'), [record.channel ? (CHANNEL_NAMES[record.channel] ?? record.channel) : null, record.account].filter(Boolean).join(' · ')],
        [t('Account ID'), record.accountId],
        [t('Clinic'), [record.clinicName, record.clinicAccount !== record.clinicName ? record.clinicAccount : null].filter(Boolean).join(' · ')],
        [t('Question sent'), record.askedAt],
        [t('Patient answered'), record.repliedAt],
        [t('Record saved'), record.savedAt],
        [t('Version of the text'), record.version],
        [t('Message IDs'), record.messageIds.length > 0 ? record.messageIds.map((id) => <span key={id} className="block text-caption">{id}</span>) : null],
    ];

    return (
        <article className="overflow-hidden rounded-xl bg-surface shadow-card print:not-first:break-before-page">
            <header className="flex items-start gap-3 border-b border-separator px-4 py-4 sm:px-5">
                <span className={cn('flex size-10 shrink-0 items-center justify-center rounded-full', agreed ? 'bg-success-soft text-success' : 'bg-surface-2 text-fg-2')}>
                    <Icon className="size-5" aria-hidden="true" />
                </span>
                <div className="min-w-0">
                    <h2 className="text-headline text-fg">{record.label}</h2>
                    <p className="text-footnote text-fg-2 tabular-nums">{record.repliedAt}</p>
                </div>
            </header>

            <div className="grid lg:grid-cols-2">
                <div className="flex flex-col gap-4 bg-surface-2/50 px-4 py-5 sm:px-5" aria-label={t('What was said in the chat')} role="group">
                    {record.question && <Bubble fromClinic author={record.clinicAccount ?? record.clinicName} text={record.question} at={record.askedAt} />}
                    <Bubble author={record.name ?? record.account} text={record.reply} at={record.repliedAt} channel={record.channel} />
                </div>
                <dl className="divide-y divide-separator border-t border-separator px-4 py-2 sm:px-5 lg:border-t-0 lg:border-l">
                    {details.map(([label, value]) =>
                        value ? (
                            <div key={label} className="flex flex-col gap-0.5 py-2.5 sm:flex-row sm:gap-4">
                                <dt className="shrink-0 text-footnote text-fg-3 sm:w-36">{label}</dt>
                                <dd className="min-w-0 text-footnote font-medium break-words text-fg tabular-nums [overflow-wrap:anywhere]">{value}</dd>
                            </div>
                        ) : null,
                    )}
                </dl>
            </div>

            {record.pageHtml && (
                <details className="group border-t border-separator px-4 py-3.5 sm:px-5">
                    <summary className="hit-area cursor-pointer text-footnote font-semibold text-accent">{t('The page behind the link, as it was then')}</summary>
                    <div className="legal-prose mt-3" dangerouslySetInnerHTML={{ __html: record.pageHtml }} />
                </details>
            )}
        </article>
    );
}

function Bubble({ fromClinic = false, author, text, at, channel }: { fromClinic?: boolean; author: string | null; text: string; at: string | null; channel?: string | null }) {
    return (
        <div className={cn('flex max-w-[92%] items-end gap-2', fromClinic ? 'flex-row-reverse self-end' : 'self-start')}>
            {channel && <ChannelMark channel={channel} />}
            <div className={cn('flex min-w-0 flex-col gap-1', fromClinic ? 'items-end' : 'items-start')}>
                {author && <span className="px-1 text-caption font-medium text-fg-3">{author}</span>}
                <p className={cn('print-bubble rounded-2xl px-3.5 py-2.5 text-callout leading-[1.45] whitespace-pre-line [overflow-wrap:anywhere]', fromClinic ? 'rounded-br-md bg-accent-soft text-fg' : 'rounded-bl-md bg-surface text-fg shadow-card')}>{text}</p>
                {at && <span className="px-1 text-caption text-fg-3 tabular-nums">{at}</span>}
            </div>
        </div>
    );
}
