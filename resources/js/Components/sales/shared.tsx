import { useForm } from '@inertiajs/react';
import { BadgePercent, Gift, Layers, Package, Percent, Sparkles, Tag, Truck, Wand2, type LucideIcon } from 'lucide-react';
import type { FormEvent } from 'react';
import { Button } from '@/Components/ui/Button';
import { GlossIcon, type GlossTone } from '@/Components/ui/Glass';
import { cn } from '@/lib/cn';
import { useT } from '@/lib/i18n';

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

/**
 * The owner writes the sale in their own words; the AI fills in the form (nothing is saved until they check it and save).
 */
export function DescribeSale({ initialText = '', compact = false }: { initialText?: string; compact?: boolean }) {
    const t = useT();
    const form = useForm({ text: initialText });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post(route('sales.draft'), { preserveScroll: true });
    };

    return (
        <form onSubmit={submit} className={cn('flex flex-col gap-3 rounded-3xl bg-accent-soft/60 p-4 shadow-[inset_0_0_0_1px_var(--line)] sm:p-5', compact && 'gap-2.5')}>
            <div className="flex items-center gap-3">
                <GlossIcon tone="blue" size="sm">
                    <Wand2 />
                </GlossIcon>
                <div className="min-w-0">
                    <h2 className="text-headline text-fg">{t('Tell the AI about your sale')}</h2>
                    {!compact && <p className="text-footnote text-fg-2">{t('Write it like a post: what is on sale, the deal, and until when. The form fills in for you to check.')}</p>}
                </div>
            </div>
            <div className="flex flex-col gap-2 sm:flex-row sm:items-end">
                <label className="sr-only" htmlFor="describe-sale">
                    {t('Describe the sale')}
                </label>
                <textarea
                    id="describe-sale"
                    value={form.data.text}
                    onChange={(event) => form.setData('text', event.target.value)}
                    onKeyDown={(event) => {
                        if (event.key === 'Enter' && (event.metaKey || event.ctrlKey)) {
                            submit(event);
                        }
                    }}
                    rows={2}
                    maxLength={1000}
                    placeholder={t('e.g. 1+1 on all dresses until Sunday, free delivery from 150 ₾')}
                    className="min-h-12 flex-1 resize-none rounded-2xl bg-surface px-4 py-3 text-body text-fg shadow-[inset_0_0_0_1px_var(--line)] outline-none placeholder:text-fg-3 focus:shadow-[inset_0_0_0_2px_var(--accent)]"
                />
                <Button type="submit" loading={form.processing} disabled={form.data.text.trim().length < 3} icon={<Sparkles className="size-4" />}>
                    {t('Fill in the sale')}
                </Button>
            </div>
            {form.errors.text && <p className="text-footnote text-danger">{form.errors.text}</p>}
        </form>
    );
}
