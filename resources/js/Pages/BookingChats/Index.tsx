import { Link } from '@inertiajs/react';
import { CalendarDays, ChevronDown, Clock, MessagesSquare, Phone, Search, UserRound, X, type LucideIcon } from 'lucide-react';
import type { ReactNode } from 'react';
import { useEffect, useMemo, useRef, useState } from 'react';
import { PatientContact } from '@/Components/clinic/shared';
import { ChannelIcon } from '@/Components/orders/shared';
import type { ChatChannel } from '@/Components/inbox/shared';
import { Page } from '@/Components/Page';
import { PageHeader } from '@/Components/PageHeader';
import { Badge } from '@/Components/ui/Badge';
import { EmptyState } from '@/Components/ui/EmptyState';
import { addDays, longDate, weekdayOf, WEEKDAYS } from '@/lib/clinic';
import { cn } from '@/lib/cn';
import { useLocale, useT } from '@/lib/i18n';
import { useServiceIcon } from '@/lib/shop';
import { useDebouncedSearch } from '@/lib/search';

interface KeptChat {
    id: number;
    appointmentId: number;
    conversationId: number | null;
    channel: ChatChannel;
    patientName: string;
    patientPhone: string | null;
    contactName: string | null;
    serviceName: string | null;
    doctorName: string | null;
    status: string;
    date: string;
    dateLabel: string;
    time: string;
    endTime: string;
    isOver: boolean;
    message: { text: string; canSend: boolean; tel: string | null };
    messages: { fromShop: boolean; text: string; byAssistant: boolean }[];
    messagesTotal: number;
}

interface Props {
    chats: KeptChat[];
    today: string;
    keptDays: number;
}

const STATUSES: Record<string, { label: string; tone: 'neutral' | 'accent' | 'success' | 'warning' | 'danger' }> = {
    pending: { label: 'Waiting for confirmation', tone: 'warning' },
    confirmed: { label: 'Confirmed', tone: 'success' },
    arrived: { label: 'Arrived', tone: 'accent' },
    completed: { label: 'Visit done', tone: 'neutral' },
    no_show: { label: 'Did not come', tone: 'danger' },
    cancelled: { label: 'Cancelled', tone: 'danger' },
};

const fold = (text: string) => text.toLowerCase().normalize('NFKD').replace(/[\u0300-\u036f\s+()-]/g, '');

export default function BookingChatsIndex({ chats, today, keptDays }: Props) {
    const t = useT();
    const locale = useLocale();
    const search = useDebouncedSearch();
    const query = search.applied;
    const [day, setDay] = useState<string | null>(null);
    const [status, setStatus] = useState<string | null>(null);

    const needle = fold(query);
    const searched = useMemo(
        () =>
            chats.filter(
                (chat) =>
                    needle === '' ||
                    fold([chat.patientName, chat.contactName ?? '', chat.patientPhone ?? '', chat.serviceName ?? '', chat.doctorName ?? '', ...chat.messages.map((message) => message.text)].join(' ')).includes(needle),
            ),
        [chats, needle],
    );

    // The status pills show only statuses that exist in the search result, each with its count.
    const statusCounts = useMemo(() => {
        const counts = new Map<string, number>();

        for (const chat of searched) {
            counts.set(chat.status, (counts.get(chat.status) ?? 0) + 1);
        }

        return Object.keys(STATUSES).filter((key) => counts.has(key)).map((key) => ({ key, count: counts.get(key) ?? 0 }));
    }, [searched]);
    const activeStatus = status !== null && statusCounts.some((entry) => entry.key === status) ? status : null;
    const found = useMemo(() => (activeStatus === null ? searched : searched.filter((chat) => chat.status === activeStatus)), [searched, activeStatus]);

    // The days that have a booking (after the search), in order; each day lists its patients by time.
    const days = useMemo(() => {
        const byDay = new Map<string, KeptChat[]>();

        for (const chat of found) {
            byDay.set(chat.date, [...(byDay.get(chat.date) ?? []), chat]);
        }

        return [...byDay.entries()].sort(([a], [b]) => a.localeCompare(b)).map(([date, list]) => ({ date, list: list.sort((a, b) => a.time.localeCompare(b.time)) }));
    }, [found]);

    const shown = day === null ? days : days.filter((entry) => entry.date === day);
    const relative = (date: string) => (date === today ? t('Today') : date === addDays(today, 1) ? t('Tomorrow') : date < today ? t('Past') : null);

    return (
        <Page>
            <PageHeader title={t('Booking chats')} subtitle={t('The chat each visit was booked in, so you can write back if something changes. It is deleted :count days after the visit.', { count: keptDays })} />

            {chats.length === 0 ? (
                <EmptyState icon={<MessagesSquare />} title={t('No booking chats yet')} description={t('When the assistant books a visit in an Instagram, Facebook or WhatsApp chat, the chat is kept here until after the visit.')} />
            ) : (
                <div className="flex flex-col gap-5">
                    <form
                        role="search"
                        onSubmit={(event) => {
                            event.preventDefault();
                            search.commit();
                        }}
                        className="relative"
                    >
                        <Search className="pointer-events-none absolute top-1/2 left-4 size-[1.125rem] -translate-y-1/2 text-fg-3" aria-hidden="true" />
                        <input
                            type="search"
                            value={search.typed}
                            onChange={(event) => search.type(event.target.value)}
                            onKeyDown={(event) => event.key === 'Escape' && search.commit('')}
                            autoComplete="off"
                            spellCheck={false}
                            placeholder={t('Search by name, phone, service, doctor or message')}
                            aria-label={t('Search booking chats')}
                            className="h-12 w-full appearance-none rounded-2xl border border-transparent bg-surface pr-12 pl-11 text-callout text-fg shadow-card outline-none transition-[border-color,box-shadow] placeholder:text-fg-3 focus:border-accent focus:shadow-[0_0_0_4px_var(--accent-soft)] [&::-webkit-search-cancel-button]:hidden"
                        />
                        {search.typed && (
                            <button type="button" aria-label={t('Clear')} onClick={() => search.commit('')} className="pressable absolute top-1/2 right-1.5 flex size-10 -translate-y-1/2 items-center justify-center rounded-full text-fg-3">
                                <span className="flex size-5 items-center justify-center rounded-full bg-fg-3/25">
                                    <X className="size-3" aria-hidden="true" />
                                </span>
                            </button>
                        )}
                        <p className="sr-only" aria-live="polite">
                            {t(':count results', { count: found.length })}
                        </p>
                    </form>

                    {statusCounts.length > 1 && (
                        <div role="group" aria-label={t('Status')} className="flex flex-wrap gap-2">
                            {[{ key: null as string | null, label: t('All'), count: searched.length }, ...statusCounts.map((entry) => ({ key: entry.key as string | null, label: t(STATUSES[entry.key].label), count: entry.count }))].map((pill) => (
                                <button
                                    key={pill.key ?? 'all'}
                                    type="button"
                                    aria-pressed={activeStatus === pill.key}
                                    onClick={() => {
                                        setStatus(pill.key);
                                        setDay(null);
                                    }}
                                    className={cn(
                                        'pressable inline-flex min-h-10 items-center gap-2 rounded-full px-4 text-footnote font-semibold transition-colors duration-150',
                                        activeStatus === pill.key ? 'bg-accent text-accent-fg' : 'bg-surface text-fg-2 shadow-card hover:text-fg',
                                    )}
                                >
                                    {pill.label}
                                    <span className={cn('tabular-nums', activeStatus === pill.key ? 'text-accent-fg/80' : 'text-fg-3')}>{pill.count}</span>
                                </button>
                            ))}
                        </div>
                    )}

                    {days.length > 0 && (
                        <div role="group" aria-label={t('Days')} className="-mx-2 flex gap-2.5 overflow-x-auto px-2 pt-2.5 pb-1.5">
                            <DayChip active={day === null} onClick={() => setDay(null)} top={t('All')} big={String(found.length)} />
                            {days.map((entry) => (
                                <DayChip
                                    key={entry.date}
                                    active={day === entry.date}
                                    onClick={() => setDay(day === entry.date ? null : entry.date)}
                                    top={WEEKDAYS[locale === 'ka' ? 'ka' : 'en'][weekdayOf(entry.date) - 1].slice(0, 3)}
                                    big={String(Number(entry.date.slice(8)))}
                                    count={entry.list.length}
                                    today={entry.date === today}
                                    past={entry.date < today}
                                />
                            ))}
                        </div>
                    )}

                    {shown.length === 0 ? (
                        <EmptyState icon={<Search />} title={t('Nothing found')} description={t('Try a different name, phone number or word.')} className="py-10" />
                    ) : (
                        shown.map((entry) => (
                            <section key={entry.date} aria-labelledby={`day-${entry.date}`} className="flex flex-col gap-3">
                                <div className="flex items-baseline gap-2 px-1">
                                    <h2 id={`day-${entry.date}`} className="text-headline text-fg">
                                        {longDate(entry.date, locale)}
                                    </h2>
                                    {relative(entry.date) && <Badge tone={entry.date === today ? 'success' : 'neutral'}>{relative(entry.date)}</Badge>}
                                    <span className="ml-auto text-footnote text-fg-3">{t(':count patients', { count: entry.list.length })}</span>
                                </div>
                                <ul className="grid grid-cols-1 items-start gap-3 xl:grid-cols-2">
                                    {entry.list.map((chat) => (
                                        <PatientCard key={chat.id} chat={chat} />
                                    ))}
                                </ul>
                            </section>
                        ))
                    )}
                </div>
            )}
        </Page>
    );
}

function DayChip({ active, onClick, top, big, count, today, past }: { active: boolean; onClick: () => void; top: string; big: string; count?: number; today?: boolean; past?: boolean }) {
    return (
        <button
            type="button"
            aria-pressed={active}
            onClick={onClick}
            className={cn(
                'pressable relative flex h-[4.5rem] w-14 shrink-0 flex-col items-center justify-center rounded-2xl',
                active ? 'bg-accent text-accent-fg' : 'bg-surface text-fg shadow-card hover:bg-surface-2',
                past && !active && 'opacity-60',
            )}
        >
            <span className={cn('text-caption font-semibold uppercase', active ? 'text-accent-fg/80' : 'text-fg-3')}>{top}</span>
            <span className="text-title3 font-semibold tabular-nums">{big}</span>
            {count !== undefined && (
                <span className={cn('absolute -top-1.5 -right-1.5 flex size-5 items-center justify-center rounded-full text-caption font-semibold tabular-nums', active ? 'bg-surface text-accent' : 'bg-accent text-accent-fg')}>{count}</span>
            )}
            {today && <span className={cn('absolute bottom-1.5 size-1 rounded-full', active ? 'bg-accent-fg' : 'bg-accent')} aria-hidden="true" />}
        </button>
    );
}

const CHANNEL_NAMES: Record<ChatChannel, string> = { instagram: 'Instagram', facebook: 'Facebook', whatsapp: 'WhatsApp', other: 'Chat' };

/** One line of the card's list: a small icon tile, a quiet label and the value. */
function Detail({ icon: Icon, label, children }: { icon?: LucideIcon; label: string; children: ReactNode }) {
    return (
        <div className="flex items-center gap-3">
            <span className="flex size-9 shrink-0 items-center justify-center rounded-lg bg-surface-2 text-fg-2 [&>svg]:size-[1.125rem]" aria-hidden="true">
                {Icon ? <Icon /> : null}
            </span>
            <div className="flex min-w-0 flex-1 flex-col">
                <dt className="text-caption text-fg-3">{label}</dt>
                <dd className="min-w-0 text-callout font-medium break-words text-fg">{children}</dd>
            </div>
        </div>
    );
}

function PatientCard({ chat }: { chat: KeptChat }) {
    const t = useT();
    const ServiceIcon = useServiceIcon();
    const [open, setOpen] = useState(false);
    const card = useRef<HTMLLIElement>(null);

    useEffect(() => {
        if (!open) {
            return;
        }

        const close = (event: Event) => {
            if (event instanceof KeyboardEvent ? event.key === 'Escape' : !card.current?.contains(event.target as Node)) {
                setOpen(false);
            }
        };

        document.addEventListener('keydown', close);
        document.addEventListener('pointerdown', close);

        return () => {
            document.removeEventListener('keydown', close);
            document.removeEventListener('pointerdown', close);
        };
    }, [open]);
    const status = STATUSES[chat.status] ?? { label: chat.status, tone: 'neutral' as const };

    return (
        <li ref={card} className={cn('relative self-start', open ? 'z-30' : 'z-0')}>
            <div className={cn('flex flex-col overflow-hidden rounded-2xl bg-surface shadow-card', chat.isOver && 'opacity-75', open && 'ring-1 ring-accent/40')}>
            <div className="flex items-center gap-3 px-4 pt-4">
                <span className="relative shrink-0">
                    <span className="flex size-12 items-center justify-center rounded-full bg-accent-soft text-headline font-semibold text-accent" aria-hidden="true">
                        {Array.from(chat.patientName.trim())[0]?.toUpperCase()}
                    </span>
                    {chat.channel !== 'other' && (
                        <span className="absolute -right-1 -bottom-1 flex size-5 items-center justify-center rounded-full bg-surface shadow-[0_0_0_2px_var(--surface)]">
                            <ChannelIcon channel={chat.channel} className="size-3.5" />
                        </span>
                    )}
                </span>
                <div className="min-w-0 flex-1">
                    <h3 className="text-callout font-semibold break-words text-fg">{chat.patientName}</h3>
                    <p className="text-footnote text-fg-3">{t('Booked in :channel', { channel: CHANNEL_NAMES[chat.channel] })}</p>
                </div>
                <Badge tone={status.tone} className="shrink-0">
                    {t(status.label)}
                </Badge>
            </div>

            <dl className="grid grid-cols-1 gap-x-4 gap-y-3 px-4 py-4 min-[480px]:grid-cols-2">
                <Detail icon={Clock} label={t('Time')}>
                    <span className="tabular-nums">
                        {chat.time} – {chat.endTime}
                    </span>
                </Detail>
                {chat.serviceName && (
                    <Detail icon={ServiceIcon} label={t('Service')}>
                        {chat.serviceName}
                    </Detail>
                )}
                {chat.doctorName && (
                    <Detail icon={UserRound} label={t('Doctor')}>
                        {chat.doctorName}
                    </Detail>
                )}
                {chat.patientPhone && (
                    <Detail icon={Phone} label={t('Phone')}>
                        <a href={chat.message.tel ?? undefined} className="tabular-nums hover:text-accent">
                            {chat.patientPhone}
                        </a>
                    </Detail>
                )}
            </dl>

            <button
                type="button"
                onClick={() => setOpen((value) => !value)}
                aria-expanded={open}
                className="pressable flex min-h-12 w-full items-center gap-2 border-t border-separator px-4 text-left text-footnote font-semibold text-accent hover:bg-surface-2"
            >
                <MessagesSquare className="size-4" aria-hidden="true" />
                <span className="flex-1">{open ? t('Hide the conversation') : t('Show the conversation')}</span>
                <span className="text-fg-3 tabular-nums">{chat.messagesTotal}</span>
                <ChevronDown className={cn('size-4.5 text-fg-3 transition-transform', open && 'rotate-180')} aria-hidden="true" />
            </button>

            </div>

            {/* The conversation floats over the cards below it, so the list never changes height. */}
            {open && (
                <div className="absolute inset-x-0 top-full z-30 mt-2 flex flex-col gap-4 rounded-2xl border border-line bg-surface p-4 shadow-[0_18px_48px_-12px_rgb(0_0_0/0.45)]">
                    {chat.messagesTotal > chat.messages.length && <p className="text-footnote text-fg-3">{t('Showing the last :count messages.', { count: chat.messages.length })}</p>}
                    <ol className="flex max-h-96 flex-col gap-1.5 overflow-y-auto">
                        {chat.messages.map((message, index) => (
                            <li key={index} className={cn('max-w-[85%] rounded-2xl px-3.5 py-2 text-callout whitespace-pre-wrap', message.fromShop ? 'self-end bg-accent text-accent-fg' : 'self-start bg-surface text-fg shadow-card')}>
                                {message.text}
                            </li>
                        ))}
                    </ol>
                    <PatientContact appointmentId={chat.appointmentId} message={chat.message} />
                    <div className="flex flex-wrap gap-4 text-footnote font-semibold">
                        <Link href={route('calendar.index', { appointment: chat.appointmentId })} className="inline-flex items-center gap-1.5 text-accent">
                            <CalendarDays className="size-4" aria-hidden="true" />
                            {t('Open the visit')}
                        </Link>
                        {chat.conversationId !== null && (
                            <Link href={route('inbox.show', chat.conversationId)} className="inline-flex items-center gap-1.5 text-accent">
                                <MessagesSquare className="size-4" aria-hidden="true" />
                                {t('Open the live chat')}
                            </Link>
                        )}
                    </div>
                </div>
            )}
        </li>
    );
}
