import { Package } from 'lucide-react';
import { cn } from '@/lib/cn';
import { useT } from '@/lib/i18n';

/** The four everyday parcel weights, shown as cards (up to this many kg). */
export const WEIGHT_BRACKETS = [0.5, 1, 5, 10] as const;

/** Heavier parcels, picked from a list. Together with WEIGHT_BRACKETS these are all of Onway's weights. */
export const HEAVY_WEIGHTS = [15, 20, 30, 50, 70, 100, 150, 200, 250, 300, 500, 750, 1000] as const;

const BRACKET_LABELS: Record<(typeof WEIGHT_BRACKETS)[number], string> = {
    0.5: 'Up to 0.5 kg',
    1: 'Up to 1 kg',
    5: 'Up to 5 kg',
    10: 'Up to 10 kg',
};

/**
 * Onway.ge bills by weight brackets: up to 0.5, 1, 5, 10, 15, 20, 30, 50, 70, 100, 150, 200, 250, 300, 500, 750 or 1000 kg.
 * The weight is rounded to 3 decimals first so float noise does not jump a bracket, then snapped up to the next bracket.
 * Above 1000 kg there is no bracket: it is returned as it is (and refused). Same rule as OnwayShipper::snapWeight.
 */
export function snapWeight(kg: number): number {
    const weight = Math.round(kg * 1000) / 1000;

    return [...WEIGHT_BRACKETS, ...HEAVY_WEIGHTS].find((bracket) => weight <= bracket) ?? weight;
}

/**
 * The same weight choice Onway has: four bracket cards, and (for heavier parcels) a list of the other weights.
 * `value` is the weight in kg as text; a value above 10 means "another weight".
 */
export function WeightBrackets({
    value,
    onChange,
    allowOther = false,
    error,
    hint,
}: {
    value: string;
    onChange: (kg: string) => void;
    allowOther?: boolean;
    error?: string;
    hint?: string;
}) {
    const t = useT();
    const current = Number.parseFloat(value.replace(',', '.'));
    const isOther = allowOther && !Number.isNaN(current) && current > 10;

    return (
        <div className="flex flex-col gap-2">
            <div role="radiogroup" aria-label={t('Parcel weight')} className="grid grid-cols-2 gap-2.5 sm:grid-cols-4">
                {WEIGHT_BRACKETS.map((bracket) => {
                    const selected = !isOther && current === bracket;

                    return (
                        <label
                            key={bracket}
                            className={cn(
                                'pressable flex min-h-20 cursor-pointer flex-col items-center justify-center gap-1.5 rounded-xl px-2 py-3 text-center transition-colors duration-150',
                                'focus-within:outline-2 focus-within:outline-offset-2 focus-within:outline-accent',
                                selected ? 'bg-accent-soft text-accent shadow-[inset_0_0_0_2px_var(--accent)]' : 'bg-surface-2 text-fg-2 shadow-[inset_0_0_0_1px_var(--line)] hover:bg-surface-3',
                            )}
                        >
                            <input type="radio" name="parcel-weight" value={bracket} checked={selected} onChange={() => onChange(String(bracket))} className="sr-only" />
                            <Package className="size-5" aria-hidden="true" />
                            <span className="text-footnote font-semibold text-balance">{t(BRACKET_LABELS[bracket])}</span>
                        </label>
                    );
                })}
            </div>
            {allowOther && (
                <div className="flex flex-col gap-1.5">
                    <label htmlFor="parcel-weight-other" className="px-1 text-footnote font-medium text-fg-2">
                        {t('Or pick another weight')}
                    </label>
                    <select
                        id="parcel-weight-other"
                        value={isOther ? String(current) : ''}
                        onChange={(event) => onChange(event.target.value)}
                        className={cn(
                            'h-12 w-full rounded-lg border bg-surface-2 px-4 text-body text-fg outline-none transition-[border-color,box-shadow] duration-150 focus:border-accent focus:bg-surface',
                            isOther ? 'border-accent' : 'border-transparent',
                        )}
                    >
                        <option value="" disabled>
                            {t('Heavier than 10 kg')}
                        </option>
                        {HEAVY_WEIGHTS.map((weight) => (
                            <option key={weight} value={weight}>
                                {t('Up to :kg kg', { kg: weight })}
                            </option>
                        ))}
                    </select>
                </div>
            )}
            {hint && !error && <p className="px-1 text-footnote text-fg-3">{hint}</p>}
            {error && (
                <p role="alert" className="px-1 text-footnote text-danger">
                    {error}
                </p>
            )}
        </div>
    );
}
