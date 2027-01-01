import { InfiniteScroll, Link, router } from '@inertiajs/react';
import { ChevronRight, SearchX, Trash2, UserRound, Users } from 'lucide-react';
import { ChannelMark } from '@/Components/icons/ChannelMark';
import { ConsentBadge, type Consent } from '@/Components/inbox/consent';
import { Page } from '@/Components/Page';
import { PageHeader } from '@/Components/PageHeader';
import { SearchField } from '@/Components/SearchField';
import { Badge } from '@/Components/ui/Badge';
import { Button } from '@/Components/ui/Button';
import { EmptyState } from '@/Components/ui/EmptyState';
import { fullDate, monthDay } from '@/lib/clinic';
import { cn } from '@/lib/cn';
import { useLocale, useT } from '@/lib/i18n';

type Filter = 'coming' | 'granted' | 'declined' | 'none';

interface Visit {
    date: string;
    /** Null for a visit deleted long ago: only its day is kept. */
    time: string | null;
    doctorName: string | null;
}

interface Person {
    /** "p12" (a contact), "c12" (a chat without one) or "r5" (a record whose chat is gone). */
    key: string;
    name: string | null;
    phone: string | null;
    /** Null for someone who never wrote. */
    channel: string | null;
    consent: Consent | null;
    wantsDeletion: boolean;
    next: Visit | null;
    /** Only when no visit is coming. */
    last: Visit | null;
    noShows: number;
}

interface Props {
    people: { data: Person[] };
    filters: { answer: Filter | null; q: string };
    counts: Record<Filter | 'all', number>;
}

/** Everyone who wrote to or booked with the clinic. */
export default function PatientsIndex({ people, filters, counts }: Props) {
    const t = useT();
    const locale = useLocale();

    const visit = (next: { answer?: Filter | null; q?: string }) => {
        const answer = next.answer !== undefined ? next.answer : filters.answer;
        const q = next.q ?? filters.q;

        router.get(route('patients.index'), { ...(answer ? { answer } : {}), ...(q ? { q } : {}) }, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
            only: ['people', 'filters', 'counts'],
            reset: ['people'],
        });
    };

    const options: { value: Filter | null; label: string; count: number }[] = [
        { value: null, label: t('All'), count: counts.all },
        { value: 'coming', label: t('Coming visit'), count: counts.coming },
        { value: 'granted', label: t('Agreed'), count: counts.granted },
        { value: 'declined', label: t('Said no'), count: counts.declined },
        { value: 'none', label: t('No answer yet'), count: counts.none },
    ];
    const when = (one: Visit) => [one.time !== null ? `${monthDay(one.date, locale)} ${one.time}` : fullDate(one.date, locale), one.doctorName].filter(Boolean).join(' · ');

    return (
        <Page>
            <PageHeader back={{ href: route('more'), label: t('More'), mobileOnly: true }} title={t('Patients')} subtitle={t('Everyone who wrote to you or booked a visit. Open a patient to see their visits, chats and notes.')} />

            <div role="group" aria-label={t('Show')} className="mb-4 flex flex-wrap gap-1.5">
                {options.map((option) => (
                    <button
                        key={option.value ?? 'all'}
                        type="button"
                        aria-pressed={filters.answer === option.value}
                        onClick={() => visit({ answer: option.value })}
                        className={cn(
                            'pressable inline-flex h-9 items-center gap-1.5 rounded-full px-3 text-footnote font-semibold ring-1 transition-[background-color,color,box-shadow] duration-150 ring-inset',
                            filters.answer === option.value ? 'bg-fg text-canvas ring-transparent' : 'bg-surface text-fg-2 ring-separator hover:text-fg',
                        )}
                    >
                        {option.label}
                        <span className="tabular-nums opacity-70">{option.count}</span>
                    </button>
                ))}
            </div>

            <SearchField value={filters.q} onSearch={(q) => visit({ q })} placeholder={t('Search by name or phone')} className="mb-4" />

            {people.data.length === 0 ? (
                counts.all === 0 ? (
                    <EmptyState icon={<Users />} title={t('No patients yet')} description={t('Patients appear here when they write to you or book a visit.')} />
                ) : (
                    <EmptyState icon={<SearchX />} title={t('Nothing found')} />
                )
            ) : (
                <InfiniteScroll
                    data="people"
                    buffer={400}
                    onlyNext
                    itemsElement="#patient-rows"
                    className="flex flex-col gap-4"
                    next={({ fetch, hasMore, loadingNext }) =>
                        hasMore ? (
                            <Button variant="secondary" size="sm" loading={loadingNext} onClick={fetch} className="self-center">
                                {t('Load more')}
                            </Button>
                        ) : null
                    }
                >
                    <ul id="patient-rows" className="divide-y divide-separator overflow-hidden rounded-xl bg-surface shadow-card">
                        {people.data.map((person) => (
                            <li key={person.key}>
                                <Link href={route('patients.show', person.key)} className="flex min-h-16 items-center gap-3 px-4 py-3 hover:bg-surface-2/60 sm:px-5">
                                    {person.channel ? (
                                        <ChannelMark channel={person.channel} />
                                    ) : (
                                        <span className="flex size-4 shrink-0 items-center justify-center text-fg-3">
                                            <UserRound className="size-4" aria-hidden="true" />
                                        </span>
                                    )}
                                    <span className="flex min-w-0 flex-1 flex-col items-start gap-1.5 sm:flex-row sm:items-center sm:gap-3">
                                        <span className="min-w-0 max-w-full sm:flex-1">
                                            <span className="block truncate text-callout font-semibold text-fg">{person.name ?? t('Patient')}</span>
                                            {person.phone && <span className="block text-footnote text-fg-3 tabular-nums">{person.phone}</span>}
                                            {person.next ? (
                                                <span className="block text-footnote font-medium text-fg-2 tabular-nums">{t('Next visit: :visit', { visit: when(person.next) })}</span>
                                            ) : (
                                                person.last && <span className="block text-footnote text-fg-3 tabular-nums">{t('Last visit: :visit', { visit: when(person.last) })}</span>
                                            )}
                                        </span>
                                        {(person.wantsDeletion || person.noShows > 0 || person.consent) && (
                                            <span className="flex max-w-full shrink-0 flex-wrap gap-1.5">
                                                {person.wantsDeletion && (
                                                    <Badge tone="danger">
                                                        <Trash2 className="size-3.5" aria-hidden="true" />
                                                        {t('Wants data deleted')}
                                                    </Badge>
                                                )}
                                                {person.noShows > 0 && <Badge tone="warning">{t('Did not come: :count', { count: person.noShows })}</Badge>}
                                                {person.consent && <ConsentBadge consent={person.consent} />}
                                            </span>
                                        )}
                                    </span>
                                    <ChevronRight className="size-4 shrink-0 text-fg-3" aria-hidden="true" />
                                </Link>
                            </li>
                        ))}
                    </ul>
                </InfiniteScroll>
            )}
        </Page>
    );
}
