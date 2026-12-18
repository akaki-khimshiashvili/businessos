import { CircleAlert, CircleCheck, Loader } from 'lucide-react';
import { useEffect, useState } from 'react';
import { TextField } from '@/Components/ui/TextField';
import { useT } from '@/lib/i18n';

/** Lower case, spaces as dashes, only what a web address can hold. Mirrors WebsiteAddresses::normalize. */
export const tidyAddress = (value: string) =>
    value
        .toLowerCase()
        .replace(/[\s_]+/g, '-')
        .replace(/[^a-z0-9-]/g, '')
        .replace(/-{2,}/g, '-')
        .slice(0, 40);

export type Availability = 'idle' | 'checking' | 'free' | 'taken';

/** Asks whether the name is free a moment after typing stops. */
export function useAddressAvailability(name: string, unchanged: boolean) {
    const [availability, setAvailability] = useState<Availability>('idle');
    const [alternatives, setAlternatives] = useState<string[]>([]);

    useEffect(() => {
        if (name.length < 3 || unchanged) {
            setAvailability('idle');
            setAlternatives([]);

            return;
        }

        setAvailability('checking');
        const controller = new AbortController();
        const timer = window.setTimeout(async () => {
            try {
                const response = await fetch(route('clinic-website.address.check', { name }, false), { headers: { Accept: 'application/json' }, signal: controller.signal });
                const result = (await response.json()) as { available: boolean; alternatives: string[] };
                setAvailability(result.available ? 'free' : 'taken');
                setAlternatives(result.alternatives ?? []);
            } catch {
                // Aborted by the next key press, or offline: deploying checks again anyway.
            }
        }, 350);

        return () => {
            window.clearTimeout(timer);
            controller.abort();
        };
    }, [name, unchanged]);

    return { availability, alternatives };
}

/** The website name field with its Free / Taken line and the free alternatives. */
export function AddressField({
    value,
    onChange,
    suffix,
    showSuffix,
    availability,
    alternatives,
    error,
}: {
    value: string;
    onChange: (value: string) => void;
    suffix: string;
    showSuffix: boolean;
    availability: Availability;
    alternatives: string[];
    error?: string;
}) {
    const t = useT();

    const hint = error ? (
        <span className="flex items-center gap-1.5 text-danger">
            <CircleAlert className="size-4 shrink-0" />
            {error}
        </span>
    ) : availability === 'checking' ? (
        <span className="flex items-center gap-1.5 text-fg-3">
            <Loader className="size-4 animate-spin" />
            {t('Checking…')}
        </span>
    ) : availability === 'free' ? (
        <span className="flex items-center gap-1.5 text-success">
            <CircleCheck className="size-4" />
            {t('Free')}
        </span>
    ) : availability === 'taken' ? (
        <span className="flex items-center gap-1.5 text-danger">
            <CircleAlert className="size-4" />
            {t('Taken')}
        </span>
    ) : null;

    return (
        <>
            <TextField
                label={t('Website name')}
                value={value}
                onChange={(event) => onChange(tidyAddress(event.target.value))}
                trailing={showSuffix ? <span className="text-callout text-fg-3 select-none">{suffix}</span> : undefined}
                autoCapitalize="none"
                autoCorrect="off"
                spellCheck={false}
                maxLength={40}
                placeholder="smile-clinic"
            />
            <p className="flex min-h-5 flex-wrap items-center gap-1.5 px-1 text-footnote" aria-live="polite">
                {hint}
            </p>
            {availability === 'taken' && alternatives.length > 0 && (
                <div className="flex flex-wrap items-center gap-2 px-1">
                    <span className="text-footnote text-fg-3">{t('Free:')}</span>
                    {alternatives.map((alternative) => (
                        <button key={alternative} type="button" onClick={() => onChange(alternative)} className="pressable h-8 max-w-full truncate rounded-full bg-success-soft px-3 text-footnote font-semibold text-success">
                            {alternative}
                        </button>
                    ))}
                </div>
            )}
        </>
    );
}
