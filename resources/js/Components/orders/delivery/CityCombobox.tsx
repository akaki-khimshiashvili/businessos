import { ChevronDown } from 'lucide-react';
import { useId, useMemo, useState, type KeyboardEvent } from 'react';
import { cn } from '@/lib/cn';
import { useT } from '@/lib/i18n';
import type { OnwayCity } from './onwayCities';

const MAX_SHOWN = 50;

/**
 * A searchable select over a service's own list of destinations: type to narrow it down, pick with the mouse or the arrow
 * keys and Enter. The value is the destination's id.
 */
export function CityCombobox({
    label,
    cities,
    value,
    onChange,
    error,
    hint,
}: {
    label: string;
    cities: OnwayCity[];
    value: number | null;
    onChange: (city: OnwayCity) => void;
    error?: string;
    hint?: string;
}) {
    const t = useT();
    const id = useId();
    const [open, setOpen] = useState(false);
    const [query, setQuery] = useState('');
    const [active, setActive] = useState(0);
    const selected = cities.find((city) => city.id === value) ?? null;

    const shown = useMemo(() => {
        const wanted = query.trim().toLowerCase();

        return (wanted === '' ? cities : cities.filter((city) => city.name.toLowerCase().includes(wanted))).slice(0, MAX_SHOWN);
    }, [cities, query]);

    const choose = (city: OnwayCity) => {
        onChange(city);
        setOpen(false);
        setQuery('');
    };

    const onKeyDown = (event: KeyboardEvent<HTMLInputElement>) => {
        if (event.key === 'ArrowDown') {
            event.preventDefault();
            setOpen(true);
            setActive((index) => Math.min(index + 1, shown.length - 1));
        } else if (event.key === 'ArrowUp') {
            event.preventDefault();
            setActive((index) => Math.max(index - 1, 0));
        } else if (event.key === 'Enter' && open && shown[active]) {
            event.preventDefault();
            choose(shown[active]);
        } else if (event.key === 'Escape') {
            setOpen(false);
        }
    };

    return (
        <div className="relative flex flex-col gap-1.5">
            <label htmlFor={id} className="px-1 text-footnote font-medium text-fg-2">
                {label}
            </label>
            <div className={cn('flex h-12 items-center rounded-lg border bg-surface-2 transition-[border-color,background-color,box-shadow] duration-150 focus-within:border-accent focus-within:bg-surface focus-within:shadow-[0_0_0_4px_var(--accent-soft)]', error ? 'border-danger' : 'border-transparent')}>
                <input
                    id={id}
                    role="combobox"
                    aria-expanded={open}
                    aria-controls={`${id}-list`}
                    aria-activedescendant={open && shown[active] ? `${id}-${shown[active].id}` : undefined}
                    aria-autocomplete="list"
                    aria-invalid={error ? true : undefined}
                    autoComplete="off"
                    placeholder={selected?.name ?? t('Search Onway’s cities')}
                    value={open ? query : (selected?.name ?? '')}
                    onChange={(event) => {
                        setQuery(event.target.value);
                        setActive(0);
                        setOpen(true);
                    }}
                    onFocus={() => setOpen(true)}
                    onBlur={() => setTimeout(() => setOpen(false), 120)}
                    onKeyDown={onKeyDown}
                    className="h-full min-w-0 flex-1 bg-transparent px-4 text-body text-fg outline-none placeholder:text-fg-3"
                />
                <ChevronDown className="mr-3 size-4.5 shrink-0 text-fg-3" aria-hidden="true" />
            </div>
            {open && (
                <ul id={`${id}-list`} role="listbox" aria-label={label} className="absolute top-full right-0 left-0 z-30 mt-1 max-h-64 overflow-y-auto rounded-xl bg-surface p-1 shadow-card ring-1 ring-separator">
                    {shown.length === 0 ? (
                        <li className="px-3 py-2.5 text-footnote text-fg-3">{t('No city found')}</li>
                    ) : (
                        shown.map((city, index) => (
                            <li
                                key={city.id}
                                id={`${id}-${city.id}`}
                                role="option"
                                aria-selected={city.id === value}
                                onMouseDown={(event) => {
                                    event.preventDefault();
                                    choose(city);
                                }}
                                onMouseEnter={() => setActive(index)}
                                className={cn('cursor-pointer rounded-lg px-3 py-2.5 text-callout text-fg', index === active && 'bg-accent-soft', city.id === value && 'font-semibold')}
                            >
                                {city.name}
                            </li>
                        ))
                    )}
                </ul>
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
