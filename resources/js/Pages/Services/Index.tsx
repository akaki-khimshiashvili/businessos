import { Link, router, usePage } from '@inertiajs/react';
import { CalendarDays, Clock, ConciergeBell, Plus, Stethoscope, Trash2 } from 'lucide-react';
import { useEffect, useState, type FormEvent } from 'react';
import { Page } from '@/Components/Page';
import { AutofillPrompt } from '@/Components/profile/AutofillPrompt';
import { ProfileDraftBanner } from '@/Components/profile/ProfileDraftBanner';
import { PageHeader } from '@/Components/PageHeader';
import { Button } from '@/Components/ui/Button';
import { EmptyState } from '@/Components/ui/EmptyState';
import { Sheet } from '@/Components/ui/Sheet';
import { TextArea } from '@/Components/ui/TextArea';
import { TextField } from '@/Components/ui/TextField';
import { Toggle } from '@/Components/ui/Toggle';
import { cn } from '@/lib/cn';
import { useLocale, useT } from '@/lib/i18n';
import { formatMoney } from '@/lib/money';
import { useIsResponder, useMoneyAdornment } from '@/lib/shop';

interface Service {
    id: number;
    name: string;
    category: string | null;
    description: string | null;
    price: number | null;
    priceInput: string | null;
    priceFrom: boolean;
    duration: number;
    isActive: boolean;
    /** How many active doctors do it. */
    doctorsCount: number;
}

interface Props {
    services: Service[];
    canManage: boolean;
    profileDraft?: { status: string } | null;
}

type Editing = {
    id: number | null;
    name: string;
    category: string;
    description: string;
    price: string;
    priceFrom: boolean;
    duration: string;
    /** A length that is none of the quick ones, typed by hand. */
    customDuration: boolean;
    isActive: boolean;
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

const blank: Editing = { id: null, name: '', category: '', description: '', price: '', priceFrom: false, duration: '30', customDuration: false, isActive: true };

const toEditing = (service: Service): Editing => ({
    id: service.id,
    name: service.name,
    category: service.category ?? '',
    description: service.description ?? '',
    price: service.priceInput ?? '',
    priceFrom: service.priceFrom,
    duration: String(service.duration),
    customDuration: !DURATIONS.includes(service.duration),
    isActive: service.isActive,
});

const chipClasses = (selected: boolean) =>
    cn(
        'pressable inline-flex h-10 items-center rounded-full px-4 text-footnote font-semibold tabular-nums',
        selected ? 'bg-accent text-accent-fg' : 'bg-surface-2 text-fg-2 hover:text-fg',
    );

export default function ServicesIndex({ services, canManage, profileDraft }: Props) {
    const t = useT();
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

    const addExample = (name: string, duration: number) => {
        router.post(
            route('services.store'),
            { name: t(name), category: '', description: '', price: '', price_from: false, duration_minutes: duration, is_active: true },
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
                        <Button onClick={() => setEditing(blank)} icon={<Plus className="size-4.5" />}>
                            {t('Add service')}
                        </Button>
                    )
                }
            />

            <ProfileDraftBanner draft={profileDraft} />
            {services.length === 0 && !profileDraft && <AutofillPrompt />}

            {services.length === 0 ? (
                <EmptyState
                    icon={isResponder ? <ConciergeBell /> : <Stethoscope />}
                    title={t('No services yet')}
                    description={isResponder ? t('Add what you offer. Until then the assistant cannot describe your services or quote a price.') : t('Add what your clinic offers. Until then the assistant cannot quote a price.')}
                    action={
                        canManage && (
                            <div className="flex max-w-md flex-col items-center gap-3">
                                <p className="text-footnote text-fg-3">{isResponder ? t('Tap an example to add it, then write the information about it.') : t('Tap an example to add it, then set its price.')}</p>
                                <div className="flex flex-wrap justify-center gap-2">
                                    {(isResponder ? RESPONDER_EXAMPLES : EXAMPLES).map((example) => (
                                        <button
                                            key={example.name}
                                            type="button"
                                            disabled={adding !== null}
                                            onClick={() => addExample(example.name, example.duration)}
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
                            <h2 className="text-headline text-fg">{group.name ?? t('Other services')}</h2>
                            <ul className="divide-y divide-separator rounded-xl bg-surface shadow-card">
                                {group.services.map((service) => (
                                    <ServiceRow key={service.id} service={service} canManage={canManage} isResponder={isResponder} onEdit={() => setEditing(toEditing(service))} />
                                ))}
                            </ul>
                        </section>
                    ))}
                </div>
            )}

            <ServiceSheet editing={editing} onChange={setEditing} categories={[...new Set(services.flatMap((service) => (service.category ? [service.category] : [])))]} />
        </Page>
    );
}

function ServiceRow({ service, canManage, isResponder, onEdit }: { service: Service; canManage: boolean; isResponder: boolean; onEdit: () => void }) {
    const t = useT();
    const locale = useLocale();
    const amount = service.price === null ? null : formatMoney(service.price, locale);
    const price = amount === null ? t('Price on request') : service.priceFrom ? t('from :price', { price: amount }) : amount;

    const body = (
        <span className={cn('flex min-w-0 flex-1 flex-col gap-1 text-left', !service.isActive && 'opacity-55')}>
            <span className="flex flex-wrap items-baseline justify-between gap-x-3">
                <span className="min-w-0 text-callout font-semibold text-pretty break-words text-fg">{service.name}</span>
                {!isResponder && <span className="text-callout font-semibold text-fg tabular-nums">{price}</span>}
            </span>
            {service.description && <span className="line-clamp-2 text-footnote text-fg-2">{service.description}</span>}
            {isResponder ? (
                !service.isActive && <span className="text-footnote text-fg-3">{t('Switched off')}</span>
            ) : (
                <span className="flex items-center gap-1.5 text-footnote text-fg-3">
                    <Clock className="size-3.5" aria-hidden="true" />
                    {t(':count min', { count: service.duration })}
                    {!service.isActive && <span>· {t('Switched off')}</span>}
                    {service.isActive && service.doctorsCount === 0 && <span className="text-warning">· {t('No doctor yet')}</span>}
                </span>
            )}
        </span>
    );

    return (
        <li className="flex items-center gap-3 px-4 py-3 sm:px-5">
            {!canManage && body}
            {canManage && (
                <>
                    <button type="button" onClick={onEdit} className="pressable flex min-w-0 flex-1 rounded-lg outline-none focus-visible:ring-2 focus-visible:ring-accent">
                        {body}
                    </button>
                    <Toggle
                        checked={service.isActive}
                        onChange={(active) => router.patch(route('services.toggle', service.id), { is_active: active }, { preserveScroll: true })}
                        label={<span className="sr-only">{t('Offer “:name”', { name: service.name })}</span>}
                        className="shrink-0 gap-0"
                    />
                </>
            )}
            {!isResponder && (
            <Link
                href={route('services.calendar', service.id)}
                aria-label={t('Calendar for “:name”', { name: service.name })}
                title={t('Calendar')}
                className="pressable order-last flex h-10 shrink-0 items-center gap-1.5 rounded-lg bg-surface-2 px-3 text-footnote font-semibold text-fg-2 hover:text-fg"
            >
                <CalendarDays className="size-4.5" aria-hidden="true" />
                <span className="max-sm:sr-only">{t('Calendar')}</span>
            </Link>
            )}
        </li>
    );
}

function ServiceSheet({ editing, onChange, categories }: { editing: Editing | null; onChange: (editing: Editing | null) => void; categories: string[] }) {
    const t = useT();
    const isResponder = useIsResponder();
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
            price_from: editing.priceFrom,
            duration_minutes: editing.duration,
            is_active: editing.isActive,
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

    const remove = () => {
        if (editing?.id && window.confirm(t('Delete “:name”?', { name: editing.name }))) {
            router.delete(route('services.destroy', editing.id), { preserveScroll: true, preserveState: true, onSuccess: close });
        }
    };

    return (
        <Sheet open={editing !== null} onOpenChange={(open) => !open && close()} title={editing?.id ? t('Edit service') : t('Add service')}>
            {editing !== null && (
                <form onSubmit={save} className="flex flex-col gap-4" noValidate>
                    <TextField
                        label={t('Service name')}
                        value={editing.name}
                        onChange={(e) => onChange({ ...editing, name: e.target.value })}
                        error={errors.name}
                        placeholder={isResponder ? t('e.g. Consultation') : t('e.g. Teeth cleaning')}
                        maxLength={160}
                        autoFocus={editing.id === null}
                    />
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
                        onChange={(e) => onChange({ ...editing, price: e.target.value })}
                        error={errors.price}
                        hint={t('Leave empty for “price on request”.')}
                        {...adornment}
                    />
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
                                    onClick={() => onChange({ ...editing, duration: String(minutes), customDuration: false })}
                                    className={chipClasses(!editing.customDuration && editing.duration === String(minutes))}
                                >
                                    {minutes}
                                </button>
                            ))}
                            <button type="button" aria-pressed={editing.customDuration} onClick={() => onChange({ ...editing, customDuration: true })} className={chipClasses(editing.customDuration)}>
                                {t('Other')}
                            </button>
                        </div>
                        {editing.customDuration && (
                            <TextField
                                label={t('Duration, minutes')}
                                hideLabel
                                inputMode="numeric"
                                value={editing.duration}
                                onChange={(e) => onChange({ ...editing, duration: e.target.value.replace(/\D/g, '') })}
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
