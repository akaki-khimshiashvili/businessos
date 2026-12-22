import { confirmDialog } from '@/Components/ui/Dialogs';
import { router, useForm } from '@inertiajs/react';
import { Check, CircleAlert, Search, Sparkles, Trash2 } from 'lucide-react';
import { useMemo, useState, type FormEvent, type ReactNode } from 'react';
import { Page } from '@/Components/Page';
import { PageHeader } from '@/Components/PageHeader';
import { DescribeSale, SALE_TYPES, type PromotionType } from '@/Components/sales/shared';
import { Button } from '@/Components/ui/Button';
import { GlossIcon } from '@/Components/ui/Glass';
import { MenuSelect } from '@/Components/ui/MenuSelect';
import { SegmentedControl } from '@/Components/ui/SegmentedControl';
import { TextArea } from '@/Components/ui/TextArea';
import { TextField } from '@/Components/ui/TextField';
import { Toggle } from '@/Components/ui/Toggle';
import { cn } from '@/lib/cn';
import { useLocale, useT } from '@/lib/i18n';
import { formatMoney, localizeCurrency, parseMoney } from '@/lib/money';
import { useMoneyAdornment } from '@/lib/shop';

interface SaleForm {
    name: string;
    type: PromotionType;
    percent: string;
    amount: string;
    price: string;
    buy: string;
    get: string;
    get_mode: 'percent' | 'price';
    get_percent: string;
    get_price: string;
    discount_on: 'cheapest' | 'priciest';
    quantity: string;
    min_total: string;
    gift_product_id: number | null;
    all_products: boolean;
    product_ids: number[];
    starts_on: string;
    ends_on: string;
    is_active: boolean;
    note: string;
}

interface CatalogProduct {
    id: number;
    name: string;
    price: number;
    imageUrl: string | null;
    isActive: boolean;
}

interface Props {
    promotion: SaleForm;
    promotionId: number | null;
    products: CatalogProduct[];
    /** Set when the AI filled the form in from the owner's words. */
    ai: { key: string; text: string; understood: boolean; summary: string | null; unmatched: string[]; byAi: boolean } | null;
}

/** Kinds that need products to be picked (the order-wide ones may cover everything). */
const ITEM_KINDS: PromotionType[] = ['percent', 'amount_off', 'fixed_price', 'buy_get', 'bundle'];

function isoDate(date: Date): string {
    const local = new Date(date.getTime() - date.getTimezoneOffset() * 60000);

    return local.toISOString().slice(0, 10);
}

/**
 * A new AI draft reopens this same page: the key rebuilds the form, so it starts from the draft instead of keeping the
 * values that were on screen.
 */
export default function SaleEdit(props: Props) {
    return <SaleEditor key={props.ai?.key ?? `sale-${props.promotionId ?? 'new'}`} {...props} />;
}

function SaleEditor({ promotion, promotionId, products, ai }: Props) {
    const t = useT();
    const locale = useLocale();
    const isNew = promotionId === null;
    const form = useForm<SaleForm>(promotion);
    const { data, setData, errors } = form;
    const [query, setQuery] = useState('');

    const submit = (event: FormEvent) => {
        event.preventDefault();
        const options = { preserveScroll: true };
        isNew ? form.post(route('sales.store'), options) : form.put(route('sales.update', promotionId), options);
    };

    /** What one item costs with this sale (per-item kinds only), for the preview next to each product. */
    const salePrice = (price: number): number | null => {
        const percent = Number(data.percent);
        const amount = parseMoney(data.amount);
        const fixed = parseMoney(data.price);

        switch (data.type) {
            case 'percent':
                return percent > 0 ? Math.round((price * (100 - Math.min(percent, 100))) / 100) : null;
            case 'amount_off':
                return amount ? Math.max(0, price - amount) : null;
            case 'fixed_price':
                return fixed ? Math.min(price, fixed) : null;
            default:
                return null;
        }
    };

    const filtered = useMemo(() => {
        const needle = query.trim().toLocaleLowerCase();

        return needle === '' ? products : products.filter((product) => product.name.toLocaleLowerCase().includes(needle));
    }, [products, query]);

    const selected = new Set(data.product_ids);
    const toggleProduct = (id: number) =>
        setData('product_ids', selected.has(id) ? data.product_ids.filter((productId) => productId !== id) : [...data.product_ids, id]);

    const today = new Date();
    const plusDays = (days: number) => isoDate(new Date(today.getTime() + days * 86400000));
    const weekendEnd = () => isoDate(new Date(today.getTime() + ((7 - today.getDay()) % 7) * 86400000));
    const setDates = (starts: string, ends: string) => form.setData((current) => ({ ...current, starts_on: starts, ends_on: ends }));

    return (
        <Page>
            <PageHeader title={isNew ? t('New sale') : t('Edit sale')} back={{ href: route('sales.index'), label: t('Promotions') }} />

            {/* As wide as the form column under it (the side column is 24rem plus its gap). */}
            <div className="mb-6 flex flex-col gap-3 lg:mr-[26rem]">
                {ai && <AiResult ai={ai} />}
                {isNew && <DescribeSale initialText={ai?.text ?? ''} compact={ai !== null} />}
            </div>

            <form onSubmit={submit} noValidate className="flex flex-col gap-6 lg:grid lg:grid-cols-[minmax(0,1fr)_24rem] lg:items-start lg:gap-8">
                <div className="flex flex-col gap-6">
                    <Card title={t('Kind of sale')}>
                        <div role="radiogroup" aria-label={t('Kind of sale')} className="grid grid-cols-1 gap-2 sm:grid-cols-2">
                            {SALE_TYPES.map((kind) => {
                                const active = data.type === kind.value;

                                return (
                                    <button
                                        key={kind.value}
                                        type="button"
                                        role="radio"
                                        aria-checked={active}
                                        onClick={() => setData('type', kind.value)}
                                        className={cn(
                                            'pressable flex items-center gap-3 rounded-xl p-3 text-left transition-[background-color,box-shadow] duration-150',
                                            active ? 'bg-accent-soft shadow-[inset_0_0_0_2px_var(--accent)]' : 'bg-surface-2 hover:bg-surface-3',
                                        )}
                                    >
                                        <GlossIcon tone={kind.tone} size="sm" active={active}>
                                            <kind.icon />
                                        </GlossIcon>
                                        <span className="min-w-0 flex-1">
                                            <span className="block text-callout font-semibold text-fg">{t(kind.label)}</span>
                                            <span className="block text-footnote text-pretty text-fg-3">{localizeCurrency(t(kind.example))}</span>
                                        </span>
                                        {active && <Check className="size-4 shrink-0 text-accent" aria-hidden="true" />}
                                    </button>
                                );
                            })}
                        </div>
                    </Card>

                    <Card title={t('The deal')}>
                        <DealFields data={data} setData={setData} errors={errors} products={products} />
                    </Card>

                    <Card
                        title={t('Products')}
                        aside={!data.all_products && <span className="text-footnote text-fg-3 tabular-nums">{t(':count chosen', { count: data.product_ids.length })}</span>}
                    >
                        <Toggle checked={data.all_products} onChange={(checked) => setData('all_products', checked)} label={t('All products')} description={t('Also products you add later.')} />
                        {!data.all_products && (
                            <>
                                <label className="relative block">
                                    <span className="sr-only">{t('Search products')}</span>
                                    <Search className="pointer-events-none absolute top-1/2 left-4 size-4 -translate-y-1/2 text-fg-3" aria-hidden="true" />
                                    <input
                                        type="search"
                                        value={query}
                                        onChange={(event) => setQuery(event.target.value)}
                                        placeholder={t('Search products')}
                                        className="h-12 w-full rounded-lg bg-surface-2 pr-4 pl-11 text-body text-fg outline-none placeholder:text-fg-3 focus:shadow-[inset_0_0_0_2px_var(--accent)]"
                                    />
                                </label>
                                <ul className="flex max-h-[26rem] flex-col gap-1 overflow-y-auto pr-1">
                                    {filtered.map((product) => {
                                        const checked = selected.has(product.id);
                                        const preview = ITEM_KINDS.includes(data.type) ? salePrice(product.price) : null;

                                        return (
                                            <li key={product.id}>
                                                <label
                                                    className={cn(
                                                        'flex cursor-pointer items-center gap-3 rounded-xl p-2 transition-colors duration-150',
                                                        checked ? 'bg-accent-soft' : 'hover:bg-fg/4',
                                                    )}
                                                >
                                                    <input type="checkbox" checked={checked} onChange={() => toggleProduct(product.id)} className="size-5 shrink-0 accent-[var(--accent)]" />
                                                    {product.imageUrl ? (
                                                        <img src={product.imageUrl} alt="" loading="lazy" className="size-10 shrink-0 rounded-lg object-cover" />
                                                    ) : (
                                                        <span className="size-10 shrink-0 rounded-lg bg-surface-2" aria-hidden="true" />
                                                    )}
                                                    <span className="min-w-0 flex-1">
                                                        <span className="block text-callout text-pretty text-fg">{product.name}</span>
                                                        {!product.isActive && <span className="text-caption text-fg-3">{t('Hidden from buyers')}</span>}
                                                    </span>
                                                    <span className="shrink-0 text-right text-footnote tabular-nums">
                                                        {preview !== null && preview < product.price ? (
                                                            <>
                                                                <span className="block font-semibold text-success">{formatMoney(preview, locale)}</span>
                                                                <span className="block text-fg-3 line-through">{formatMoney(product.price, locale)}</span>
                                                            </>
                                                        ) : (
                                                            <span className="text-fg-2">{formatMoney(product.price, locale)}</span>
                                                        )}
                                                    </span>
                                                </label>
                                            </li>
                                        );
                                    })}
                                    {filtered.length === 0 && <li className="p-3 text-footnote text-fg-3">{t('No products match.')}</li>}
                                </ul>
                                {errors.product_ids && <p className="text-footnote text-danger">{errors.product_ids}</p>}
                            </>
                        )}
                    </Card>
                </div>

                <div className="flex flex-col gap-6 lg:sticky lg:top-6">
                    <Card>
                        <TextField
                            label={t('Name')}
                            value={data.name}
                            onChange={(event) => setData('name', event.target.value)}
                            error={errors.name}
                            placeholder={t('e.g. Black Friday')}
                            hint={t('Buyers may hear it from the AI assistant.')}
                        />
                    </Card>

                    <Card title={t('When')}>
                        <div className="flex flex-wrap gap-2">
                            <QuickDate onClick={() => setDates(isoDate(today), isoDate(today))}>{t('Today only')}</QuickDate>
                            <QuickDate onClick={() => setDates(isoDate(today), weekendEnd())}>{t('Until Sunday')}</QuickDate>
                            <QuickDate onClick={() => setDates(isoDate(today), plusDays(6))}>{t('One week')}</QuickDate>
                            <QuickDate onClick={() => setDates('', '')}>{t('No end date')}</QuickDate>
                        </div>
                        <div className="grid grid-cols-2 gap-3">
                            <TextField label={t('First day')} type="date" value={data.starts_on} onChange={(event) => setData('starts_on', event.target.value)} error={errors.starts_on} />
                            <TextField label={t('Last day')} type="date" value={data.ends_on} onChange={(event) => setData('ends_on', event.target.value)} error={errors.ends_on} />
                        </div>
                        <p className="text-footnote text-fg-3">{t('Empty first day: starts now. Empty last day: runs until you pause it.')}</p>
                    </Card>

                    <Card>
                        <TextArea
                            label={t('Conditions (optional)')}
                            value={data.note}
                            onChange={(event) => setData('note', event.target.value)}
                            error={errors.note}
                            rows={2}
                            maxLength={500}
                            placeholder={t('e.g. Only for online orders, while stock lasts')}
                        />
                        <Toggle
                            checked={data.is_active}
                            onChange={(checked) => setData('is_active', checked)}
                            label={t('Sale is on')}
                            description={t('Turn it off to pause the sale without deleting it.')}
                        />
                        <Button type="submit" fullWidth loading={form.processing}>
                            {t('Save sale')}
                        </Button>
                        {!isNew && (
                            <Button
                                variant="danger-soft"
                                fullWidth
                                icon={<Trash2 className="size-4" />}
                                onClick={async () => {
                                    if (await confirmDialog({ message: t('Delete this sale? Prices go back to normal.'), confirmLabel: t('Delete sale') })) {
                                        router.delete(route('sales.destroy', promotionId));
                                    }
                                }}
                            >
                                {t('Delete sale')}
                            </Button>
                        )}
                    </Card>
                </div>
            </form>
        </Page>
    );
}

/** The numbers each kind of sale needs. */
function DealFields({
    data,
    setData,
    errors,
    products,
}: {
    data: SaleForm;
    setData: <K extends keyof SaleForm>(key: K, value: SaleForm[K]) => void;
    errors: Partial<Record<keyof SaleForm, string>>;
    products: CatalogProduct[];
}) {
    const t = useT();
    const locale = useLocale();
    const moneyField = useMoneyAdornment();
    const percentSign = <span className="pr-4 text-body text-fg-3 select-none">%</span>;
    const minimum = (
        <TextField
            label={t('Minimum order (optional)')}
            inputMode="decimal"
            value={data.min_total}
            onChange={(event) => setData('min_total', event.target.value)}
            error={errors.min_total}
            placeholder="0"
            {...moneyField}
        />
    );

    switch (data.type) {
        case 'percent':
            return (
                <TextField label={t('Discount')} inputMode="numeric" value={data.percent} onChange={(event) => setData('percent', event.target.value)} error={errors.percent} placeholder="20" trailing={percentSign} />
            );
        case 'amount_off':
            return <TextField label={t('Off each item')} inputMode="decimal" value={data.amount} onChange={(event) => setData('amount', event.target.value)} error={errors.amount} placeholder="10" {...moneyField} />;
        case 'fixed_price':
            return <TextField label={t('New price of each item')} inputMode="decimal" value={data.price} onChange={(event) => setData('price', event.target.value)} error={errors.price} placeholder="50" {...moneyField} />;
        case 'buy_get': {
            const buy = Math.max(1, Number(data.buy) || 1);
            const get = Math.max(1, Number(data.get) || 1);
            const byPrice = data.get_mode === 'price';
            const priciest = data.discount_on === 'priciest';
            // A worked example with made-up prices, most expensive first, so the owner sees what the buyer pays.
            const sample = Array.from({ length: Math.min(buy + get, 6) }, (_, index) => [12000, 8000, 6000, 4000, 3000, 2000][index]);
            const discounted = priciest ? sample.slice(0, get) : sample.slice(-get);
            const setPrice = parseMoney(data.get_price);
            const saved = discounted.reduce(
                (sum, price) => sum + (byPrice ? Math.max(0, price - (setPrice ?? price)) : Math.round((price * Math.min(100, Number(data.get_percent) || 0)) / 100)),
                0,
            );
            const full = sample.reduce((sum, price) => sum + price, 0);

            return (
                <div className="flex flex-col gap-4">
                    <div className="flex flex-wrap gap-2">
                        {[
                            ['1', '1', '100'],
                            ['2', '1', '100'],
                            ['1', '2', '100'],
                            ['1', '1', '50'],
                        ].map(([presetBuy, presetGet, percent]) => (
                            <QuickDate
                                key={`${presetBuy}-${presetGet}-${percent}`}
                                active={!byPrice && data.buy === presetBuy && data.get === presetGet && data.get_percent === percent}
                                onClick={() => {
                                    setData('buy', presetBuy);
                                    setData('get', presetGet);
                                    setData('get_mode', 'percent');
                                    setData('get_percent', percent);
                                }}
                            >
                                {percent === '100' ? `${presetBuy}+${presetGet}` : t('Second one −50%')}
                            </QuickDate>
                        ))}
                    </div>

                    <div className="grid grid-cols-2 gap-3">
                        <TextField label={t('Buy')} inputMode="numeric" value={data.buy} onChange={(event) => setData('buy', event.target.value)} error={errors.buy} />
                        <TextField label={t('Get')} inputMode="numeric" value={data.get} onChange={(event) => setData('get', event.target.value)} error={errors.get} />
                    </div>

                    <div className="flex flex-col gap-2">
                        <SegmentedControl
                            label={t('The items you get')}
                            value={data.get_mode}
                            onChange={(mode) => setData('get_mode', mode)}
                            options={[
                                { value: 'percent', label: t('Percent off') },
                                { value: 'price', label: t('Set price') },
                            ]}
                        />
                        {byPrice ? (
                            <TextField
                                label={t('Price of each of them')}
                                inputMode="decimal"
                                value={data.get_price}
                                onChange={(event) => setData('get_price', event.target.value)}
                                error={errors.get_price}
                                placeholder="10"
                                {...moneyField}
                                hint={localizeCurrency(t('e.g. “second one for 10 ₾”. 0 makes them free.'))}
                            />
                        ) : (
                            <TextField
                                label={t('Off those')}
                                inputMode="numeric"
                                value={data.get_percent}
                                onChange={(event) => setData('get_percent', event.target.value)}
                                error={errors.get_percent}
                                trailing={percentSign}
                                hint={t('100% makes them free.')}
                            />
                        )}
                    </div>

                    <SegmentedControl
                        label={t('Which items get the discount')}
                        value={data.discount_on}
                        onChange={(which) => setData('discount_on', which)}
                        options={[
                            { value: 'cheapest', label: t('The cheapest') },
                            { value: 'priciest', label: t('The most expensive') },
                        ]}
                    />

                    <p className="rounded-lg bg-surface-2 px-4 py-3 text-footnote text-fg-2">
                        {priciest
                            ? t('In each group of :size items, the :get most expensive are discounted. Buyers can mix products.', { size: buy + get, get })
                            : t('In each group of :size items, the buyer pays for the most expensive and the :get cheapest are discounted. Buyers can mix products.', { size: buy + get, get })}{' '}
                        {sample.length === buy + get && (
                            <span className="text-fg">
                                {t('Example: :items, the buyer pays :total instead of :full.', {
                                    items: sample.map((price) => formatMoney(price, locale)).join(' + '),
                                    total: formatMoney(full - saved, locale),
                                    full: formatMoney(full, locale),
                                })}
                            </span>
                        )}
                    </p>
                </div>
            );
        }
        case 'bundle':
            return (
                <div className="grid grid-cols-2 gap-3">
                    <TextField label={t('Items')} inputMode="numeric" value={data.quantity} onChange={(event) => setData('quantity', event.target.value)} error={errors.quantity} placeholder="3" />
                    <TextField label={t('Together for')} inputMode="decimal" value={data.price} onChange={(event) => setData('price', event.target.value)} error={errors.price} placeholder="100" {...moneyField} />
                </div>
            );
        case 'order_discount':
            return (
                <div className="flex flex-col gap-3">
                    <div className="grid grid-cols-2 gap-3">
                        <TextField label={t('Percent off the order')} inputMode="numeric" value={data.percent} onChange={(event) => setData('percent', event.target.value)} error={errors.percent} placeholder="10" trailing={percentSign} />
                        <TextField label={t('or amount off')} inputMode="decimal" value={data.amount} onChange={(event) => setData('amount', event.target.value)} error={errors.amount} placeholder="20" {...moneyField} />
                    </div>
                    <TextField label={t('For orders from')} inputMode="decimal" value={data.min_total} onChange={(event) => setData('min_total', event.target.value)} error={errors.min_total} placeholder="200" {...moneyField} />
                </div>
            );
        case 'free_delivery':
            return minimum;
        case 'gift':
            return (
                <div className="flex flex-col gap-3">
                    <MenuSelect
                        label={t('Gift')}
                        value={data.gift_product_id !== null ? String(data.gift_product_id) : ''}
                        onChange={(value) => setData('gift_product_id', value === '' ? null : Number(value))}
                        groups={[{ options: [{ value: '', label: t('Choose a product') }, ...products.map((product) => ({ value: String(product.id), label: product.name }))] }]}
                    />
                    {errors.gift_product_id && <p className="text-footnote text-danger">{errors.gift_product_id}</p>}
                    {minimum}
                </div>
            );
    }
}

function AiResult({ ai }: { ai: NonNullable<Props['ai']> }) {
    const t = useT();

    if (!ai.understood) {
        return (
            <p className="flex items-start gap-2 rounded-xl bg-warning-soft px-4 py-3 text-callout text-fg">
                <CircleAlert className="mt-0.5 size-4 shrink-0 text-warning" aria-hidden="true" />
                {t('The AI could not find a sale in that. Try saying the deal and the products, e.g. “−20% on jeans until Sunday”.')}
            </p>
        );
    }

    return (
        <div className="flex flex-col gap-1.5 rounded-xl bg-success-soft px-4 py-3 text-callout text-fg">
            <p className="flex items-start gap-2">
                <Sparkles className="mt-0.5 size-4 shrink-0 text-success" aria-hidden="true" />
                <span>
                    <span className="font-semibold">{t('Filled in. Check it and save.')}</span>
                    {ai.summary && <> {ai.summary}</>}
                </span>
            </p>
            {ai.unmatched.length > 0 && <p className="pl-6 text-footnote text-fg-2">{t('Not found in your products: :names. Pick them below.', { names: ai.unmatched.join(', ') })}</p>}
            {!ai.byAi && <p className="pl-6 text-footnote text-fg-3">{t('Read without AI (simple patterns). Double-check the numbers.')}</p>}
        </div>
    );
}

function QuickDate({ children, onClick, active = false }: { children: ReactNode; onClick: () => void; active?: boolean }) {
    return (
        <button
            type="button"
            onClick={onClick}
            className={cn(
                'pressable inline-flex h-9 items-center rounded-full px-3.5 text-footnote font-semibold transition-colors duration-150',
                active ? 'bg-primary text-primary-fg' : 'bg-surface-2 text-fg-2 hover:bg-surface-3 hover:text-fg',
            )}
        >
            {children}
        </button>
    );
}

function Card({ title, aside, children }: { title?: string; aside?: ReactNode; children: ReactNode }) {
    return (
        <section className="flex flex-col gap-4 rounded-xl bg-surface p-5 shadow-card sm:p-6">
            {title && (
                <div className="flex items-baseline justify-between gap-3">
                    <h2 className="text-headline text-fg">{title}</h2>
                    {aside}
                </div>
            )}
            {children}
        </section>
    );
}
