import { Link } from '@inertiajs/react';
import { Globe, MapPin, MessageCircle, Phone, Plus, Store, type LucideIcon } from 'lucide-react';
import type { ReactNode } from 'react';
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
    canEdit: boolean;
}

/** What an AI responder answers from besides its entries: contact details and the first message. */
export function KnowledgeOverview({ overview }: { overview: Overview }) {
    const t = useT();
    const fieldLink = (field: string) => (overview.canEdit ? `${route('settings.shop')}#field-${field}` : null);

    return (
        <div className="grid grid-cols-1 gap-3 lg:grid-cols-5">
            <Tile className="lg:col-span-3" icon={Store} title={t('Business information')} action={overview.canEdit && { href: route('settings.shop'), label: t('Edit') }}>
                <dl className="grid grid-cols-1 gap-2 sm:grid-cols-2">
                    <Fact icon={Store} label={t('Business name')} value={overview.name} href={fieldLink('name')} className="sm:col-span-2" />
                    <Fact icon={Phone} label={t('Phone')} value={overview.phone} href={fieldLink('phone')} />
                    <Fact icon={MapPin} label={t('City')} value={overview.city} href={fieldLink('city')} />
                    <Fact icon={MapPin} label={t('Address')} value={overview.address} href={fieldLink('address')} />
                    <Fact icon={Globe} label={t('Website address')} value={overview.websiteUrl} href={fieldLink('website')} />
                </dl>
            </Tile>

            <Tile className="lg:col-span-2" icon={MessageCircle} title={t('First message')} action={overview.canEdit && { href: `${route('settings.shop')}#first-message`, label: t('Edit') }}>
                {overview.aiIntro ? (
                    <p className="w-fit max-w-full rounded-2xl rounded-bl-md bg-accent-soft px-4 py-3 text-callout text-pretty whitespace-pre-line break-words text-fg">{overview.aiIntro}</p>
                ) : (
                    <p className="text-footnote text-pretty text-fg-3">{t('No first message written. The assistant starts with one short line of its own.')}</p>
                )}
            </Tile>
        </div>
    );
}

function Tile({ icon: Icon, title, action, className, children }: { icon: LucideIcon; title: string; action: false | { href: string; label: string }; className?: string; children: ReactNode }) {
    return (
        <section className={cn('flex min-w-0 flex-col gap-4 rounded-xl bg-surface p-4 shadow-card sm:p-5', className)}>
            <header className="flex items-center gap-3">
                <span className="flex size-9 shrink-0 items-center justify-center rounded-lg bg-accent-soft text-accent">
                    <Icon className="size-4.5" aria-hidden="true" />
                </span>
                <h3 className="min-w-0 flex-1 text-headline text-fg">{title}</h3>
                {action && (
                    <LinkButton href={action.href} prefetch={!action.href.includes('#')} variant="secondary" size="sm">
                        {action.label}
                    </LinkButton>
                )}
            </header>
            {children}
        </section>
    );
}

/** One field of the business information. An empty one links straight to its input, when this person may fill it in. */
function Fact({ icon: Icon, label, value, href, className }: { icon: LucideIcon; label: string; value: string | null; href: string | null; className?: string }) {
    const t = useT();

    return (
        <div className={cn('glass-well flex min-w-0 flex-col gap-1 rounded-xl px-4 py-3', className)}>
            <dt className="flex items-center gap-1.5 text-caption font-medium text-fg-3">
                <Icon className="size-3.5 shrink-0" aria-hidden="true" />
                {label}
            </dt>
            <dd className={cn('text-callout break-words', value ? 'font-medium text-fg' : 'text-fg-3')}>
                {value ? (
                    value
                ) : href ? (
                    <Link href={href} className="pressable hit-area -my-1 flex min-h-9 items-center justify-between gap-2 rounded-lg py-1">
                        <span>{t('Not filled in')}</span>
                        <span className="flex items-center gap-1 text-footnote font-semibold text-accent">
                            <Plus className="size-4" aria-hidden="true" />
                            {t('Add')}
                        </span>
                    </Link>
                ) : (
                    t('Not filled in')
                )}
            </dd>
        </div>
    );
}
