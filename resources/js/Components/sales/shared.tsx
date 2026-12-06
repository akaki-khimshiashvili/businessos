import { useForm } from '@inertiajs/react';
import { ArrowUp, BadgePercent, Gift, Layers, Package, Percent, Sparkles, Tag, Truck, Wand2, type LucideIcon } from 'lucide-react';
import type { FormEvent } from 'react';
import { GlossIcon, type GlossTone } from '@/Components/ui/Glass';
import { Spinner } from '@/Components/ui/Spinner';
import { cn } from '@/lib/cn';
import { useT } from '@/lib/i18n';
import { localizeCurrency } from '@/lib/money';

export type PromotionType = 'percent' | 'amount_off' | 'fixed_price' | 'buy_get' | 'bundle' | 'order_discount' | 'free_delivery' | 'gift';

/** Every kind of sale, with a one-line example the owner recognises. */
export const SALE_TYPES: { value: PromotionType; label: string; example: string; icon: LucideIcon; tone: GlossTone }[] = [
    { value: 'percent', label: 'Percent off', example: '−20% on dresses', icon: Percent, tone: 'rose' },
    { value: 'buy_get', label: 'Buy X, get Y', example: '1+1, 2+1, second one −50%', icon: Layers, tone: 'amber' },
    { value: 'amount_off', label: 'Amount off', example: '10 ₾ off each item', icon: Tag, tone: 'green' },
    { value: 'fixed_price', label: 'Special price', example: 'Everything for 50 ₾', icon: BadgePercent, tone: 'blue' },
    { value: 'bundle', label: 'Bundle price', example: '3 for 100 ₾', icon: Package, tone: 'teal' },
    { value: 'order_discount', label: 'Order discount', example: '−10% on orders from 200 ₾', icon: Sparkles, tone: 'steel' },
    { value: 'free_delivery', label: 'Free delivery', example: 'Free delivery from 150 ₾', icon: Truck, tone: 'green' },
    { value: 'gift', label: 'Free gift', example: 'A gift with every order', icon: Gift, tone: 'rose' },
];

export function saleType(type: PromotionType) {
    return SALE_TYPES.find((entry) => entry.value === type) ?? SALE_TYPES[0];
}

/** Ready-made descriptions the owner can tap to start from. */
const SUGGESTIONS = ['1+1 on all dresses until Sunday', '−20% on jeans this weekend', 'Any 2 items for 150 ₾', 'Free delivery from 150 ₾'];

/**
 * The owner writes the sale in their own words; the AI fills in the form (nothing is saved until they check it and save).
 * A chat-style composer: the send button sits in the field, and a few examples can be tapped to start from.
 */
export function DescribeSale({ initialText = '', compact = false, className }: { initialText?: string; compact?: boolean; className?: string }) {
    const t = useT();
    const form = useForm({ text: initialText });
    const canSend = form.data.text.trim().length >= 3 && !form.processing;

    const submit = (event: FormEvent) => {
        event.preventDefault();

        if (canSend) {
            form.post(route('sales.draft'), { preserveScroll: true });
        }
    };

    return (
        <form onSubmit={submit} className={cn('flex flex-col gap-4 rounded-xl bg-surface p-5 shadow-card sm:p-6', className)}>
            <div className="flex items-start gap-3">
                <GlossIcon tone="blue" size="md">
                    <Wand2 />
                </GlossIcon>
                <div className="min-w-0">
                    <h2 className="text-headline text-fg">{t('Tell the AI about your sale')}</h2>
                    {!compact && <p className="mt-0.5 max-w-prose text-footnote text-fg-2">{t('Write it like a post: what is on sale, the deal, and until when. The form fills in for you to check.')}</p>}
                </div>
            </div>

            <div className="relative rounded-xl bg-surface-2 shadow-[inset_0_0_0_1px_var(--line)] transition-shadow duration-150 focus-within:shadow-[inset_0_0_0_2px_var(--accent)]">
                <label className="sr-only" htmlFor="describe-sale">
                    {t('Describe the sale')}
                </label>
                <textarea
                    id="describe-sale"
                    value={form.data.text}
                    onChange={(event) => form.setData('text', event.target.value)}
                    onKeyDown={(event) => {
                        if (event.key === 'Enter' && !event.shiftKey) {
                            submit(event);
                        }
                    }}
                    rows={compact ? 2 : 3}
                    maxLength={1000}
                    placeholder={localizeCurrency(t('e.g. 1+1 on all dresses until Sunday, free delivery from 150 ₾'))}
                    className="block w-full resize-none bg-transparent px-4 pt-3.5 pr-16 pb-3.5 text-body text-fg outline-none placeholder:text-fg-3"
                />
                <button
                    type="submit"
                    disabled={!canSend}
                    aria-label={t('Fill in the sale')}
                    title={t('Fill in the sale')}
                    className="pressable absolute right-2.5 bottom-2.5 flex size-10 items-center justify-center rounded-full bg-accent text-accent-fg shadow-[0_6px_16px_-8px_var(--accent)] transition-opacity duration-150 disabled:opacity-35"
                >
                    {form.processing ? <Spinner className="size-4.5" /> : <ArrowUp className="size-5" strokeWidth={2.4} aria-hidden="true" />}
                </button>
            </div>

            {form.errors.text && <p className="-mt-2 text-footnote text-danger">{form.errors.text}</p>}

            {!compact && (
                <div className="flex flex-wrap items-center gap-2">
                    <span className="text-footnote text-fg-3">{t('Try:')}</span>
                    {SUGGESTIONS.map((suggestion) => (
                        <button
                            key={suggestion}
                            type="button"
                            onClick={() => form.setData('text', localizeCurrency(t(suggestion)))}
                            className="pressable inline-flex h-8 items-center rounded-full bg-surface-2 px-3 text-footnote font-medium text-fg-2 transition-colors duration-150 hover:bg-surface-3 hover:text-fg"
                        >
                            {localizeCurrency(t(suggestion))}
                        </button>
                    ))}
                </div>
            )}
        </form>
    );
}
