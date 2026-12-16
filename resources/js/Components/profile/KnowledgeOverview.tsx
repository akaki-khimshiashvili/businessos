import { Briefcase, Globe, MapPin, MessageCircle, Phone, Store, type LucideIcon } from 'lucide-react';
import { useState, type ReactNode } from 'react';
import { LinkButton } from '@/Components/ui/Button';
import { cn } from '@/lib/cn';
import { useT } from '@/lib/i18n';

export interface Overview {
    name: string;
    phone: string | null;
    city: string | null;
    address: string | null;
    websiteUrl: string | null;
    aiIntro: string | null;
    services: { id: number; name: string; description: string | null }[];
    canEdit: boolean;
}

const COLLAPSED_SERVICES = 6;

/** What an AI responder answers from besides its notes: contact details, the first message and the services. */
export function KnowledgeOverview({ overview }: { overview: Overview }) {
    const t = useT();
    const [all, setAll] = useState(false);
    const services = all ? overview.services : overview.services.slice(0, COLLAPSED_SERVICES);
    const place = [overview.address, overview.city].filter(Boolean).join(', ');

    return (
        <div className="grid grid-cols-1 gap-3 lg:grid-cols-5">
            <Tile className="lg:col-span-3" icon={Store} title={t('Business information')} action={overview.canEdit && { href: route('settings.shop'), label: t('Edit') }}>
                <dl className="grid grid-cols-1 gap-2 sm:grid-cols-2">
                    <Fact icon={Store} label={t('Business name')} value={overview.name} />
                    <Fact icon={Phone} label={t('Phone')} value={overview.phone} />
                    <Fact icon={MapPin} label={t('Address')} value={place || null} />
                    <Fact icon={Globe} label={t('Website address')} value={overview.websiteUrl} />
                </dl>
            </Tile>

            <Tile className="lg:col-span-2" icon={MessageCircle} title={t('First message')} action={overview.canEdit && { href: `${route('settings.shop')}#first-message`, label: t('Edit') }}>
                {overview.aiIntro ? (
                    <p className="w-fit max-w-full rounded-2xl rounded-bl-md bg-accent-soft px-4 py-3 text-callout text-pretty whitespace-pre-line break-words text-fg">{overview.aiIntro}</p>
                ) : (
                    <p className="text-footnote text-pretty text-fg-3">{t('No first message written. The assistant starts with one short line of its own.')}</p>
                )}
            </Tile>

            <Tile className="lg:col-span-5" icon={Briefcase} title={t('Services')} count={overview.services.length} action={{ href: route('services.index'), label: t('Manage') }}>
                {overview.services.length === 0 ? (
                    <p className="text-footnote text-pretty text-fg-3">{t('No services yet. Add what you offer, so the AI can tell customers about it.')}</p>
                ) : (
                    <>
                        <ul className="grid grid-cols-1 gap-2 sm:grid-cols-2 2xl:grid-cols-3">
                            {services.map((service) => (
                                <li key={service.id} className="glass-well min-w-0 rounded-xl p-4">
                                    <h4 className="text-callout font-semibold text-pretty break-words text-fg">{service.name}</h4>
                                    {service.description && <p className="mt-1 line-clamp-4 text-footnote whitespace-pre-line break-words text-fg-2">{service.description}</p>}
                                </li>
                            ))}
                        </ul>
                        {overview.services.length > COLLAPSED_SERVICES && (
                            <button type="button" onClick={() => setAll(!all)} aria-expanded={all} className="pressable flex h-10 w-fit items-center rounded-lg px-2 text-footnote font-semibold text-accent hover:bg-accent-soft">
                                {all ? t('Show less') : t('Show all :count', { count: overview.services.length })}
                            </button>
                        )}
                    </>
                )}
            </Tile>
        </div>
    );
}

function Tile({ icon: Icon, title, count, action, className, children }: { icon: LucideIcon; title: string; count?: number; action: false | { href: string; label: string }; className?: string; children: ReactNode }) {
    return (
        <section className={cn('flex min-w-0 flex-col gap-4 rounded-xl bg-surface p-4 shadow-card sm:p-5', className)}>
            <header className="flex items-center gap-3">
                <span className="flex size-9 shrink-0 items-center justify-center rounded-lg bg-accent-soft text-accent">
                    <Icon className="size-4.5" aria-hidden="true" />
                </span>
                <h3 className="min-w-0 flex-1 text-headline text-fg">
                    {title}
                    {count !== undefined && count > 0 && <span className="ml-2 text-footnote font-medium text-fg-3 tabular-nums">{count}</span>}
                </h3>
                {action && (
                    <LinkButton href={action.href} variant="secondary" size="sm">
                        {action.label}
                    </LinkButton>
                )}
            </header>
            {children}
        </section>
    );
}

function Fact({ icon: Icon, label, value }: { icon: LucideIcon; label: string; value: string | null }) {
    const t = useT();

    return (
        <div className="glass-well flex min-w-0 flex-col gap-1 rounded-xl px-4 py-3">
            <dt className="flex items-center gap-1.5 text-caption font-medium text-fg-3">
                <Icon className="size-3.5 shrink-0" aria-hidden="true" />
                {label}
            </dt>
            <dd className={cn('text-callout break-words', value ? 'font-medium text-fg' : 'text-fg-3')}>{value ?? t('Not filled in')}</dd>
        </div>
    );
}
