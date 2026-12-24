import { router } from '@inertiajs/react';
import { FileX, MessagesSquare, Printer, ShieldCheck, ShieldX, Trash2, TriangleAlert } from 'lucide-react';
import { useState, type ReactNode } from 'react';
import { ChannelMark } from '@/Components/icons/ChannelMark';
import type { Consent } from '@/Components/inbox/consent';
import { Page } from '@/Components/Page';
import { PageHeader } from '@/Components/PageHeader';
import { Button, LinkButton } from '@/Components/ui/Button';
import { confirmDialog } from '@/Components/ui/Dialogs';
import { EmptyState } from '@/Components/ui/EmptyState';
import { cn } from '@/lib/cn';
import { useT } from '@/lib/i18n';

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

interface Props {
    person: {
        key: string;
        name: string | null;
        account: string | null;
        phone: string | null;
        channel: string;
        consent: Consent;
        wantsDeletion: boolean;
        chatUrl: string | null;
    };
    /** Newest first. */
    records: ConsentRecord[];
    /** Only the clinic's owner. */
    canDelete: boolean;
}

const CHANNEL_NAMES: Record<string, string> = { instagram: 'Instagram', facebook: 'Facebook', whatsapp: 'WhatsApp' };

/** One patient: what they answered about the AI assistant, with the saved record of each answer. */
export default function PatientShow({ person, records, canDelete }: Props) {
    const t = useT();
    const [deleting, setDeleting] = useState<'record' | 'all' | null>(null);
    const name = person.name ?? t('Patient');

    const deleteRecords = async () => {
        if (await confirmDialog({ title: t('Delete the consent record?'), message: t('You will no longer have proof of what this patient answered. This cannot be undone. If they write again, they will be asked again.'), confirmLabel: t('Delete') })) {
            router.delete(route('patients.records.destroy', person.key), { onStart: () => setDeleting('record'), onFinish: () => setDeleting(null) });
        }
    };

    const deleteAll = async () => {
        if (await confirmDialog({ title: t('Delete all data of :name?', { name }), message: t('Their chat, consent record and contact details are deleted for good. Booked visits stay in the calendar.'), confirmLabel: t('Delete everything') })) {
            router.delete(route('patients.destroy', person.key), { onStart: () => setDeleting('all'), onFinish: () => setDeleting(null) });
        }
    };

    return (
        <Page>
            <PageHeader
                back={{ href: route('patients.index'), label: t('Patients') }}
                title={name}
                subtitle={[CHANNEL_NAMES[person.channel], person.account !== name ? person.account : null, person.phone].filter(Boolean).join(' · ')}
                actions={
                    <>
                        {person.chatUrl && (
                            <LinkButton href={person.chatUrl} size="sm" variant="secondary" icon={<MessagesSquare className="size-4" />}>
                                {t('Open chat')}
                            </LinkButton>
                        )}
                        {records.length > 0 && (
                            <Button size="sm" variant="secondary" onClick={printRecords} icon={<Printer className="size-4" />}>
                                {t('Print or save as PDF')}
                            </Button>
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

                {records.length === 0 ? (
                    <EmptyState icon={<FileX />} title={person.consent.label} description={t('There is no saved answer from this patient, so the AI does not read their messages.')} />
                ) : (
                    <div className="print-area flex flex-col gap-5">
                        {records.map((record) => (
                            <RecordCard key={record.id} record={record} />
                        ))}
                    </div>
                )}

                {canDelete ? (
                    <section aria-labelledby="delete-title" className="flex flex-col gap-3 rounded-xl bg-surface p-4 shadow-card sm:p-5">
                        <div>
                            <h2 id="delete-title" className="text-headline text-fg">
                                {t('Delete data')}
                            </h2>
                            <p className="mt-1 text-footnote text-pretty text-fg-2">{t('Consent records are never deleted automatically. Only you, the owner, can delete them.')}</p>
                        </div>
                        <div className="flex flex-wrap gap-2">
                            {records.length > 0 && (
                                <Button variant="secondary" size="sm" loading={deleting === 'record'} disabled={deleting !== null} onClick={deleteRecords} icon={<ShieldX className="size-4" />}>
                                    {t('Delete only the record')}
                                </Button>
                            )}
                            <Button variant="danger-soft" size="sm" loading={deleting === 'all'} disabled={deleting !== null} onClick={deleteAll} icon={<Trash2 className="size-4" />}>
                                {t('Delete all their data')}
                            </Button>
                        </div>
                    </section>
                ) : (
                    <p className="px-1 text-footnote text-fg-3">{t('Only the clinic’s owner can delete a patient’s data.')}</p>
                )}
            </div>
        </Page>
    );
}

/** Prints the records with the page behind the link opened: it is part of what the patient agreed to. */
function printRecords() {
    const closed = [...document.querySelectorAll<HTMLDetailsElement>('.print-area details:not([open])')];
    closed.forEach((page) => (page.open = true));
    window.addEventListener('afterprint', () => closed.forEach((page) => (page.open = false)), { once: true });
    window.print();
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
