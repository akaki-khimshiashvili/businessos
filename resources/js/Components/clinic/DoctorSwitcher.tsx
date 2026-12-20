import { Check, ChevronsUpDown, Search, Users } from 'lucide-react';
import { useEffect, useId, useMemo, useRef, useState } from 'react';
import { cn } from '@/lib/cn';
import { useT } from '@/lib/i18n';

interface DoctorSwitcherProps {
    doctors: { id: number; name: string }[];
    /** The chosen doctor, or null for everyone. */
    value: number | null;
    onChange: (id: number | null) => void;
    /** Adds an "Any doctor" row at the top. */
    allowAny?: boolean;
    className?: string;
}

/** A doctor picker with a search field: type a name to narrow the list, Enter picks the first match. */
export function DoctorSwitcher({ doctors, value, onChange, allowAny = true, className }: DoctorSwitcherProps) {
    const t = useT();
    const listId = useId();
    const root = useRef<HTMLDivElement>(null);
    const search = useRef<HTMLInputElement>(null);
    const [open, setOpen] = useState(false);
    const [query, setQuery] = useState('');

    const options = useMemo(() => {
        const needle = query.trim().toLocaleLowerCase();
        const all: { id: number | null; name: string }[] = [...(allowAny ? [{ id: null, name: t('Any doctor') }] : []), ...doctors];

        return needle === '' ? all : all.filter((doctor) => doctor.id !== null && doctor.name.toLocaleLowerCase().includes(needle));
    }, [doctors, query, allowAny, t]);

    const current = doctors.find((doctor) => doctor.id === value)?.name ?? t('Any doctor');

    useEffect(() => {
        if (!open) {
            return;
        }

        search.current?.focus();
        const close = (event: PointerEvent) => !root.current?.contains(event.target as Node) && setOpen(false);
        document.addEventListener('pointerdown', close);

        return () => document.removeEventListener('pointerdown', close);
    }, [open]);

    const choose = (id: number | null) => {
        onChange(id);
        setOpen(false);
        setQuery('');
    };

    return (
        <div
            ref={root}
            className={cn('relative', className)}
            onKeyDown={(event) => {
                if (event.key === 'Escape' && open) {
                    event.stopPropagation();
                    setOpen(false);
                }
            }}
        >
            <button
                type="button"
                aria-haspopup="listbox"
                aria-expanded={open}
                aria-controls={listId}
                onClick={() => setOpen((was) => !was)}
                className={cn(
                    'group flex h-12 w-full items-center gap-3 rounded-lg border border-transparent bg-surface px-3 text-left text-body text-fg outline-none',
                    'transition-[border-color,box-shadow] duration-150 ease-out hover:bg-surface-3 focus-visible:border-accent focus-visible:shadow-[0_0_0_4px_var(--accent-soft)]',
                    open && 'border-accent shadow-[0_0_0_4px_var(--accent-soft)]',
                )}
            >
                <Users className="size-4 shrink-0 text-fg-3" aria-hidden="true" />
                <span className="min-w-0 flex-1 truncate">
                    <span className="text-fg-2">{t('Doctor')}: </span>
                    <span className="font-semibold">{current}</span>
                </span>
                <ChevronsUpDown className="size-4 shrink-0 text-fg-3 group-hover:text-fg-2" aria-hidden="true" />
            </button>

            {open && (
                <div className="absolute inset-x-0 top-full z-30 mt-1.5 overflow-hidden rounded-xl bg-surface shadow-[0_0_0_1px_var(--line),0_12px_32px_-8px_rgb(0_0_0/0.28),0_4px_10px_-4px_rgb(0_0_0/0.12)]">
                    <div className="flex items-center gap-2 border-b border-separator px-3">
                        <Search className="size-4 shrink-0 text-fg-3" aria-hidden="true" />
                        <input
                            ref={search}
                            type="search"
                            value={query}
                            onChange={(event) => setQuery(event.target.value)}
                            onKeyDown={(event) => {
                                if (event.key === 'Enter') {
                                    event.preventDefault();
                                    if (options.length > 0) {
                                        choose(options[0].id);
                                    }
                                }
                            }}
                            placeholder={t('Search doctors')}
                            aria-label={t('Search doctors')}
                            className="h-11 min-w-0 flex-1 bg-transparent text-body text-fg outline-none placeholder:text-fg-3"
                        />
                    </div>
                    <ul id={listId} role="listbox" aria-label={t('Doctor')} className="scroll-area max-h-[232px] overflow-y-auto overscroll-contain p-1.5">
                        {options.map((doctor) => (
                            <li key={doctor.id ?? 'any'} role="option" aria-selected={doctor.id === value}>
                                <button
                                    type="button"
                                    onClick={() => choose(doctor.id)}
                                    className={cn(
                                        'flex min-h-11 w-full items-center gap-3 rounded-lg px-2.5 py-1.5 text-left text-callout text-fg outline-none transition-colors duration-100 hover:bg-fg/6 focus-visible:bg-fg/6',
                                        doctor.id === value && 'font-semibold',
                                    )}
                                >
                                    <span className="min-w-0 flex-1 truncate">{doctor.name}</span>
                                    {doctor.id === value && <Check className="size-4 shrink-0 text-accent" strokeWidth={2.5} aria-hidden="true" />}
                                </button>
                            </li>
                        ))}
                        {options.length === 0 && <li className="px-2.5 py-3 text-footnote text-fg-3">{t('No doctors found')}</li>}
                    </ul>
                </div>
            )}
        </div>
    );
}
