import { Link, useForm } from '@inertiajs/react';
import { Ban, Check, MessageSquareText, PackagePlus, PenLine, Plus, Search, Sparkles, TriangleAlert, UserRound, X } from 'lucide-react';
import { useEffect, useMemo, useRef, useState, type FormEvent, type ReactNode } from 'react';
import { ImportChatSheet } from '@/Components/inbox/ImportChatSheet';
import { CHANNELS, COURIERS, PAYMENT_TYPES, type Courier, type OrderChannel, type OrderStatus, type PaymentType } from '@/Components/orders/shared';
import { deliveryFields } from '@/Components/orders/delivery/registry';
import { Page } from '@/Components/Page';
import { PageHeader } from '@/Components/PageHeader';
import { Button } from '@/Components/ui/Button';
import { MenuSelect } from '@/Components/ui/MenuSelect';
import { Sheet } from '@/Components/ui/Sheet';
import { Stepper } from '@/Components/ui/Stepper';
import { TextArea } from '@/Components/ui/TextArea';
import { TextField } from '@/Components/ui/TextField';
import { Toggle } from '@/Components/ui/Toggle';
import { cn } from '@/lib/cn';
import { useLocale, useT } from '@/lib/i18n';
import { formatMoney, parseMoney } from '@/lib/money';
import { phoneFieldProps } from '@/lib/phone';
import { useIsGeorgian, useMoneyAdornment } from '@/lib/shop';
import { useCatalog } from '@/lib/catalog';

interface CatalogProduct {
    id: number;
    name: string;
    /** The English name, so a product renamed into Georgian is still found by what the owner typed. */
    nameEn: string | null;
    sku: string | null;
    /** Kilograms per piece ("0.3"); null when the shop has not set it. */
    weightKg: string | null;
    price: number;
    variants: {
        id: number;
        size: string | null;
        color: string | null;
        stock: number;
    }[];
}

interface DraftCustomer {
    id: number | null;
    name: string;
    phone: string;
    instagram: string;
    isRisky: boolean;
    refusedCount: number;
    /** On the shop's blacklist. */
    isBlacklisted?: boolean;
    blacklistReason?: string | null;
}

interface DraftItem {
    productId: number | null;
    variantId: number | null;
    name: string;
    qty: number;
    unitPrice: string;
}

interface Draft {
    customer: DraftCustomer | null;
    channel: OrderChannel;
    items: DraftItem[];
    deliveryFee: string;
    discount: string;
    paymentType: PaymentType;
    paid: boolean;
    courier: Courier | null;
    city: string;
    address: string;
    note: string;
}

interface Props {
    order: { id: number; number: number; status: OrderStatus } | null;
    draft: Draft;
    fromChat: { id: number; buyerName: string | null; channel: string } | null;
    /** The shop's products on sale, searched right on the phone. */
    products: CatalogProduct[];
    defaultDeliveryFee: string;
    /** Delivery prices by city or district: typing a matching city sets the fee. */
    deliveryZones?: { name: string; fee: string }[];
    /** The delivery services the shop can use now, each with what its own fields need (see DeliveryService.php). */
    deliveryServices: {
        courier: Courier;
        label: string;
        connected: boolean;
        sendsOnCreate: boolean;
        options: Record<string, any>;
    }[]; // eslint-disable-line @typescript-eslint/no-explicit-any
}

interface ItemRow extends DraftItem {
    key: string;
}

type FormData = {
    customer_id: number | null;
    customer: { name: string; phone: string; instagram_handle: string };
    channel: OrderChannel;
    items: ItemRow[];
    delivery_fee: string;
    discount: string;
    payment_type: PaymentType;
    paid: boolean;
    courier: Courier | '';
    city: string;
    delivery_address: string;
    note: string;
    confirm: boolean;
    chat_conversation_id: number | null;
    /** Each delivery service's own values, by courier (sent as delivery.<courier>.*). */
    delivery: Record<string, Record<string, any>>; // eslint-disable-line @typescript-eslint/no-explicit-any
};

interface Suggestion {
    id: number;
    name: string;
    phone: string;
    phoneDisplay: string | null;
    instagram: string;
    city: string;
    address: string;
    isRisky: boolean;
    refusedCount: number;
    isLead: boolean;
    isBlacklisted: boolean;
    blacklistReason: string | null;
}

let keySeed = 0;
const newKey = () => `item-${++keySeed}`;

const variantLabel = (variant: CatalogProduct['variants'][number]) => [variant.size, variant.color].filter(Boolean).join(' · ');

/** The zone price for a city ("Tbilisi, Vake" matches "Tbilisi"), like Shop::deliveryFeeFor; null: no zone matches. */
function zoneFee(zones: { name: string; fee: string }[], city: string): string | null {
    const place = city.trim().toLocaleLowerCase();

    if (place === '') {
        return null;
    }

    const zone = zones.find(({ name }) => {
        const zoneName = name.toLocaleLowerCase();

        return zoneName === place || place.includes(zoneName) || zoneName.includes(place);
    });

    return zone?.fee ?? null;
}

export default function OrderEdit({ order, draft, fromChat, products: productList, defaultDeliveryFee, deliveryZones = [], deliveryServices }: Props) {
    const t = useT();
    const moneyField = useMoneyAdornment();
    const isGeorgian = useIsGeorgian();
    const locale = useLocale();
    const isNew = order === null;
    const options = useCatalog();
    const [importOpen, setImportOpen] = useState(false);
    const [pickerOpen, setPickerOpen] = useState(false);
    const [selectedCustomer, setSelectedCustomer] = useState<DraftCustomer | null>(draft.customer?.id ? draft.customer : null);
    const products = useMemo(() => new Map(productList.map((product) => [product.id, product])), [productList]);

    const form = useForm<FormData>({
        customer_id: draft.customer?.id ?? null,
        customer: {
            name: draft.customer?.name ?? '',
            phone: draft.customer?.phone ?? '',
            instagram_handle: draft.customer?.instagram ?? '',
        },
        channel: draft.channel,
        items: draft.items.map((item) => ({ ...item, key: newKey() })),
        delivery_fee: draft.deliveryFee,
        discount: draft.discount,
        payment_type: draft.paymentType,
        paid: draft.paid,
        courier: draft.courier ?? '',
        city: draft.city,
        delivery_address: draft.address,
        note: draft.note,
        confirm: false,
        chat_conversation_id: fromChat?.id ?? null,
        delivery: {},
    });

    const errors = form.errors as Record<string, string | undefined>;
    // A new order is created the chosen delivery service's own way: its fields, and what it needs from the order.
    const courier = form.data.courier;
    const deliveryEntry = isNew && courier !== '' ? deliveryFields[courier] : undefined;
    const deliveryService = deliveryServices.find((service) => service.courier === courier);
    const needsAddress = deliveryEntry?.requiresAddress === true;

    // A service that takes the order on save (Onway) needs it confirmed, so "Confirm now" is switched on for it until
    // the owner touches the toggle; it goes back to its earlier value when a service that does not send is picked.
    const sendsOnCreate = isNew && deliveryService?.sendsOnCreate === true;
    const confirmTouched = useRef(false);
    const confirmBeforeService = useRef<boolean | null>(null);
    const confirmAutoOn = sendsOnCreate && !confirmTouched.current;

    useEffect(() => {
        if (confirmTouched.current) {
            return;
        }

        if (sendsOnCreate) {
            confirmBeforeService.current ??= form.data.confirm;
            form.setData('confirm', true);
        } else if (confirmBeforeService.current !== null) {
            form.setData('confirm', confirmBeforeService.current);
            confirmBeforeService.current = null;
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [sendsOnCreate]);

    // "From a chat" on the empty orders screen links here with ?import=1.
    useEffect(() => {
        if (isNew && !fromChat && new URLSearchParams(window.location.search).get('import') === '1') {
            setImportOpen(true);
            window.history.replaceState(window.history.state, '', route('orders.create'));
        }
    }, [isNew, fromChat]);

    const subtotal = form.data.items.reduce((sum, item) => sum + (parseMoney(item.unitPrice) ?? 0) * item.qty, 0);
    const discount = Math.min(parseMoney(form.data.discount) ?? 0, subtotal);
    const deliveryFee = parseMoney(form.data.delivery_fee) ?? 0;
    const total = subtotal - discount + deliveryFee;
    // Items that need more than is on the shelf: fine for a new order, but confirming will stop on them.
    const shortages = form.data.items.filter((item) => {
        const variant = item.productId !== null ? products.get(item.productId)?.variants.find((entry) => entry.id === item.variantId) : undefined;

        return variant !== undefined && variant.stock < item.qty;
    });
    const unchosen = form.data.items.some((item) => item.productId !== null && item.variantId === null);

    const setItem = (key: string, patch: Partial<ItemRow>) =>
        form.setData(
            'items',
            form.data.items.map((item) => (item.key === key ? { ...item, ...patch } : item)),
        );
    const removeItem = (key: string) =>
        form.setData(
            'items',
            form.data.items.filter((item) => item.key !== key),
        );

    const addProduct = (product: CatalogProduct) => {
        form.setData('items', [
            ...form.data.items,
            {
                key: newKey(),
                productId: product.id,
                variantId: product.variants.length === 1 ? product.variants[0].id : null,
                name: product.name,
                qty: 1,
                unitPrice: (product.price / 100).toString(),
            },
        ]);
        setPickerOpen(false);
    };

    const addCustom = (name: string) => {
        form.setData('items', [
            ...form.data.items,
            {
                key: newKey(),
                productId: null,
                variantId: null,
                name,
                qty: 1,
                unitPrice: '',
            },
        ]);
        setPickerOpen(false);
    };

    const chooseCustomer = (customer: Suggestion) => {
        setSelectedCustomer({
            id: customer.id,
            name: customer.name,
            phone: customer.phone,
            instagram: customer.instagram,
            isRisky: customer.isRisky,
            refusedCount: customer.refusedCount,
            isBlacklisted: customer.isBlacklisted,
            blacklistReason: customer.blacklistReason,
        });
        form.setData((data) => ({
            ...data,
            customer_id: customer.id,
            customer: {
                name: customer.name,
                phone: customer.phone,
                instagram_handle: customer.instagram,
            },
            city: data.city || customer.city,
            delivery_address: data.delivery_address || customer.address,
        }));
    };

    const clearCustomer = () => {
        setSelectedCustomer(null);
        form.setData((data) => ({
            ...data,
            customer_id: null,
            customer: { name: '', phone: '', instagram_handle: '' },
        }));
    };

    // A zone price follows the city while the fee is still one the app set (never the owner's own number).
    const changeCity = (city: string) => {
        const automatic = [defaultDeliveryFee, ...deliveryZones.map((zone) => zone.fee)].includes(form.data.delivery_fee);
        const fee = deliveryZones.length > 0 && automatic ? (zoneFee(deliveryZones, city) ?? defaultDeliveryFee) : form.data.delivery_fee;
        form.setData((data) => ({ ...data, city, delivery_fee: fee }));
    };

    // What the chosen service's fields get: the order lines with their weights, and its own server errors ("delivery.onway.weight").
    const deliveryLines = form.data.items.map((item) => ({
        key: item.key,
        name: item.name,
        productId: item.productId,
        qty: item.qty,
        weightKg: item.productId !== null ? (products.get(item.productId)?.weightKg ?? null) : null,
    }));
    const deliveryErrors = Object.fromEntries(
        Object.entries(errors)
            .filter(([key]) => key.startsWith(`delivery.${courier}.`))
            .map(([key, message]) => [key.slice(`delivery.${courier}.`.length), message]),
    );

    const submit = (event: FormEvent) => {
        event.preventDefault();

        form.transform((data) => ({
            ...data,
            courier: data.courier || null,
            // Only the chosen service's own values are sent.
            delivery:
                deliveryEntry && data.courier !== ''
                    ? {
                          [data.courier]: data.delivery[data.courier] ?? deliveryEntry.defaults,
                      }
                    : undefined,
            items: data.items.map((item) => ({
                variant_id: item.variantId,
                name: item.productId === null ? item.name : null,
                qty: item.qty,
                unit_price: item.unitPrice,
            })),
        }));

        if (isNew) {
            form.post(route('orders.store'), { preserveScroll: true });
        } else {
            form.put(route('orders.update', order.id), {
                preserveScroll: true,
            });
        }
    };

    return (
        <Page>
            <PageHeader
                back={
                    isNew
                        ? { href: route('orders.index'), label: t('Orders') }
                        : {
                              href: route('orders.show', order.id),
                              label: t('Order #:number', {
                                  number: order.number,
                              }),
                          }
                }
                title={isNew ? t('New order') : t('Edit order #:number', { number: order.number })}
                subtitle={isNew && !fromChat ? t('Pick a chat from Instagram or Facebook, or fill it in yourself.') : undefined}
            />

            <form onSubmit={submit} noValidate className="flex flex-col gap-6 lg:grid lg:grid-cols-[minmax(0,1fr)_22rem] lg:items-start lg:gap-8 xl:grid-cols-[minmax(0,1fr)_24rem]">
                <div className="flex flex-col gap-5">
                    {isNew && !fromChat && (
                        <button type="button" onClick={() => setImportOpen(true)} className="glass pressable group flex items-center gap-4 rounded-xl p-5 text-left">
                            <span className="flex size-12 shrink-0 items-center justify-center rounded-xl bg-primary text-primary-fg">
                                <MessageSquareText className="size-6" aria-hidden="true" />
                            </span>
                            <span className="flex min-w-0 flex-1 flex-col">
                                <span className="text-headline text-fg">{t('From an Instagram or Facebook chat')}</span>
                                <span className="text-footnote text-fg-2">{t('Pick the conversation. We bring in its messages and fill in the buyer, items and address.')}</span>
                            </span>
                            <Sparkles className="size-5 shrink-0 text-fg-3 transition-colors group-hover:text-accent" aria-hidden="true" />
                        </button>
                    )}

                    {fromChat && (
                        <div className="flex items-start gap-3 rounded-xl bg-accent-soft p-4">
                            <Sparkles className="mt-0.5 size-5 shrink-0 text-accent" aria-hidden="true" />
                            <p className="text-footnote text-fg-2">
                                {t('Filled in from :name’s chat. Check everything before saving.', {
                                    name: fromChat.buyerName ?? t('the buyer'),
                                })}{' '}
                                <Link prefetch href={route('inbox.show', fromChat.id)} className="font-semibold text-accent underline-offset-2 hover:underline">
                                    {t('Open the chat')}
                                </Link>
                            </p>
                        </div>
                    )}

                    {errors.chat && <ErrorNote>{errors.chat}</ErrorNote>}

                    <Section title={t('Buyer')}>
                        {selectedCustomer ? (
                            <div className="flex flex-col gap-3">
                                <div className="flex items-center gap-3 rounded-xl bg-surface-2 p-3.5">
                                    <span className="flex size-10 shrink-0 items-center justify-center rounded-full icon-tile">
                                        <UserRound className="size-5" aria-hidden="true" />
                                    </span>
                                    <span className="flex min-w-0 flex-1 flex-col">
                                        <span className="truncate text-callout font-semibold text-fg">{selectedCustomer.name}</span>
                                        <span className="truncate text-footnote text-fg-3 tabular-nums">
                                            {[
                                                selectedCustomer.phone ? `${isGeorgian ? '+995 ' : ''}${selectedCustomer.phone}` : null,
                                                selectedCustomer.instagram ? `@${selectedCustomer.instagram}` : null,
                                            ]
                                                .filter(Boolean)
                                                .join(' · ') || t('Saved customer')}
                                        </span>
                                    </span>
                                    <Button variant="ghost" size="sm" onClick={clearCustomer}>
                                        {t('Change')}
                                    </Button>
                                </div>
                                {selectedCustomer.isBlacklisted && (
                                    <p className="flex items-start gap-2 rounded-xl bg-danger-soft p-3.5 text-footnote text-danger">
                                        <Ban className="mt-px size-4 shrink-0" aria-hidden="true" />
                                        <span>
                                            <span className="font-semibold">{t('On the blacklist')}</span>
                                            {selectedCustomer.blacklistReason ? ` · ${selectedCustomer.blacklistReason}` : ''}
                                        </span>
                                    </p>
                                )}
                                {selectedCustomer.isRisky && (
                                    <p className="flex items-start gap-2 rounded-xl bg-warning-soft p-3.5 text-footnote text-warning">
                                        <TriangleAlert className="mt-px size-4 shrink-0" aria-hidden="true" />
                                        {t('This buyer sent back :count orders. Ask them to pay before you send this one.', {
                                            count: selectedCustomer.refusedCount,
                                        })}
                                    </p>
                                )}
                            </div>
                        ) : (
                            <BuyerFields form={form} onChoose={chooseCustomer} errors={errors} phoneRequired={needsAddress} />
                        )}

                        <MenuSelect<OrderChannel>
                            label={t('Where did they write?')}
                            value={form.data.channel}
                            onChange={(channel) => form.setData('channel', channel)}
                            groups={[
                                {
                                    options: (Object.keys(CHANNELS) as OrderChannel[])
                                        .filter((channel) => channel !== 'shopify' || form.data.channel === 'shopify')
                                        .map((channel) => ({
                                            value: channel,
                                            label: t(CHANNELS[channel]),
                                        })),
                                },
                            ]}
                        />
                    </Section>

                    <Section
                        title={t('Items')}
                        aside={
                            form.data.items.length > 0 && (
                                <Button variant="ghost" size="sm" onClick={() => setPickerOpen(true)} icon={<Plus className="size-4" />}>
                                    {t('Add')}
                                </Button>
                            )
                        }
                    >
                        {errors.items && <ErrorNote>{errors.items}</ErrorNote>}

                        {form.data.items.length === 0 ? (
                            <button
                                type="button"
                                onClick={() => setPickerOpen(true)}
                                className="pressable flex flex-col items-center gap-2 rounded-xl border border-dashed border-separator px-4 py-8 text-center hover:bg-surface-2/60"
                            >
                                <PackagePlus className="size-7 text-fg-3" aria-hidden="true" />
                                <span className="text-callout font-semibold text-fg">{t('Add an item')}</span>
                                <span className="text-footnote text-fg-3">{t('From your products, or type one in')}</span>
                            </button>
                        ) : (
                            <ul className="flex flex-col gap-3">
                                {form.data.items.map((item, index) => (
                                    <ItemEditor
                                        key={item.key}
                                        item={item}
                                        product={item.productId !== null ? products.get(item.productId) : undefined}
                                        onChange={(patch) => setItem(item.key, patch)}
                                        onRemove={() => removeItem(item.key)}
                                        errors={{
                                            name: errors[`items.${index}.name`],
                                            price: errors[`items.${index}.unit_price`],
                                            variant: errors[`items.${index}.variant_id`],
                                        }}
                                    />
                                ))}
                            </ul>
                        )}
                    </Section>

                    <Section title={t('Delivery')}>
                        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <TextField
                                label={needsAddress ? `${t('City')} *` : t('City')}
                                autoComplete="address-level2"
                                value={form.data.city}
                                onChange={(event) => changeCity(event.target.value)}
                                error={errors.city}
                            />
                            {/* No courier choice while delivery services are switched off: deliveryServices is empty then. */}
                            {deliveryServices.length > 0 && (
                                <MenuSelect<Courier | ''>
                                    label={t('Courier')}
                                    value={form.data.courier}
                                    onChange={(courier) => form.setData('courier', courier)}
                                    groups={[
                                        {
                                            options: [...new Set<Courier>([...deliveryServices.map((service) => service.courier), ...(courier !== '' ? [courier] : [])])].map((option) => ({
                                                value: option,
                                                label: t(COURIERS[option]),
                                            })),
                                        },
                                        {
                                            options: [
                                                {
                                                    value: '',
                                                    label: t('Not chosen yet'),
                                                },
                                            ],
                                        },
                                    ]}
                                />
                            )}
                            <TextField
                                label={needsAddress ? `${t('Address')} *` : t('Address')}
                                autoComplete="street-address"
                                value={form.data.delivery_address}
                                onChange={(event) => form.setData('delivery_address', event.target.value)}
                                error={errors.delivery_address}
                                className="sm:col-span-2"
                            />
                            <TextField
                                label={t('Delivery price for the buyer')}
                                inputMode="decimal"
                                value={form.data.delivery_fee}
                                onChange={(event) => form.setData('delivery_fee', event.target.value)}
                                error={errors.delivery_fee}
                                {...moneyField}
                                placeholder="0"
                            />
                        </div>
                        <TextArea
                            label={t('Note')}
                            rows={2}
                            value={form.data.note}
                            onChange={(event) => form.setData('note', event.target.value)}
                            error={errors.note}
                            placeholder={t('Gift wrap, call before delivery…')}
                        />
                    </Section>

                    {deliveryEntry && deliveryService && courier !== '' && (
                        <Section title={t(deliveryEntry.title)}>
                            <deliveryEntry.Fields
                                value={form.data.delivery[courier] ?? deliveryEntry.defaults}
                                onChange={(value) =>
                                    form.setData('delivery', {
                                        ...form.data.delivery,
                                        [courier]: value,
                                    })
                                }
                                errors={deliveryErrors}
                                options={deliveryService.options}
                                lines={deliveryLines}
                                total={total}
                                paymentType={form.data.payment_type}
                                city={form.data.city}
                                setCity={changeCity}
                            />
                            {errors.courier && <ErrorNote>{errors.courier}</ErrorNote>}
                        </Section>
                    )}

                    <Section title={t('Payment')}>
                        {/* Two per row: four in a row squeezed "cash on delivery" onto three lines while the others took one. */}
                        <div role="radiogroup" aria-label={t('How do they pay?')} className="grid grid-cols-1 gap-2.5 min-[400px]:grid-cols-2 sm:gap-3">
                            {(Object.keys(PAYMENT_TYPES) as PaymentType[]).map((type) => (
                                <button
                                    key={type}
                                    type="button"
                                    role="radio"
                                    aria-checked={form.data.payment_type === type}
                                    onClick={() => form.setData('payment_type', type)}
                                    className={cn(
                                        'pressable flex min-h-12 items-center justify-center gap-1.5 rounded-lg px-3 py-2 text-center text-footnote font-semibold text-balance ring-1 transition-colors duration-150 ring-inset',
                                        form.data.payment_type === type ? 'bg-fg text-canvas ring-transparent' : 'text-fg-2 ring-separator hover:bg-fg/4.5 hover:text-fg',
                                    )}
                                >
                                    {form.data.payment_type === type && <Check className="size-4 shrink-0" aria-hidden="true" />}
                                    {t(PAYMENT_TYPES[type])}
                                </button>
                            ))}
                        </div>
                        {form.data.payment_type !== 'cod' && (
                            <Toggle checked={form.data.paid} onChange={(paid) => form.setData('paid', paid)} label={t('Already paid')} description={t('The money has arrived.')} />
                        )}
                        <TextField
                            label={t('Discount')}
                            inputMode="decimal"
                            // As wide as the delivery price above: a short amount needs no full-width field.
                            className="sm:max-w-[calc(50%-0.5rem)]"
                            value={form.data.discount}
                            onChange={(event) => form.setData('discount', event.target.value)}
                            error={errors.discount}
                            {...moneyField}
                            placeholder="0"
                        />
                    </Section>
                </div>

                {/* The total and the save button: beside the form on desktop, at its end on phones. */}
                <aside className="flex flex-col gap-4 rounded-xl bg-surface p-5 shadow-card lg:sticky lg:top-6">
                    <h2 className="text-headline text-fg">{t('Summary')}</h2>
                    <dl className="flex flex-col gap-1.5 text-callout">
                        <SummaryRow label={t('Items')} value={formatMoney(subtotal, locale)} />
                        {discount > 0 && <SummaryRow label={t('Discount')} value={`−${formatMoney(discount, locale)}`} />}
                        <SummaryRow label={t('Delivery')} value={deliveryFee > 0 ? formatMoney(deliveryFee, locale) : t('Free')} />
                        <div className="mt-1 flex items-baseline justify-between border-t border-separator pt-3">
                            <dt className="font-semibold text-fg">{t('Total')}</dt>
                            <dd className="text-title text-fg tabular-nums">{formatMoney(total, locale)}</dd>
                        </div>
                    </dl>

                    {errors.stock && <ErrorNote>{errors.stock}</ErrorNote>}

                    {shortages.length > 0 && (
                        <p className="flex items-start gap-2 rounded-xl bg-warning-soft p-3.5 text-footnote text-warning">
                            <TriangleAlert className="mt-px size-4 shrink-0" aria-hidden="true" />
                            {t('Some items have less in stock than ordered. Update the stock before confirming.')}
                        </p>
                    )}

                    {isNew && (
                        <Toggle
                            checked={form.data.confirm}
                            onChange={(confirm) => {
                                confirmTouched.current = true;
                                form.setData('confirm', confirm);
                            }}
                            label={t('Confirm now')}
                            description={confirmAutoOn ? t('Onway needs a confirmed order, so the items are taken from stock now.') : t('Takes the items from stock.')}
                        />
                    )}

                    <Button type="submit" size="lg" fullWidth loading={form.processing} disabled={form.data.items.length === 0} icon={<Check className="size-5" />}>
                        {isNew ? t('Save order') : t('Save changes')}
                    </Button>
                    {unchosen && (
                        <p className="-mt-2 text-center text-footnote text-fg-3">
                            {t('Choose the :options for every item.', {
                                options: options.both.toLocaleLowerCase(),
                            })}
                        </p>
                    )}
                </aside>
            </form>

            <ProductPicker open={pickerOpen} onOpenChange={setPickerOpen} catalog={productList} onPick={addProduct} onCustom={addCustom} />
            {isNew && <ImportChatSheet open={importOpen} onOpenChange={setImportOpen} forOrder />}
        </Page>
    );
}

function Section({ title, aside, children }: { title: string; aside?: ReactNode; children: ReactNode }) {
    return (
        <section className="flex flex-col gap-4 rounded-xl bg-surface p-5 shadow-card sm:p-6">
            <div className="flex min-h-9 items-center justify-between gap-3">
                <h2 className="text-headline text-fg">{title}</h2>
                {aside}
            </div>
            {children}
        </section>
    );
}

function SummaryRow({ label, value }: { label: string; value: string }) {
    return (
        <div className="flex items-baseline justify-between gap-3">
            <dt className="text-fg-2">{label}</dt>
            <dd className="text-fg tabular-nums">{value}</dd>
        </div>
    );
}

function ErrorNote({ children }: { children: ReactNode }) {
    return (
        <p role="alert" className="flex items-start gap-2 rounded-xl bg-danger-soft p-3.5 text-footnote font-medium text-danger">
            <TriangleAlert className="mt-px size-4 shrink-0" aria-hidden="true" />
            {children}
        </p>
    );
}

/**
 * Name, phone and Instagram of a buyer. Typing a name or phone suggests saved customers, so a returning buyer
 * is picked in one tap instead of being saved twice.
 */
function BuyerFields({
    form,
    onChoose,
    errors,
    phoneRequired = false,
}: {
    form: ReturnType<typeof useForm<FormData>>;
    onChoose: (customer: Suggestion) => void;
    errors: Record<string, string | undefined>;
    phoneRequired?: boolean;
}) {
    const t = useT();
    const phoneField = phoneFieldProps(useIsGeorgian());
    const [suggestions, setSuggestions] = useState<Suggestion[]>([]);
    const [query, setQuery] = useState('');
    const timer = useRef<number | undefined>(undefined);

    useEffect(() => {
        window.clearTimeout(timer.current);

        if (query.trim().length < 2) {
            setSuggestions([]);

            return;
        }

        const controller = new AbortController();

        timer.current = window.setTimeout(async () => {
            try {
                const response = await fetch(route('customers.lookup', { q: query }), {
                    headers: { Accept: 'application/json' },
                    signal: controller.signal,
                });

                if (response.ok) {
                    setSuggestions(((await response.json()) as { customers: Suggestion[] }).customers);
                }
            } catch {
                // Offline or cancelled: just no suggestions.
            }
        }, 250);

        return () => {
            window.clearTimeout(timer.current);
            controller.abort();
        };
    }, [query]);

    const setCustomer = (field: keyof FormData['customer'], value: string) => {
        form.setData('customer', { ...form.data.customer, [field]: value });

        if (field !== 'instagram_handle') {
            setQuery(value);
        }
    };

    return (
        <div className="flex flex-col gap-4">
            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <TextField
                    label={t('Name')}
                    autoComplete="off"
                    value={form.data.customer.name}
                    onChange={(event) => setCustomer('name', event.target.value)}
                    error={errors['customer.name']}
                    placeholder={t('Nino Beridze')}
                />
                <TextField
                    label={phoneRequired ? `${t('Phone')} *` : t('Phone')}
                    type="tel"
                    inputMode="tel"
                    autoComplete="off"
                    {...phoneField}
                    value={form.data.customer.phone}
                    onChange={(event) => setCustomer('phone', event.target.value)}
                    error={errors['customer.phone']}
                />
            </div>

            {suggestions.length > 0 && (
                <div className="enter-fade flex flex-col gap-1.5">
                    <span className="px-1 text-footnote font-medium text-fg-2">{t('Saved customers')}</span>
                    <ul className="overflow-hidden rounded-xl bg-surface-2 [&>*+*]:border-t [&>*+*]:border-separator">
                        {suggestions.map((customer) => (
                            <li key={customer.id}>
                                <button
                                    type="button"
                                    onClick={() => onChoose(customer)}
                                    className="flex min-h-12 w-full items-center gap-3 px-3.5 py-2 text-left transition-colors hover:bg-surface-3/60"
                                >
                                    <UserRound className="size-4.5 shrink-0 text-fg-3" aria-hidden="true" />
                                    <span className="flex min-w-0 flex-1 flex-col">
                                        <span className="truncate text-callout font-medium text-fg">{customer.name}</span>
                                        <span className="truncate text-footnote text-fg-3 tabular-nums">
                                            {[customer.phoneDisplay, customer.city, customer.instagram ? `@${customer.instagram}` : null].filter(Boolean).join(' · ')}
                                        </span>
                                    </span>
                                    {customer.isRisky && <TriangleAlert className="size-4 shrink-0 text-warning" aria-label={t('Often refuses deliveries')} />}
                                    <span className="shrink-0 text-footnote font-semibold text-accent">{t('Choose')}</span>
                                </button>
                            </li>
                        ))}
                    </ul>
                </div>
            )}

            <TextField
                label={t('Instagram (optional)')}
                autoComplete="off"
                prefix="@"
                value={form.data.customer.instagram_handle}
                onChange={(event) => setCustomer('instagram_handle', event.target.value)}
                error={errors['customer.instagram_handle']}
            />
        </div>
    );
}

/**
 * One line of the order: the product, its size/color (with what is left of each), how many and at what price.
 */
function ItemEditor({
    item,
    product,
    onChange,
    onRemove,
    errors,
}: {
    item: ItemRow;
    product: CatalogProduct | undefined;
    onChange: (patch: Partial<ItemRow>) => void;
    onRemove: () => void;
    errors: { name?: string; price?: string; variant?: string };
}) {
    const t = useT();
    const moneyField = useMoneyAdornment();
    const options = useCatalog();
    const variant = product?.variants.find((entry) => entry.id === item.variantId);
    const hasChoices = product !== undefined && product.variants.length > 1;

    return (
        <li className="enter-fade flex flex-col gap-3 rounded-xl bg-surface-2/70 p-4">
            <div className="flex items-start gap-3">
                <div className="min-w-0 flex-1">
                    {product ? (
                        <p className="text-callout font-semibold text-fg">{product.name}</p>
                    ) : item.productId !== null ? (
                        <p className="text-callout font-semibold text-fg">
                            {item.name} <span className="font-normal text-fg-3">({t('no longer on sale')})</span>
                        </p>
                    ) : (
                        <TextField label={t('Item')} value={item.name} onChange={(event) => onChange({ name: event.target.value })} error={errors.name} placeholder={t('What are they buying?')} />
                    )}
                    {product && !hasChoices && variant && (
                        <p className={cn('text-footnote tabular-nums', variant.stock < item.qty ? 'text-warning' : 'text-fg-3')}>
                            {[variantLabel(variant), t(':count in stock', { count: variant.stock })].filter(Boolean).join(' · ')}
                        </p>
                    )}
                </div>
                <button
                    type="button"
                    onClick={onRemove}
                    className="pressable -mt-1 -mr-1 flex size-10 shrink-0 items-center justify-center rounded-full text-fg-3 hover:bg-danger-soft hover:text-danger"
                    aria-label={t('Remove this item')}
                >
                    <X className="size-4.5" />
                </button>
            </div>

            {hasChoices && (
                <div className="flex flex-col gap-1.5">
                    <div role="radiogroup" aria-label={options.both} className="flex flex-wrap gap-1.5">
                        {product.variants.map((entry) => {
                            const selected = entry.id === item.variantId;

                            return (
                                <button
                                    key={entry.id}
                                    type="button"
                                    role="radio"
                                    aria-checked={selected}
                                    onClick={() => onChange({ variantId: entry.id })}
                                    className={cn(
                                        'pressable inline-flex h-9 items-center gap-1.5 rounded-full px-3 text-footnote font-semibold ring-1 transition-colors duration-150 ring-inset',
                                        selected ? 'bg-fg text-canvas ring-transparent' : 'bg-surface text-fg ring-separator hover:bg-surface-3',
                                        !selected && entry.stock === 0 && 'text-fg-3 line-through decoration-fg-3/60',
                                    )}
                                >
                                    {variantLabel(entry) || t('Standard')}
                                    <span className={cn('tabular-nums', selected ? 'opacity-70' : entry.stock === 0 ? 'text-danger no-underline' : 'text-fg-3')}>{entry.stock}</span>
                                </button>
                            );
                        })}
                    </div>
                    {(errors.variant || item.variantId === null) && (
                        <p className={cn('px-1 text-footnote', errors.variant ? 'text-danger' : 'text-fg-3')}>
                            {errors.variant ??
                                t('Choose the :options.', {
                                    options: options.both.toLocaleLowerCase(),
                                })}
                        </p>
                    )}
                    {variant && variant.stock < item.qty && <p className="px-1 text-footnote text-warning">{t('Only :count left', { count: variant.stock })}</p>}
                </div>
            )}

            <div className="flex items-end gap-3">
                <div className="flex flex-col gap-1.5">
                    <span className="px-1 text-footnote font-medium text-fg-2">{t('Quantity')}</span>
                    <Stepper label={t('Quantity')} value={item.qty} min={1} max={999} onChange={(qty) => onChange({ qty })} />
                </div>
                <TextField
                    label={t('Price')}
                    inputMode="decimal"
                    value={item.unitPrice}
                    onChange={(event) => onChange({ unitPrice: event.target.value })}
                    error={errors.price}
                    {...moneyField}
                    placeholder="0"
                    className="min-w-0 flex-1"
                />
            </div>
        </li>
    );
}

/**
 * Search the shop's products right on the phone (the catalog comes with the page), or add an item that is not in it.
 */
function ProductPicker({
    open,
    onOpenChange,
    catalog,
    onPick,
    onCustom,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    catalog: CatalogProduct[];
    onPick: (product: CatalogProduct) => void;
    onCustom: (name: string) => void;
}) {
    const t = useT();
    const locale = useLocale();
    const [search, setSearch] = useState('');

    useEffect(() => {
        if (!open) {
            setSearch('');
        }
    }, [open]);

    const term = search.trim().toLocaleLowerCase();
    const matches = term === '' ? catalog : catalog.filter((product) => [product.name, product.nameEn, product.sku].some((value) => (value ?? '').toLocaleLowerCase().includes(term)));

    return (
        <Sheet open={open} onOpenChange={onOpenChange} title={t('Add an item')}>
            <div className="flex flex-col gap-3 pb-2">
                {/* Pinned above the list, with room on top so the focus ring is not clipped by the scroll area. */}
                <div className="sticky top-0 z-10 -mx-5 -mb-1 bg-surface px-5 pt-1.5 pb-2">
                    <div className="flex h-11 items-center gap-2 rounded-lg bg-surface-2 px-3 focus-within:bg-surface focus-within:shadow-[0_0_0_4px_var(--accent-soft),0_0_0_1px_var(--accent)]">
                        <Search className="size-4.5 shrink-0 text-fg-3" aria-hidden="true" />
                        <input
                            type="search"
                            value={search}
                            onChange={(event) => setSearch(event.target.value)}
                            placeholder={t('Search products')}
                            aria-label={t('Search products')}
                            autoFocus
                            className="h-full min-w-0 flex-1 bg-transparent text-body text-fg outline-none placeholder:text-fg-3"
                        />
                    </div>
                </div>

                <button
                    type="button"
                    onClick={() => onCustom(search.trim())}
                    className="pressable flex min-h-12 items-center gap-3 rounded-lg px-3 text-left text-callout font-semibold text-accent hover:bg-accent-soft"
                >
                    <PenLine className="size-5 shrink-0" aria-hidden="true" />
                    {search.trim()
                        ? t('Add “:name” (not in the catalog)', {
                              name: search.trim(),
                          })
                        : t('Item not in the catalog')}
                </button>

                {matches.length === 0 ? (
                    <p className="px-3 py-6 text-center text-footnote text-fg-3">
                        {catalog.length === 0 ? t('No products yet. Add one by typing its name above.') : t('No products match “:q”.', { q: search })}
                    </p>
                ) : (
                    <ul className="flex flex-col [&>*+*]:border-t [&>*+*]:border-separator">
                        {matches.slice(0, 60).map((product) => {
                            const stock = product.variants.reduce((sum, variant) => sum + variant.stock, 0);

                            return (
                                <li key={product.id}>
                                    <button
                                        type="button"
                                        onClick={() => onPick(product)}
                                        className="flex min-h-14 w-full items-center gap-3 rounded-lg px-3 py-2 text-left transition-colors hover:bg-surface-2"
                                    >
                                        <span className="flex min-w-0 flex-1 flex-col">
                                            <span className="truncate text-callout font-medium text-fg">{product.name}</span>
                                            <span className={cn('truncate text-footnote tabular-nums', stock === 0 ? 'text-danger' : 'text-fg-3')}>
                                                {stock === 0
                                                    ? t('Out of stock')
                                                    : [
                                                          product.variants.length > 1
                                                              ? product.variants
                                                                    .map((variant) => variant.size ?? variant.color)
                                                                    .filter(Boolean)
                                                                    .join(', ')
                                                              : null,
                                                          t(':count in stock', {
                                                              count: stock,
                                                          }),
                                                      ]
                                                          .filter(Boolean)
                                                          .join(' · ')}
                                            </span>
                                        </span>
                                        <span className="shrink-0 text-callout font-semibold text-fg tabular-nums">{formatMoney(product.price, locale)}</span>
                                    </button>
                                </li>
                            );
                        })}
                    </ul>
                )}
            </div>
        </Sheet>
    );
}
