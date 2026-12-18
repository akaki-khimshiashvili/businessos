import { usePage } from '@inertiajs/react';
import { Truck } from 'lucide-react';
import { useEffect, useState, type ReactNode } from 'react';
import { OnwayConnect, type OnwayAccountInfo, type OnwayPrefill } from '@/Components/orders/delivery/OnwayConnect';
import type { OnwayCity } from '@/Components/orders/delivery/onwayCities';
import { Page } from '@/Components/Page';
import { PageHeader } from '@/Components/PageHeader';
import { Badge } from '@/Components/ui/Badge';
import { Sheet } from '@/Components/ui/Sheet';
import { cn } from '@/lib/cn';
import { useT } from '@/lib/i18n';
import type { SharedProps } from '@/types/global';

interface Props {
    account: OnwayAccountInfo | null;
    /** Onway's own destinations, for picking the pickup city. */
    cities: OnwayCity[];
    /** The shop's details a new account starts from. */
    prefill: OnwayPrefill;
}

type ChipTone = 'neutral' | 'accent' | 'success' | 'warning' | 'danger';

/** One delivery service: what it is, how it works, and (when it has settings) its own controls. Adding a courier is one entry. */
interface DeliveryService {
    id: string;
    name: string;
    chip: { label: string; tone: ChipTone };
    /** A small square picture for the tile (public/images/couriers); without one the tile shows a truck. */
    logo?: string;
    /** The full wordmark, shown at the top of the dialog on a white panel (it is purple and white). */
    wordmark?: string;
    summary: string;
    steps: string[];
    limits?: string[];
    extra?: ReactNode;
}

/**
 * Delivery: every way an order can reach the buyer, with how each one works. Onway.ge is connected right in its card:
 * once it is, an order can be sent to the courier from its page.
 */
export default function DeliverySettings({ account, cities, prefill }: Props) {
    const t = useT();
    const { shop, auth } = usePage<SharedProps>().props;
    const connected = account?.status === 'active' && account.pickupCityId !== null;
    // Which service's dialog is open. Other pages can link in with ?service=onway.
    const [openId, setOpenId] = useState<string | null>(() => (typeof window !== 'undefined' ? new URLSearchParams(window.location.search).get('service') : null));

    // Saving failed: the dialog reopens on the errors.
    const { errors } = usePage().props;
    useEffect(() => {
        if (Object.keys(errors ?? {}).length > 0) {
            setOpenId('onway');
        }
    }, [errors]);

    const onwaySettings = <OnwayConnect account={account} cities={cities} prefill={prefill} shopName={shop?.name ?? ''} ownerName={auth.user?.name ?? ''} />;

    const services: DeliveryService[] = [
        {
            id: 'manual',
            name: t('Own delivery'),
            chip: { label: t('Ready to use'), tone: 'success' },
            summary: t('You or your own courier deliver the order. Nothing is sent anywhere.'),
            steps: [
                t('Type the delivery price for the buyer on the order.'),
                t('Mark the order as with the courier when it leaves, and as delivered when it arrives.'),
                t('For cash on delivery, your courier hands you the cash: mark the payment as received.'),
            ],
        },
        {
            id: 'onway',
            name: 'Onway.ge',
            logo: '/images/couriers/onway-icon.png',
            wordmark: '/images/couriers/onway.svg',
            chip: account === null ? { label: t('Not connected'), tone: 'neutral' } : connected ? { label: t('Connected'), tone: 'success' } : { label: t('Needs attention'), tone: 'danger' },
            summary: t('A Georgian courier company. Orders go to Onway from here in one click, and Onway picks the parcel up from you.'),
            steps: [
                t('Connect your Onway account: log in or register at Onway, ask them for the API username and key, and paste them here with the address where they collect parcels.'),
                t('When you create an order, choose Onway.ge as the courier.'),
                t('The app fills in the sender, the buyer, the address, the cash-on-delivery amount and the parcel weight (from your products’ weights, in Onway’s brackets: from 0.5 up to 1000 kg).'),
                t('Press Create order: the order is saved, sent to Onway, and the tracking number is saved on it.'),
            ],
            limits: [t('Onway’s delivery fee is billed to you (invoice), never to the buyer. Cash on delivery orders need invoice billing on your Onway account.'), t('The delivery status is not brought back from Onway yet: mark the order as delivered yourself.'), t('Onway cannot carry some items, listed below.')],
            extra: onwaySettings,
        },
    ];

    const open = services.find((service) => service.id === openId) ?? null;

    return (
        <Page narrow>
            <PageHeader back={{ href: route('more'), label: t('More') }} title={t('Delivery')} subtitle={t('Pick a service to see how it works.')} />

            <ul className="grid grid-cols-1 gap-3 sm:grid-cols-2 sm:gap-4">
                {services.map((service) => (
                    <li key={service.id}>
                        <button
                            type="button"
                            onClick={() => setOpenId(service.id)}
                            aria-haspopup="dialog"
                            className="pressable flex w-full items-center gap-4 rounded-xl bg-surface p-4 text-left shadow-card transition-[box-shadow,transform] duration-150 hover:-translate-y-0.5 hover:shadow-lg motion-reduce:hover:translate-y-0 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent"
                        >
                            <ServiceMark service={service} />
                            <span className="flex min-w-0 flex-1 flex-col gap-1.5">
                                <span className="truncate text-headline text-fg">{service.name}</span>
                                <Badge tone={service.chip.tone} className="w-fit">
                                    {service.chip.label}
                                </Badge>
                            </span>
                        </button>
                    </li>
                ))}
            </ul>

            <Sheet open={open !== null} onOpenChange={(next) => !next && setOpenId(null)} title={open?.name ?? ''} wide>
                {open && (
                    <div className="flex flex-col gap-4">
                        <div className="flex flex-wrap items-center gap-3">
                            {open.wordmark && (
                                <span className="flex h-12 items-center rounded-xl bg-white px-4 shadow-[inset_0_0_0_1px_rgb(0_0_0/0.08)]">
                                    <img src={open.wordmark} alt={open.name} className="h-8 w-auto" />
                                </span>
                            )}
                            <Badge tone={open.chip.tone}>{open.chip.label}</Badge>
                        </div>
                        <p className="text-callout text-fg-2 text-pretty">{open.summary}</p>
                        <div className="flex flex-col gap-2">
                            <h4 className="text-footnote font-semibold text-fg">{t('How it works')}</h4>
                            <ol className="flex list-decimal flex-col gap-1.5 pl-5 text-footnote text-fg-2 marker:text-fg-3">
                                {open.steps.map((step) => (
                                    <li key={step} className="text-pretty">
                                        {step}
                                    </li>
                                ))}
                            </ol>
                        </div>
                        {open.limits && (
                            <div className="flex flex-col gap-2">
                                <h4 className="text-footnote font-semibold text-fg">{t('Good to know')}</h4>
                                <ul className="flex list-disc flex-col gap-1.5 pl-5 text-footnote text-fg-2 marker:text-fg-3">
                                    {open.limits.map((limit) => (
                                        <li key={limit} className="text-pretty">
                                            {limit}
                                        </li>
                                    ))}
                                </ul>
                            </div>
                        )}
                        {open.extra}
                    </div>
                )}
            </Sheet>
        </Page>
    );
}

/** The service's picture on its tile: its own logo on a white square (the logo is made for a light background), else a truck. */
function ServiceMark({ service }: { service: DeliveryService }) {
    const box = 'flex size-12 shrink-0 items-center justify-center rounded-xl';

    return service.logo ? (
        <img src={service.logo} alt={service.name} width={48} height={48} className={cn(box, 'bg-white object-contain shadow-[inset_0_0_0_1px_rgb(0_0_0/0.08)]')} />
    ) : (
        <span className={cn(box, 'bg-accent-soft text-accent')} aria-hidden="true">
            <Truck className="size-6" />
        </span>
    );
}
