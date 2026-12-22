import { Search, Users, X } from 'lucide-react';
import { useEffect, useRef } from 'react';
import type { PublicDoctor } from '@/lib/book';
import { cn } from '@/lib/cn';
import { useT } from '@/lib/i18n';
import { DoctorFace } from './DoctorFace';
import { Indicator, prefersReducedMotion, useIndicator } from './kit';

/** One input that searches services and doctors (in Latin or Georgian letters); Esc clears it. */
export function SearchBar({ value, onChange, onSubmit, count }: { value: string; onChange: (value: string) => void; onSubmit?: () => void; count: number | null }) {
    const t = useT();
    const input = useRef<HTMLInputElement>(null);

    return (
        <form role="search" onSubmit={(event) => {
                event.preventDefault();
                onSubmit?.();
            }}
            className="relative"
        >
            <Search className="pointer-events-none absolute top-1/2 left-4 size-[1.125rem] -translate-y-1/2 text-fg-3" aria-hidden="true" />
            <input
                ref={input}
                type="search"
                value={value}
                onChange={(event) => onChange(event.target.value)}
                onKeyDown={(event) => {
                    if (event.key === 'Escape' && value) {
                        event.preventDefault();
                        onChange('');
                    }
                }}
                enterKeyHint="search"
                autoComplete="off"
                autoCapitalize="none"
                spellCheck={false}
                placeholder={t('Search services or doctors')}
                aria-label={t('Search services or doctors')}
                className="h-12 w-full appearance-none truncate rounded-2xl border border-transparent bg-surface-2 pr-12 pl-11 text-[1rem] text-fg outline-none transition-[border-color,background-color,box-shadow] duration-150 ease-out placeholder:text-fg-3 focus:border-accent focus:bg-surface focus:shadow-[0_0_0_4px_var(--accent-soft)] [&::-webkit-search-cancel-button]:hidden"
            />
            {value && (
                <button
                    type="button"
                    aria-label={t('Clear')}
                    onClick={() => {
                        onChange('');
                        input.current?.focus();
                    }}
                    className="pressable absolute top-1/2 right-1.5 flex size-10 -translate-y-1/2 items-center justify-center rounded-full text-fg-3"
                >
                    <span className="flex size-5 items-center justify-center rounded-full bg-fg-3/25"><X className="size-3" aria-hidden="true" /></span>
                </button>
            )}
            <p className="sr-only" aria-live="polite">{count === null ? '' : t(':count results', { count })}</p>
        </form>
    );
}

/** Sticky category chips with a pill that glides to the active one. */
export function CategoryChips({ categories, active, onPick }: { categories: { id: string; label: string }[]; active: string | null; onPick: (id: string) => void }) {
    const row = useRef<HTMLDivElement>(null);
    const box = useIndicator(row, active, [categories.length]);
    const seen = useRef(false);

    useEffect(() => {
        const element = active ? row.current?.querySelector<HTMLElement>(`[data-key="${CSS.escape(active)}"]`) : null;

        if (element && row.current) {
            const edge = row.current.getBoundingClientRect();
            const chip = element.getBoundingClientRect();

            // Only moves the row when the chip is cut off, and then leaves a 16px margin, so the first chip keeps its place.
            if (chip.left < edge.left + 16 || chip.right > edge.right - 16) {
                row.current.scrollTo({ left: row.current.scrollLeft + chip.left - edge.left - 16, behavior: seen.current && !prefersReducedMotion() ? 'smooth' : 'auto' });
            }

            seen.current = true;
        }
    }, [active]);

    return (
        <div ref={row} className="relative flex snap-x scroll-px-4 gap-1 overflow-x-auto px-4 py-2 [scrollbar-width:none] sm:scroll-px-3 sm:px-3 [&::-webkit-scrollbar]:hidden" role="group">
            <div className="relative flex gap-1">
                <Indicator box={box} animate={seen.current} className="rounded-full bg-fg" />
                {categories.map((category) => (
                    <button
                        key={category.id}
                        type="button"
                        data-key={category.id}
                        aria-current={active === category.id}
                        onClick={() => onPick(category.id)}
                        className={cn(
                            'pressable relative h-9 shrink-0 snap-start rounded-full px-4 text-[0.875rem] font-semibold whitespace-nowrap transition-colors duration-200',
                            active === category.id ? 'text-canvas' : 'text-fg-2',
                        )}
                    >
                        {category.label}
                    </button>
                ))}
            </div>
        </div>
    );
}

/** Pick a doctor to see only their services; "Any doctor" shows everything. */
export function DoctorFilter({ doctors, active, onPick }: { doctors: PublicDoctor[]; active: number | null; onPick: (doctor: PublicDoctor | null) => void }) {
    const t = useT();
    const chip = (on: boolean) => cn('pressable flex h-11 shrink-0 items-center gap-2 rounded-full pr-4 pl-1.5 text-[0.9375rem] font-semibold whitespace-nowrap', on ? 'bg-accent text-accent-fg' : 'bg-surface-2 text-fg');

    return (
        <div className="-mx-4 flex gap-2 overflow-x-auto px-4 [scrollbar-width:none] sm:mx-0 sm:px-0 [&::-webkit-scrollbar]:hidden" role="group" aria-label={t('Choose doctor')}>
            <button type="button" aria-pressed={active === null} onClick={() => onPick(null)} className={chip(active === null)}>
                <span aria-hidden="true" className={cn('flex size-8 shrink-0 items-center justify-center rounded-full', active === null ? 'bg-accent-fg/20' : 'bg-accent-soft text-accent')}><Users className="size-4" /></span>
                {t('Any doctor')}
            </button>
            {doctors.map((doctor) => (
                <button key={doctor.id} type="button" aria-pressed={active === doctor.id} onClick={() => onPick(doctor)} className={chip(active === doctor.id)}>
                    <DoctorFace doctor={doctor} className="size-8 text-[0.6875rem]" />
                    {doctor.name}
                </button>
            ))}
        </div>
    );
}

/** Doctors that match the search: tap one to see only their services. */
export function DoctorResults({ doctors, onPick }: { doctors: PublicDoctor[]; onPick: (doctor: PublicDoctor) => void }) {
    const t = useT();

    return (
        <section aria-labelledby="doctor-results" className="flex flex-col gap-2">
            <h2 id="doctor-results" className="px-1 text-[1.25rem] font-semibold tracking-[-0.01em] text-fg">{t('Doctors')}</h2>
            <ul className="overflow-hidden rounded-3xl bg-surface shadow-card">
                {doctors.map((doctor) => (
                    <li key={doctor.id} className="border-t border-separator first:border-t-0">
                        <button type="button" onClick={() => onPick(doctor)} className="flex min-h-16 w-full items-center gap-3 px-4 py-3 text-left transition-[scale,background-color] duration-[160ms] ease-(--ease-out) active:scale-[0.985] active:bg-surface-2 motion-reduce:active:scale-100">
                            <DoctorFace doctor={doctor} className="size-10 text-[0.8125rem]" />
                            <span className="flex min-w-0 flex-1 flex-col">
                                <span className="text-[1rem] font-semibold text-fg">{doctor.name}</span>
                                {doctor.specialty && <span className="text-[0.8125rem] text-fg-3">{doctor.specialty}</span>}
                            </span>
                        </button>
                    </li>
                ))}
            </ul>
        </section>
    );
}

