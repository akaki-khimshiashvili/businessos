import { confirmDialog } from '@/Components/ui/Dialogs';
import { router, usePage } from '@inertiajs/react';
import { Clock, ConciergeBell, Layers, Plus, Tag, Trash2 } from 'lucide-react';
import { useEffect, useState, type FormEvent } from 'react';
import { Page } from '@/Components/Page';
import { AutofillPrompt } from '@/Components/profile/AutofillPrompt';
import { ProfileDraftBanner } from '@/Components/profile/ProfileDraftBanner';
import { PageHeader } from '@/Components/PageHeader';
import { Badge } from '@/Components/ui/Badge';
import { Button } from '@/Components/ui/Button';
import { EmptyState } from '@/Components/ui/EmptyState';
import { Sheet } from '@/Components/ui/Sheet';
import { TextArea } from '@/Components/ui/TextArea';
import { TextField } from '@/Components/ui/TextField';
import { Toggle } from '@/Components/ui/Toggle';
import { cn } from '@/lib/cn';
import { useLocale, useT } from '@/lib/i18n';
import { formatMoney } from '@/lib/money';
import { formatDuration } from '@/lib/duration';
import { useIsAppointments, useIsResponder, useMoneyAdornment, useServiceIcon } from '@/lib/shop';

interface Service {
    id: number;
    name: string;
    category: string | null;
    description: string | null;
    price: number | null;
    priceInput: string | null;
    salePrice: number | null;
    salePriceInput: string | null;
    priceFrom: boolean;
    duration: number;
    isActive: boolean;
    /** A group's services, by id and by name; empty for an ordinary service. */
    items: number[];
    includes: string[];
    /** How many active doctors do it. */
    doctorsCount: number;
    /** The active doctors who do it, with their own time, price and note. */
    doctors: { id: number; duration: number | null; priceInput: string | null; note: string | null }[];
}

interface ClinicDoctor {
    id: number;
    name: string;
    color: string;
}

/** What one doctor does differently for a service; empty means the service's own time and price. */
type DoctorLink = { duration: string; price: string; note: string };

interface Props {
    services: Service[];
    /** An appointments business's own starting services (by kind); null for a clinic, which keeps the dental ones. */
    exampleServices: { name: string; duration: number; category: string }[] | null;
    doctors: ClinicDoctor[];
    canManage: boolean;
    profileDraft?: { status: string } | null;
}

type Editing = {
    id: number | null;
    name: string;
    category: string;
    description: string;
    price: string;
    onSale: boolean;
    salePrice: string;
    priceFrom: boolean;
    duration: string;
    /** A length that is none of the quick ones, typed by hand. */
    customDuration: boolean;
    isActive: boolean;
    /** Who does it, by doctor id. */
    doctors: Record<number, DoctorLink>;
    /** The services of a group, in the order picked; null for an ordinary service. */
    items: number[] | null;
    /** What the owner has set by hand in a new group: the rest keeps following the services picked. */
    touched: { price?: boolean; duration?: boolean; doctors?: boolean };
};

const DURATIONS = [15, 30, 45, 60, 90];

/** One tap adds these; the price stays "on request" until the clinic writes its own. */
const EXAMPLES: { name: string; duration: number }[] = [
    { name: 'Consultation', duration: 30 },
    { name: 'Teeth cleaning', duration: 45 },
    { name: 'Filling', duration: 45 },
    { name: 'Tooth extraction', duration: 30 },
];

/** An AI responder has no visits, so its examples are plain offers; the length is unused. */
const RESPONDER_EXAMPLES: { name: string; duration: number }[] = [
    { name: 'Consultation', duration: 30 },
    { name: 'Standard package', duration: 30 },
    { name: 'Premium package', duration: 30 },
];

const blank: Editing = { id: null, name: '', category: '', description: '', price: '', onSale: false, salePrice: '', priceFrom: false, duration: '30', customDuration: false, isActive: true, doctors: {}, items: null, touched: {} };

/** A group being made: its price, length and people follow the services picked until the owner sets them. */
const blankGroup = (category: string): Editing => ({ ...blank, category, items: [] });

const toEditing = (service: Service): Editing => ({
    id: service.id,
    name: service.name,
    category: service.category ?? '',
    description: service.description ?? '',
    price: service.priceInput ?? '',
    onSale: service.salePrice !== null,
    salePrice: service.salePriceInput ?? '',
    priceFrom: service.priceFrom,
    duration: String(service.duration),
    customDuration: !DURATIONS.includes(service.duration),
    isActive: service.isActive,
    items: service.items.length > 0 ? service.items : null,
    touched: { price: true, duration: true, doctors: true },
    doctors: Object.fromEntries(service.doctors.map((one) => [one.id, { duration: one.duration === null ? '' : String(one.duration), price: one.priceInput ?? '', note: one.note ?? '' }])),
});

const chipClasses = (selected: boolean) =>
    cn(
        'pressable inline-flex h-10 items-center rounded-full px-4 text-footnote font-semibold tabular-nums',
        selected ? 'bg-primary text-primary-fg' : 'bg-surface-2 text-fg-2 hover:text-fg',
    );

export default function ServicesIndex({ services, exampleServices, doctors, canManage, profileDraft }: Props) {
    const t = useT();
    const ServiceIcon = useServiceIcon();
    const isResponder = useIsResponder();
    const { url } = usePage();
    const [editing, setEditing] = useState<Editing | null>(null);
    const [adding, setAdding] = useState<string | null>(null);

    // The "+" in the tab bar arrives with ?new=1 and opens the form straight away.
    useEffect(() => {
        if (new URLSearchParams(window.location.search).get('new') === '1') {
            if (canManage) {
                setEditing(blank);
            }

            window.history.replaceState(window.history.state, '', route('services.index'));
        }
    }, [url, canManage]);

    // What a group can be made of: the ordinary services.
    const parts = services.filter((service) => service.items.length === 0);

    // The server sends them sorted by category, so each group is one run.
    const groups = services.reduce<{ name: string | null; services: Service[] }[]>((all, service) => {
        const last = all[all.length - 1];

        if (last && last.name === service.category) {
            last.services.push(service);
        } else {
            all.push({ name: service.category, services: [service] });
        }

        return all;
    }, []);

    const addExample = (name: string, duration: number, category = '') => {
        router.post(
            route('services.store'),
            { name: t(name), category: category === '' ? '' : t(category), description: '', price: '', price_from: false, duration_minutes: duration, is_active: true },
            { preserveScroll: true, onStart: () => setAdding(name), onFinish: () => setAdding(null) },
        );
    };

    return (
        <Page>
            <PageHeader
                title={t('Services')}
                subtitle={isResponder ? t('The AI assistant tells customers about these services and prices.') : t('The AI assistant tells patients these prices and durations.')}
                actions={
                    canManage && (
                        <div className="flex flex-wrap gap-2">
                            {!isResponder && parts.length >= 2 && (
                                <Button variant="secondary" onClick={() => setEditing(blankGroup(t('Packages')))} icon={<Layers className="size-4.5" />}>
                                    {t('Add group')}
                                </Button>
                            )}
                            <Button onClick={() => setEditing(blank)} icon={<Plus className="size-4.5" />}>
                                {t('Add service')}
                            </Button>
                        </div>
                    )
                }
            />

            <ProfileDraftBanner draft={profileDraft} />
            {services.length === 0 && !profileDraft && <AutofillPrompt />}

            {services.length === 0 ? (
                <EmptyState
                    icon={isResponder ? <ConciergeBell /> : <ServiceIcon />}
                    title={t('No services yet')}
                    description={isResponder ? t('Add what you offer. Until then the assistant cannot describe your services or quote a price.') : t('Add what your clinic offers. Until then the assistant cannot quote a price.')}
                    action={
                        canManage && (
                            <div className="flex max-w-md flex-col items-center gap-3">
                                <p className="text-footnote text-fg-3">{isResponder ? t('Tap an example to add it, then write the information about it.') : t('Tap an example to add it, then set its price.')}</p>
                                <div className="flex flex-wrap justify-center gap-2">
                                    {(isResponder ? RESPONDER_EXAMPLES : (exampleServices ?? EXAMPLES)).map((example) => (
                                        <button
                                            key={example.name}
                                            type="button"
                                            disabled={adding !== null}
                                            onClick={() => addExample(example.name, example.duration, 'category' in example ? String(example.category) : '')}
                                            className={cn(chipClasses(false), 'gap-1.5 disabled:opacity-50')}
                                        >
                                            <Plus className="size-4" aria-hidden="true" />
                                            {t(example.name)}
                                        </button>
                                    ))}
                                </div>
                            </div>
                        )
                    }
                />
            ) : isResponder ? (
                <ul className="divide-y divide-separator rounded-xl bg-surface shadow-card">
                    {services.map((service) => (
                        <ServiceRow key={service.id} service={service} canManage={canManage} isResponder onEdit={() => setEditing(toEditing(service))} />
                    ))}
                </ul>
            ) : (
                <div className="grid grid-cols-1 items-start gap-6 xl:grid-cols-2">
                    {groups.map((group) => (
                        <section key={group.name ?? ''} className="flex min-w-0 flex-col gap-3">
                            <h2 className="flex items-baseline gap-2 px-1 text-headline text-fg">
                                {group.name ?? t('Other services')}
                                <span className="text-footnote font-normal text-fg-3 tabular-nums">{group.services.length}</span>
                            </h2>
                            <ul className="divide-y divide-separator rounded-xl bg-surface shadow-card">
                                {group.services.map((service) => (
                                    <ServiceRow key={service.id} service={service} canManage={canManage} isResponder={isResponder} onEdit={() => setEditing(toEditing(service))} />
                                ))}
                            </ul>
                        </section>
                    ))}
                </div>
            )}

            <ServiceSheet editing={editing} onChange={setEditing} doctors={doctors} parts={parts} exampleName={exampleServices?.[0]?.name ?? 'Consultation'} categories={[...new Set(services.flatMap((service) => (service.category ? [service.category] : [])))]} />
        </Page>
    );
}

function ServiceRow({ service, canManage, isResponder, onEdit }: { service: Service; canManage: boolean; isResponder: boolean; onEdit: () => void }) {
    const t = useT();
    const locale = useLocale();
    const amount = service.price === null ? null : service.price === 0 ? t('Free') : formatMoney(service.price, locale);
    const now = service.salePrice === null ? amount : service.salePrice === 0 ? t('Free') : formatMoney(service.salePrice, locale);
    const price = now === null ? t('Price on request') : service.priceFrom && (service.salePrice ?? service.price) !== 0 ? t('from :price', { price: now }) : now;

    const body = (
        <span className={cn('flex min-w-0 flex-1 items-start gap-4 text-left', !service.isActive && 'opacity-55')}>
            <span className="flex min-w-0 flex-1 flex-col gap-1">
                <span className="text-callout font-semibold text-pretty break-words text-fg">{service.name}</span>
                {service.includes.length > 0 && (
                    <span className="flex items-start gap-1.5 text-footnote text-fg-2">
                        <Layers className="mt-0.5 size-3.5 shrink-0 text-accent" aria-hidden="true" />
                        <span className="min-w-0 text-pretty">{t('Includes: :services', { services: service.includes.join(', ') })}</span>
                    </span>
                )}
                {service.description && <span className="line-clamp-2 text-footnote text-fg-2">{service.description}</span>}
                {isResponder ? (
                    !service.isActive && <span className="text-footnote text-fg-3">{t('Switched off')}</span>
                ) : (
                    <span className="mt-0.5 flex flex-wrap items-center gap-x-1.5 text-footnote text-fg-3">
                        <Clock className="size-3.5" aria-hidden="true" />
                        {formatDuration(t, service.duration)}
                        {service.salePrice !== null && <Badge tone="success" className="ml-1 h-5 px-2">{t('Sale')}</Badge>}
                        {!service.isActive && <span>· {t('Switched off')}</span>}
                        {service.isActive && service.doctorsCount === 0 && <span className="text-warning">· {t('No doctor yet')}</span>}
                    </span>
                )}
            </span>
            {!isResponder && (
                <span className="flex max-w-36 shrink-0 flex-wrap items-baseline justify-end gap-x-2 text-right tabular-nums sm:max-w-none sm:flex-nowrap sm:whitespace-nowrap">
                    {service.salePrice !== null && <s className="text-footnote whitespace-nowrap text-fg-3">{amount}</s>}
                    <span className="text-callout font-semibold text-balance text-fg">{price}</span>
                </span>
            )}
        </span>
    );

    return (
        <li className="relative min-h-[5.5rem]">
            {!canManage && <div className="flex min-w-0 px-5 py-4">{body}</div>}
            {canManage && (
                <>
                    <button type="button" onClick={onEdit} className={cn('pressable flex h-full min-h-[5.5rem] w-full min-w-0 px-5 py-4 outline-none transition-colors duration-150 hover:bg-fg/[0.04] focus-visible:bg-fg/[0.04] focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-accent', isResponder && 'pr-16')}>
                        {body}
                    </button>
                    <Toggle
                        compact
                        checked={service.isActive}
                        onChange={(active) => router.patch(route('services.toggle', service.id), { is_active: active }, { preserveScroll: true })}
                        label={<span className="sr-only">{t('Offer “:name”', { name: service.name })}</span>}
                        className="absolute right-5 bottom-4 gap-0 min-h-0"
                    />
                </>
            )}
        </li>
    );
}

function ServiceSheet({ editing, onChange, categories, doctors, parts, exampleName }: { editing: Editing | null; onChange: (editing: Editing | null) => void; categories: string[]; doctors: ClinicDoctor[]; parts: Service[]; exampleName: string }) {
    const t = useT();
    const isResponder = useIsResponder();
    const isAppointments = useIsAppointments();
    const adornment = useMoneyAdornment();
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [saving, setSaving] = useState(false);

    const close = () => {
        onChange(null);
        setErrors({});
    };

    const save = (event: FormEvent) => {
        event.preventDefault();

        if (editing === null) {
            return;
        }

        const data = {
            name: editing.name,
            category: editing.category,
            description: editing.description,
            price: editing.price,
            sale_price: editing.onSale ? editing.salePrice : '',
            price_from: editing.priceFrom,
            duration_minutes: editing.duration,
            is_active: editing.isActive,
            ...(editing.items !== null ? { items: editing.items } : {}),
            // Who does it: only sent where doctors exist, so a service without the list keeps its doctors.
            ...(doctors.length > 0
                ? { doctors: Object.entries(editing.doctors).map(([id, link]) => ({ id: Number(id), duration_minutes: link.duration, price: link.price, note: link.note })) }
                : {}),
        };
        const options = {
            preserveScroll: true,
            preserveState: true,
            onStart: () => setSaving(true),
            onFinish: () => setSaving(false),
            onSuccess: close,
            onError: (next: Record<string, string>) => setErrors(next),
        };

        if (editing.id === null) {
            router.post(route('services.store'), data, options);
        } else {
            router.put(route('services.update', editing.id), data, options);
        }
    };

    const remove = async () => {
        if (editing?.id && (await confirmDialog({ message: t('Delete “:name”?', { name: editing.name }), confirmLabel: t('Delete') }))) {
            router.delete(route('services.destroy', editing.id), { preserveScroll: true, preserveState: true, onSuccess: close });
        }
    };

    return (
        <Sheet open={editing !== null} onOpenChange={(open) => !open && close()} title={editing?.items != null ? (editing.id ? t('Edit group') : t('Add group')) : editing?.id ? t('Edit service') : t('Add service')}>
            {editing !== null && (
                <form onSubmit={save} className="flex flex-col gap-4" noValidate>
                    <TextField
                        label={editing.items !== null ? t('Group name') : t('Service name')}
                        value={editing.name}
                        onChange={(e) => onChange({ ...editing, name: e.target.value })}
                        error={errors.name}
                        placeholder={editing.items !== null ? t('e.g. Full care') : isResponder ? t('e.g. Consultation') : isAppointments ? t('e.g. :service', { service: t(exampleName) }) : t('e.g. Teeth cleaning')}
                        maxLength={160}
                        autoFocus={editing.id === null}
                    />
                    {editing.items !== null && <ItemsPicker editing={editing} onChange={onChange} parts={parts} doctors={doctors} error={errors.items ?? Object.entries(errors).find(([key]) => key.startsWith('items.'))?.[1]} />}
                    {!isResponder && (
                    <>
                    <div className="flex flex-col gap-2">
                        <TextField
                            label={t('Category (optional)')}
                            value={editing.category}
                            onChange={(e) => onChange({ ...editing, category: e.target.value })}
                            error={errors.category}
                            placeholder={t('e.g. Hygiene')}
                            maxLength={60}
                        />
                        {categories.length > 0 && (
                            <div className="flex flex-wrap gap-2">
                                {categories.map((category) => (
                                    <button
                                        key={category}
                                        type="button"
                                        aria-pressed={editing.category === category}
                                        onClick={() => onChange({ ...editing, category })}
                                        className={chipClasses(editing.category === category)}
                                    >
                                        {category}
                                    </button>
                                ))}
                            </div>
                        )}
                    </div>
                    <TextField
                        label={t('Price (optional)')}
                        inputMode="decimal"
                        value={editing.price}
                        onChange={(e) => onChange({ ...editing, price: e.target.value, touched: { ...editing.touched, price: true } })}
                        error={errors.price}
                        hint={t('Leave empty for “price on request”.')}
                        {...adornment}
                        trailing={
                            <button
                                type="button"
                                aria-pressed={editing.onSale}
                                onClick={() => onChange({ ...editing, onSale: !editing.onSale })}
                                className={cn(chipClasses(editing.onSale), 'mr-1 h-8 shrink-0 gap-1.5 px-3')}
                            >
                                <Tag className="size-3.5" aria-hidden="true" />
                                {t('Sale')}
                            </button>
                        }
                    />
                    {editing.onSale && (
                        <TextField
                            label={t('Sale price')}
                            inputMode="decimal"
                            value={editing.salePrice}
                            onChange={(e) => onChange({ ...editing, salePrice: e.target.value })}
                            error={errors.sale_price}
                            hint={t('The old price is shown crossed out. It applies to everyone who does this service, on the booking page, your website and in the assistant’s replies. Press Sale again to end it.')}
                            autoFocus={editing.salePrice === ''}
                            {...adornment}
                        />
                    )}
                    <Toggle
                        checked={editing.priceFrom}
                        onChange={(priceFrom) => onChange({ ...editing, priceFrom })}
                        label={t('Price starts from')}
                        description={t('The assistant says “from” before the price.')}
                    />
                    <div role="group" aria-label={t('Duration, minutes')} className="flex flex-col gap-1.5">
                        <span className="px-1 text-footnote font-medium text-fg-2">{t('Duration, minutes')}</span>
                        <div className="flex flex-wrap gap-2">
                            {DURATIONS.map((minutes) => (
                                <button
                                    key={minutes}
                                    type="button"
                                    aria-pressed={!editing.customDuration && editing.duration === String(minutes)}
                                    onClick={() => onChange({ ...editing, duration: String(minutes), customDuration: false, touched: { ...editing.touched, duration: true } })}
                                    className={chipClasses(!editing.customDuration && editing.duration === String(minutes))}
                                >
                                    {minutes}
                                </button>
                            ))}
                            <button type="button" aria-pressed={editing.customDuration} onClick={() => onChange({ ...editing, customDuration: true, touched: { ...editing.touched, duration: true } })} className={chipClasses(editing.customDuration)}>
                                {t('Other')}
                            </button>
                        </div>
                        {editing.customDuration && (
                            <TextField
                                label={t('Duration, minutes')}
                                hideLabel
                                inputMode="numeric"
                                value={editing.duration}
                                onChange={(e) => onChange({ ...editing, duration: e.target.value.replace(/\D/g, ''), touched: { ...editing.touched, duration: true } })}
                            />
                        )}
                        {errors.duration_minutes && (
                            <p role="alert" className="px-1 text-footnote text-danger">
                                {errors.duration_minutes}
                            </p>
                        )}
                    </div>
                    </>
                    )}
                    {!isResponder && doctors.length > 0 && <DoctorsPicker editing={editing} onChange={onChange} doctors={doctors} errors={errors} />}
                    <TextArea
                        label={isResponder ? t('Information') : t('Description (optional)')}
                        placeholder={isResponder ? t('What it is, what is included, the price, how long it takes…') : undefined}
                        rows={isResponder ? 8 : undefined}
                        value={editing.description}
                        onChange={(e) => onChange({ ...editing, description: e.target.value })}
                        error={errors.description}
                        maxLength={1000}
                    />
                    <Toggle
                        checked={editing.isActive}
                        onChange={(isActive) => onChange({ ...editing, isActive })}
                        label={t('Offered now')}
                        description={isResponder ? t('Switched off services are never mentioned to customers.') : t('Switched off services are never offered to patients.')}
                    />
                    <div className="flex gap-2">
                        {editing.id !== null && <Button variant="danger-soft" onClick={remove} aria-label={t('Delete')} icon={<Trash2 className="size-4.5" />} />}
                        <Button type="submit" loading={saving} className="flex-1">
                            {t('Save')}
                        </Button>
                    </div>
                </form>
            )}
        </Sheet>
    );
}

/** A new group's price, length and people, worked out from the services picked, where the owner has not set them. */
function fromItems(editing: Editing, items: number[], parts: Service[], doctors: ClinicDoctor[]): Editing {
    const chosen = items.map((id) => parts.find((part) => part.id === id)).filter((part): part is Service => part !== undefined);
    const next: Editing = { ...editing, items };

    if (!editing.touched.price) {
        const known = chosen.length > 0 && chosen.every((part) => part.price !== null);
        next.price = known ? String(chosen.reduce((sum, part) => sum + (part.salePrice ?? part.price ?? 0), 0) / 100) : '';
        next.priceFrom = known && chosen.some((part) => part.priceFrom);
    }

    if (!editing.touched.duration && chosen.length > 0) {
        const minutes = chosen.reduce((sum, part) => sum + part.duration, 0);
        next.duration = String(minutes);
        next.customDuration = !DURATIONS.includes(minutes);
    }

    // Those who already do every one of them.
    if (!editing.touched.doctors) {
        const able = chosen.length < 2 ? [] : doctors.filter((doctor) => chosen.every((part) => part.doctors.some((one) => one.id === doctor.id)));
        next.doctors = Object.fromEntries(able.map((doctor) => [doctor.id, { duration: '', price: '', note: '' }]));
    }

    return next;
}

/** "Services in this group": tap to add or remove; the numbers show the order they are done in. */
function ItemsPicker({ editing, onChange, parts, doctors, error }: { editing: Editing; onChange: (editing: Editing) => void; parts: Service[]; doctors: ClinicDoctor[]; error?: string }) {
    const t = useT();
    const locale = useLocale();
    const items = editing.items ?? [];
    const chosen = parts.filter((part) => items.includes(part.id));
    const total = chosen.reduce((sum, part) => sum + (part.salePrice ?? part.price ?? 0), 0);

    return (
        <fieldset className="flex flex-col gap-2">
            <legend className="px-1 pb-2 text-footnote font-medium text-fg-2">{t('Services in this group')}</legend>
            <div className="flex flex-wrap gap-2">
                {parts
                    .filter((part) => part.id !== editing.id && (part.isActive || items.includes(part.id)))
                    .map((part) => {
                        const at = items.indexOf(part.id);

                        return (
                            <button
                                key={part.id}
                                type="button"
                                aria-pressed={at !== -1}
                                onClick={() => onChange(fromItems(editing, at === -1 ? [...items, part.id] : items.filter((id) => id !== part.id), parts, doctors))}
                                className={cn(chipClasses(at !== -1), 'h-auto min-h-10 gap-2 py-1.5 text-left')}
                            >
                                {at !== -1 && <span className="flex size-5 shrink-0 items-center justify-center rounded-full bg-primary-fg/15 text-caption">{at + 1}</span>}
                                {part.name}
                            </button>
                        );
                    })}
            </div>
            {error ? (
                <p role="alert" className="px-1 text-footnote text-danger">
                    {error}
                </p>
            ) : (
                <p className="px-1 text-footnote text-fg-3">
                    {chosen.length < 2
                        ? t('Pick at least two. A client books the group as one visit with one person.')
                        : chosen.every((part) => part.price !== null)
                          ? t('Booked separately they would cost :price.', { price: formatMoney(total, locale) })
                          : t('A client books the group as one visit with one person.')}
                </p>
            )}
        </fieldset>
    );
}

/** "Who does this service": the doctors, each with an optional time, price and note of their own. */
function DoctorsPicker({ editing, onChange, doctors, errors }: { editing: Editing; onChange: (editing: Editing) => void; doctors: ClinicDoctor[]; errors: Record<string, string> }) {
    const t = useT();
    const adornment = useMoneyAdornment();
    const chosen = doctors.filter((doctor) => editing.doctors[doctor.id] !== undefined);

    const toggle = (id: number) => {
        const next = { ...editing.doctors };

        if (next[id] === undefined) {
            next[id] = { duration: '', price: '', note: '' };
        } else {
            delete next[id];
        }

        onChange({ ...editing, doctors: next, touched: { ...editing.touched, doctors: true } });
    };
    const change = (id: number, part: Partial<DoctorLink>) => onChange({ ...editing, doctors: { ...editing.doctors, [id]: { ...editing.doctors[id], ...part } } });
    // Errors come keyed by the position in the list that was sent.
    const errorFor = (id: number, field: string) => errors[`doctors.${chosen.findIndex((doctor) => doctor.id === id)}.${field}`];

    return (
        <fieldset className="flex flex-col gap-3">
            <legend className="px-1 text-footnote font-medium text-fg-2">{t('Who does this service')}</legend>
            {editing.items !== null && <p className="px-1 text-footnote text-fg-3">{t('Each visit is done from start to end by one of them.')}</p>}
            <div className="flex flex-wrap gap-2">
                {doctors.map((doctor) => (
                    <button key={doctor.id} type="button" aria-pressed={editing.doctors[doctor.id] !== undefined} onClick={() => toggle(doctor.id)} className={chipClasses(editing.doctors[doctor.id] !== undefined)}>
                        {doctor.name}
                    </button>
                ))}
            </div>
            {editing.isActive && chosen.length === 0 && <p className="rounded-xl bg-warning-soft px-3.5 py-2.5 text-footnote text-fg">{t('No doctor does this: patients cannot book it.')}</p>}
            {chosen.map((doctor) => (
                <div key={doctor.id} className="flex flex-col gap-3 rounded-xl bg-surface-2/60 p-3.5">
                    <p className="text-callout font-semibold text-fg">{doctor.name}</p>
                    <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <TextField
                            label={t('Minutes with this doctor')}
                            inputMode="numeric"
                            value={editing.doctors[doctor.id].duration}
                            onChange={(event) => change(doctor.id, { duration: event.target.value.replace(/\D/g, '').slice(0, 3) })}
                            placeholder={editing.duration}
                            hint={t('Empty: the service’s time. 5 to 480, in steps of 5.')}
                            error={errorFor(doctor.id, 'duration_minutes')}
                        />
                        <TextField
                            label={t('Price with this doctor')}
                            inputMode="decimal"
                            value={editing.doctors[doctor.id].price}
                            onChange={(event) => change(doctor.id, { price: event.target.value })}
                            placeholder={editing.price}
                            hint={t('Empty: the service’s price.')}
                            error={errorFor(doctor.id, 'price')}
                            {...adornment}
                        />
                    </div>
                    <TextField label={t('Note (optional)')} value={editing.doctors[doctor.id].note} onChange={(event) => change(doctor.id, { note: event.target.value })} maxLength={200} error={errorFor(doctor.id, 'note')} />
                </div>
            ))}
        </fieldset>
    );
}
