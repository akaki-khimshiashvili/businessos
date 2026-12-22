import { Head, useForm } from '@inertiajs/react';
import { useState } from 'react';
import { Phone } from 'lucide-react';
import { Reveal } from '@/Components/book/kit';
import { VerificationPanel } from '@/Components/book/VerificationPanel';
import type { PublicClinic, Verification } from '@/lib/book';
import { useT } from '@/lib/i18n';

interface ManagedVisit {
    status: string;
    serviceName: string | null;
    date: string;
    time: string;
    canCancel: boolean;
    cancelNoticeHours: number;
    cancelBy: string;
    verification: Verification | null;
}

interface Props {
    clinic: PublicClinic;
    visit: ManagedVisit;
    cancelUrl: string;
    verifyUrl: string;
    resendUrl: string;
}

/** The page behind the link in a text message: this one booking, and a way to cancel it. */
export default function Manage({ clinic, visit: first, cancelUrl, verifyUrl, resendUrl }: Props) {
    const t = useT();
    const [visit, setVisit] = useState(first);
    const waiting = visit.verification !== null && visit.status === 'pending';
    const form = useForm({});
    const cancelled = visit.status === 'cancelled';
    const error = (form.errors as Record<string, string>).cancel;

    return (
        <div className="flex min-h-[60dvh] flex-col items-center justify-center gap-6 text-center" data-book-hero>
            <Head title={clinic.name} />
            <Reveal index={0}>
                <div className="flex flex-col items-center gap-2">
                    <p className="text-[0.9375rem] font-medium text-fg-3">{clinic.name}</p>
                    <h1 className="text-[2rem] leading-[1.08] font-bold tracking-[-0.02em] text-balance text-fg">{cancelled ? t('Your booking is cancelled.') : waiting ? t('Confirm your booking') : t('Your booking')}</h1>
                    <p className="text-[1.0625rem] text-fg-2 tabular-nums">{[visit.serviceName, visit.date, visit.time].filter(Boolean).join(' · ')}</p>
                </div>
            </Reveal>
            <Reveal index={1} className="flex w-full max-w-[24rem] flex-col items-center gap-3">
                {waiting && visit.verification && (
                    <VerificationPanel verification={visit.verification} verifyUrl={verifyUrl} resendUrl={resendUrl} bookUrl={clinic.slug ? `/book/${clinic.slug}` : '/'} onChange={(next: ManagedVisit) => setVisit(next)} onExpired={() => setVisit((current) => ({ ...current, status: 'cancelled', verification: null }))} />
                )}
                {!cancelled && !waiting && visit.canCancel && <p className="text-pretty text-fg-2">{t('You can cancel up to :count hours before your booking, no later than :when.', { count: visit.cancelNoticeHours, when: visit.cancelBy })}</p>}
                {!cancelled && !waiting && visit.canCancel && (
                    <button type="button" disabled={form.processing} onClick={() => form.post(cancelUrl, { preserveScroll: true })} className="pressable flex h-14 w-full items-center justify-center rounded-full bg-danger text-[1.0625rem] font-semibold text-white disabled:opacity-60">
                        {t('Cancel booking')}
                    </button>
                )}
                {!cancelled && !waiting && !visit.canCancel && <p className="text-pretty text-fg-2">{t('Cancelling is possible up to :count hours before. Please call us.', { count: visit.cancelNoticeHours })}</p>}
                {error && <p role="alert" className="text-footnote font-semibold text-danger">{error}</p>}
                {clinic.phone && (
                    <a href={`tel:${clinic.phone.replace(/\s+/g, '')}`} className="pressable inline-flex min-h-11 items-center gap-2 px-4 text-[0.9375rem] text-fg-2 tabular-nums">
                        <Phone className="size-4" aria-hidden="true" />
                        {clinic.phone}
                    </a>
                )}
            </Reveal>
        </div>
    );
}
