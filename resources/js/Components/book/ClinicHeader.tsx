import { Clock, MapPin, Phone } from 'lucide-react';
import { hoursLines, type PublicClinic } from '@/lib/book';
import { useLocale, useT } from '@/lib/i18n';

export function ClinicHeader({ clinic, title, subtitle }: { clinic: PublicClinic; title: string; subtitle?: string }) {
    const t = useT();
    const locale = useLocale();
    const lines = hoursLines(clinic.hours, locale, t('closed'));

    return (
        <div className="flex flex-col gap-4">
            <div className="flex flex-col gap-1">
                <h1 className="text-title text-balance text-fg">{title}</h1>
                {subtitle && <p className="text-callout text-pretty text-fg-2">{subtitle}</p>}
            </div>
            <ul className="flex flex-col gap-2 rounded-xl bg-surface p-4 text-callout text-fg-2 shadow-card">
                <li className="text-headline text-fg">{clinic.name}</li>
                {clinic.phone && (
                    <li className="flex items-center gap-2.5">
                        <Phone className="size-4 shrink-0 text-fg-3" aria-hidden="true" />
                        <a href={`tel:${clinic.phone.replace(/\s+/g, '')}`} className="text-accent underline-offset-2 hover:underline">{clinic.phone}</a>
                    </li>
                )}
                {(clinic.address || clinic.city) && (
                    <li className="flex items-start gap-2.5">
                        <MapPin className="mt-0.5 size-4 shrink-0 text-fg-3" aria-hidden="true" />
                        <span>{[clinic.address, clinic.city].filter(Boolean).join(', ')}</span>
                    </li>
                )}
                {lines.length > 0 && clinic.hours.length > 0 && (
                    <li className="flex items-start gap-2.5">
                        <Clock className="mt-0.5 size-4 shrink-0 text-fg-3" aria-hidden="true" />
                        <span className="flex flex-col">
                            {lines.map((line) => (
                                <span key={line}>{line}</span>
                            ))}
                        </span>
                    </li>
                )}
            </ul>
        </div>
    );
}
