import { Head } from '@inertiajs/react';
import { MapPin, Phone } from 'lucide-react';
import { Reveal } from '@/Components/book/kit';
import type { PublicClinic } from '@/lib/book';
import { useT } from '@/lib/i18n';

/** The clinic switched online booking off: say so, calmly, and how to reach them. */
export default function Closed({ clinic }: { clinic: PublicClinic }) {
    const t = useT();
    const phone = clinic.phone?.replace(/\s+/g, '');
    const address = [clinic.address, clinic.city].filter(Boolean).join(', ');

    return (
        <div className="flex min-h-[60dvh] flex-col items-center justify-center gap-8 text-center" data-book-hero>
            <Head title={clinic.name} />
            <Reveal index={0}>
                <div className="flex flex-col items-center gap-3">
                    <span aria-hidden="true" className="flex size-16 items-center justify-center rounded-full bg-accent-soft text-accent">
                        <Phone className="size-7" />
                    </span>
                    <p className="text-[0.9375rem] font-medium text-fg-3">{clinic.name}</p>
                    <h1 className="text-[2rem] leading-[1.08] font-bold tracking-[-0.02em] text-balance text-fg sm:text-[2.5rem]">{t('Online booking is closed')}</h1>
                    <p className="max-w-[24rem] text-[1.0625rem] text-pretty text-fg-2">{t('Please call the clinic to book a visit.')}</p>
                </div>
            </Reveal>
            <Reveal index={1} className="flex w-full max-w-[24rem] flex-col items-center gap-3">
                {phone && (
                    <a href={`tel:${phone}`} className="pressable sheen flex h-14 w-full items-center justify-center gap-2 rounded-full bg-accent text-[1.0625rem] font-semibold text-accent-fg tabular-nums">
                        <Phone className="size-5" aria-hidden="true" />
                        {clinic.phone}
                    </a>
                )}
                {address && (
                    <a href={`https://www.google.com/maps/search/?api=1&query=${encodeURIComponent([clinic.name, address].join(' '))}`} target="_blank" rel="noopener noreferrer" className="pressable inline-flex min-h-11 items-center gap-2 px-4 text-[0.9375rem] text-fg-2">
                        <MapPin className="size-4 shrink-0 text-fg-3" aria-hidden="true" />
                        <span className="text-pretty">{address}</span>
                    </a>
                )}
            </Reveal>
        </div>
    );
}
