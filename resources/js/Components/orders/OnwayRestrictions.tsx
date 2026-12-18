import { usePage } from '@inertiajs/react';
import { ChevronDown, ExternalLink, TriangleAlert } from 'lucide-react';
import { cn } from '@/lib/cn';
import { useT } from '@/lib/i18n';
import type { SharedProps } from '@/types/global';

/** Onway's limit for goods sent without agreeing it in advance, in GEL tetri. */
const ADVANCE_LIMIT = 500_000;

const ITEMS = [
    'Cash, precious stones and metals.',
    'Goods worth more than 5,000 GEL without prior communication and warning (agree it with Onway in advance: they accept it at the sender’s responsibility or it must be insured).',
    'Easily breakable items: glass, ceramics and dishware.',
    'Food, plants and medicines.',
    'Chemical and flammable liquids, and paints.',
    'Construction materials, assembled furniture, used car parts and batteries.',
    'Parcels containing liquids, including alcoholic drinks.',
    'Parcels smaller than 10 cm (a parcel must be at least envelope-sized).',
    'Items prohibited by law, and items whose possession or transport leads to criminal or administrative liability.',
    'Items whose storage, shipping or transport creates an unreasonable financial or reputational risk for Onway (Onway may refuse them).',
];

/**
 * What Onway.ge does not carry (their "prohibited and restricted items" page). Onway does not open parcels and takes no
 * responsibility for these: the sender answers for them. A <details> disclosure, closed unless `defaultOpen`.
 */
export function OnwayRestrictions({ defaultOpen = false, className }: { defaultOpen?: boolean; className?: string }) {
    const t = useT();

    return (
        <details open={defaultOpen} className={cn('group rounded-xl bg-surface-2', className)}>
            <summary className="flex min-h-12 cursor-pointer list-none items-center justify-between gap-3 rounded-xl px-4 py-3 text-callout font-medium text-fg marker:content-none [&::-webkit-details-marker]:hidden focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent">
                <span>{t('What Onway can’t deliver')}</span>
                <ChevronDown className="size-4.5 shrink-0 text-fg-3 transition-transform duration-200 group-open:rotate-180" aria-hidden="true" />
            </summary>
            <div className="flex flex-col gap-3 px-4 pb-4">
                <p className="text-footnote text-fg-2">{t('Onway does not open parcels. Whether a parcel is allowed is the sender’s responsibility, and Onway is not responsible for damage or loss of these items.')}</p>
                <ul className="flex list-disc flex-col gap-1.5 pl-5 text-footnote text-fg marker:text-fg-3">
                    {ITEMS.map((item) => (
                        <li key={item} className="text-pretty">
                            {t(item)}
                        </li>
                    ))}
                </ul>
                <a href="https://onway.ge/Akrdzaluli_nivtebi" target="_blank" rel="noopener noreferrer" className="inline-flex w-fit items-center gap-1.5 text-footnote font-semibold text-accent hover:underline">
                    {t('Read it on onway.ge')}
                    <ExternalLink className="size-3.5" aria-hidden="true" />
                </a>
            </div>
        </details>
    );
}

/**
 * Not blocking: an order worth more than 5,000 GEL has to be agreed with Onway first (or insured). Onway's limit is in lari,
 * so shops selling in dollars or euros do not see it.
 */
export function OnwayValueWarning({ total }: { total: number }) {
    const t = useT();
    const currency = usePage<SharedProps>().props.shop?.currency;

    if (currency !== 'GEL' || total <= ADVANCE_LIMIT) {
        return null;
    }

    return (
        <p role="note" className="flex items-start gap-2 rounded-lg bg-warning-soft px-4 py-3 text-footnote text-warning">
            <TriangleAlert className="mt-0.5 size-4 shrink-0" aria-hidden="true" />
            <span className="text-pretty">{t('Orders above 5,000 ₾ must be agreed with Onway in advance (or insured).')}</span>
        </p>
    );
}
