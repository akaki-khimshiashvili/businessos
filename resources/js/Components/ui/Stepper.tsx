import { Minus, Plus } from 'lucide-react';
import { cn } from '@/lib/cn';
import { useT } from '@/lib/i18n';

interface StepperProps {
    value: number;
    onChange: (value: number) => void;
    label: string;
    min?: number;
    max?: number;
    invalid?: boolean;
}

/** − 12 + : big tap targets for one-handed stock counting; the number itself is typeable too. */
export function Stepper({ value, onChange, label, min = 0, max = 1_000_000, invalid }: StepperProps) {
    const t = useT();
    const clamp = (next: number) => Math.min(max, Math.max(min, next));

    return (
        <div className={cn('flex h-11 items-center rounded-xl border bg-surface-2', invalid ? 'border-danger' : 'border-transparent')}>
            <button
                type="button"
                onClick={() => onChange(clamp(value - 1))}
                disabled={value <= min}
                className="pressable flex size-11 items-center justify-center rounded-l-xl text-fg-2 hover:text-fg disabled:opacity-30"
                aria-label={t('Decrease :label', { label })}
            >
                <Minus className="size-4" />
            </button>
            <input
                type="text"
                inputMode="numeric"
                value={String(value)}
                onChange={(event) => {
                    const digits = event.target.value.replace(/\D/g, '');
                    onChange(clamp(digits === '' ? 0 : Number(digits)));
                }}
                onFocus={(event) => event.target.select()}
                aria-label={label}
                className="h-full w-12 min-w-0 bg-transparent text-center text-callout font-semibold text-fg tabular-nums outline-none"
            />
            <button
                type="button"
                onClick={() => onChange(clamp(value + 1))}
                disabled={value >= max}
                className="pressable flex size-11 items-center justify-center rounded-r-xl text-fg-2 hover:text-fg disabled:opacity-30"
                aria-label={t('Increase :label', { label })}
            >
                <Plus className="size-4" />
            </button>
        </div>
    );
}
