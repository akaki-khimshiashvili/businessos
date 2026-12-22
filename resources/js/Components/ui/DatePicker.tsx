import { CalendarDays, ChevronDown, ChevronLeft, ChevronRight } from 'lucide-react';
import { useEffect, useId, useMemo, useRef, useState, type KeyboardEvent, type ReactNode } from 'react';
import { addDays, longDate, monthName, weekdayOf } from '@/lib/clinic';
import { cn } from '@/lib/cn';
import { useLocale, useT } from '@/lib/i18n';

const SHORT_WEEKDAYS = {
    ka: ['ორშ', 'სამ', 'ოთხ', 'ხუთ', 'პარ', 'შაბ', 'კვი'],
    en: ['Mo', 'Tu', 'We', 'Th', 'Fr', 'Sa', 'Su'],
};

interface DatePickerProps {
    label: string;
    /** "Y-m-d", or '' when nothing is chosen. */
    value: string;
    onChange: (value: string) => void;
    /** The clinic's today: marks the day and is what "Today" picks. Defaults to this device's date. */
    today?: string;
    min?: string;
    max?: string;
    hint?: ReactNode;
    error?: string;
    hideLabel?: boolean;
    /** A shorter field for dense forms. */
    compact?: boolean;
    /** A small button for a toolbar, with no label above it. */
    toolbar?: boolean;
    /** With `toolbar`: shows this as the button's text (a date title such as "Tue, 22 Dec") in place of the plain date. */
    title?: string;
    /** Which edge of the field the calendar lines up with. */
    align?: 'start' | 'end';
    className?: string;
}

const pad = (n: number) => String(n).padStart(2, '0');
const localToday = () => {
    const now = new Date();

    return `${now.getFullYear()}-${pad(now.getMonth() + 1)}-${pad(now.getDate())}`;
};

/** The first day of the month holding `date`, moved by whole months. */
function shiftMonth(date: string, by: number): string {
    const [year, month] = date.split('-').map(Number);
    const moved = new Date(Date.UTC(year, month - 1 + by, 1));

    return `${moved.getUTCFullYear()}-${pad(moved.getUTCMonth() + 1)}-01`;
}

/**
 * A date field with its own calendar, in the app's look and language (the browser's own picker is neither). Monday first;
 * days outside min/max cannot be picked; arrow keys move between days, Enter picks, Escape closes.
 */
export function DatePicker({ label, value, onChange, today, min, max, hint, error, hideLabel = false, compact = false, toolbar = false, title, align = 'start', className }: DatePickerProps) {
    const t = useT();
    const locale = useLocale();
    const id = useId();
    const root = useRef<HTMLDivElement>(null);
    const trigger = useRef<HTMLButtonElement>(null);
    const [open, setOpen] = useState(false);
    const now = today ?? localToday();
    const [focused, setFocused] = useState(value || now);
    const [view, setView] = useState(`${(value || now).slice(0, 7)}-01`);

    const language = locale === 'ka' ? 'ka' : 'en';
    const [viewYear, viewMonth] = view.split('-').map(Number);
    const disabled = (date: string) => (min !== undefined && date < min) || (max !== undefined && date > max);

    // Six weeks, Monday first, starting on the Monday on or before the 1st.
    const days = useMemo(() => {
        const start = addDays(view, -(weekdayOf(view) - 1));

        return Array.from({ length: 42 }, (_, index) => addDays(start, index));
    }, [view]);

    useEffect(() => {
        if (!open) {
            return;
        }

        const close = (event: PointerEvent) => !root.current?.contains(event.target as Node) && setOpen(false);
        document.addEventListener('pointerdown', close);

        return () => document.removeEventListener('pointerdown', close);
    }, [open]);

    useEffect(() => {
        if (open) {
            root.current?.querySelector<HTMLButtonElement>('[data-focus-day="true"]')?.focus({ preventScroll: true });
        }
    }, [open, focused]);

    // Inside a sheet the calendar can open below the visible part: scroll it fully into view.
    useEffect(() => {
        if (open) {
            root.current?.querySelector('[role="dialog"]')?.scrollIntoView({ block: 'nearest', behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' });
        }
    }, [open]);

    const toggle = () => {
        if (!open) {
            const start = value || now;
            setFocused(start);
            setView(`${start.slice(0, 7)}-01`);
        }

        setOpen(!open);
    };

    const pick = (date: string) => {
        if (disabled(date)) {
            return;
        }

        onChange(date);
        setOpen(false);
        trigger.current?.focus();
    };

    const move = (date: string) => {
        setFocused(date);
        setView(`${date.slice(0, 7)}-01`);
    };

    const onKeyDown = (event: KeyboardEvent<HTMLDivElement>) => {
        const steps: Record<string, number> = { ArrowLeft: -1, ArrowRight: 1, ArrowUp: -7, ArrowDown: 7 };

        if (event.key === 'Escape' && open) {
            event.stopPropagation();
            setOpen(false);
            trigger.current?.focus();
        } else if (open && event.key in steps) {
            event.preventDefault();
            move(addDays(focused, steps[event.key]));
        } else if (open && event.key === 'PageDown') {
            event.preventDefault();
            move(shiftMonth(focused, 1).replace(/-01$/, `-${focused.slice(8)}`));
        } else if (open && event.key === 'PageUp') {
            event.preventDefault();
            move(shiftMonth(focused, -1).replace(/-01$/, `-${focused.slice(8)}`));
        }
    };

    const shown = value ? longDate(value, locale) : t('Choose a date');
    const describedBy = error ? `${id}-error` : hint ? `${id}-hint` : undefined;

    return (
        <div className={cn('flex flex-col gap-1.5', className)}>
            {!toolbar && (
                <span id={`${id}-label`} className={cn('px-1 text-footnote font-medium text-fg-2', hideLabel && 'sr-only')}>
                    {label}
                </span>
            )}

            <div ref={root} className="relative" onKeyDown={onKeyDown}>
                <button
                    ref={trigger}
                    type="button"
                    aria-haspopup="dialog"
                    aria-expanded={open}
                    aria-label={toolbar ? `${label}: ${shown}` : undefined}
                    aria-labelledby={toolbar ? undefined : `${id}-label ${id}-value`}
                    aria-describedby={describedBy}
                    aria-invalid={error ? true : undefined}
                    onClick={toggle}
                    className={cn(
                        'group flex w-full items-center gap-2.5 text-left text-fg outline-none',
                        toolbar && title
                            ? 'min-h-11 rounded-lg px-2.5 text-callout font-semibold hover:bg-fg/6 focus-visible:ring-2 focus-visible:ring-accent lg:min-h-9'
                            : toolbar
                            ? 'h-9 rounded-lg bg-surface px-2.5 text-footnote font-semibold tabular-nums shadow-[inset_0_0_0_1px_var(--line)] hover:bg-surface-2 focus-visible:ring-2 focus-visible:ring-accent'
                            : cn(
                                  compact ? 'h-10 px-3' : 'h-12 px-4',
                                  'rounded-lg border bg-surface-2 text-body transition-[border-color,background-color,box-shadow] duration-150 ease-out hover:bg-surface-3',
                                  'focus-visible:border-accent focus-visible:bg-surface focus-visible:shadow-[0_0_0_4px_var(--accent-soft)]',
                                  open && 'border-accent bg-surface shadow-[0_0_0_4px_var(--accent-soft)]',
                                  error ? 'border-danger' : !open && 'border-transparent',
                              ),
                    )}
                >
                    {!(toolbar && title) && <CalendarDays className="size-4 shrink-0 text-fg-3" aria-hidden="true" />}
                    <span id={`${id}-value`} className={cn('min-w-0 flex-1 truncate', !value && 'text-fg-3')}>
                        {toolbar && title ? title : toolbar && value ? value.split('-').reverse().join('.') : shown}
                    </span>
                    {toolbar && title && <ChevronDown className="size-4 shrink-0 text-fg-3" aria-hidden="true" />}
                </button>

                {open && (
                    <div
                        role="dialog"
                        aria-label={label}
                        className={cn(
                            'absolute top-full z-40 mt-1.5 w-[19rem] max-w-[calc(100vw-1.5rem)] rounded-xl bg-surface p-3',
                            'shadow-[0_0_0_1px_var(--line),0_12px_32px_-8px_rgb(0_0_0/0.28),0_4px_10px_-4px_rgb(0_0_0/0.12)]',
                            align === 'end' ? 'right-0' : 'left-0',
                        )}
                    >
                        <div className="mb-2 flex items-center justify-between gap-2">
                            <button type="button" aria-label={t('Previous month')} onClick={() => setView(shiftMonth(view, -1))} className="pressable flex size-9 items-center justify-center rounded-lg text-fg-2 hover:bg-fg/6 hover:text-fg">
                                <ChevronLeft className="size-5" aria-hidden="true" />
                            </button>
                            <p aria-live="polite" className="text-callout font-semibold text-fg">
                                {monthName(viewMonth, locale)} {viewYear}
                            </p>
                            <button type="button" aria-label={t('Next month')} onClick={() => setView(shiftMonth(view, 1))} className="pressable flex size-9 items-center justify-center rounded-lg text-fg-2 hover:bg-fg/6 hover:text-fg">
                                <ChevronRight className="size-5" aria-hidden="true" />
                            </button>
                        </div>

                        <div className="grid grid-cols-7 text-center text-caption font-semibold text-fg-3" aria-hidden="true">
                            {SHORT_WEEKDAYS[language].map((day) => (
                                <span key={day} className="py-1.5">
                                    {day}
                                </span>
                            ))}
                        </div>

                        <div role="grid" aria-label={`${monthName(viewMonth, locale)} ${viewYear}`} className="grid grid-cols-7 gap-y-0.5">
                            {days.map((date) => {
                                const inMonth = date.slice(0, 7) === view.slice(0, 7);
                                const selected = date === value;
                                const isToday = date === now;
                                const off = disabled(date);

                                return (
                                    <button
                                        key={date}
                                        type="button"
                                        role="gridcell"
                                        disabled={off}
                                        aria-selected={selected}
                                        aria-current={isToday ? 'date' : undefined}
                                        aria-label={longDate(date, locale)}
                                        data-focus-day={date === focused}
                                        tabIndex={date === focused ? 0 : -1}
                                        onClick={() => pick(date)}
                                        className={cn(
                                            'mx-auto flex size-10 items-center justify-center rounded-full text-callout tabular-nums outline-none transition-colors duration-100',
                                            'focus-visible:ring-2 focus-visible:ring-accent',
                                            selected ? 'bg-accent font-semibold text-accent-fg' : isToday ? 'bg-accent-soft font-semibold text-accent hover:bg-accent-soft' : 'text-fg hover:bg-fg/6',
                                            !inMonth && !selected && 'text-fg-3',
                                            off && 'cursor-not-allowed text-fg-3/40 line-through hover:bg-transparent',
                                        )}
                                    >
                                        {Number(date.slice(8))}
                                    </button>
                                );
                            })}
                        </div>

                        <div className="mt-2 flex items-center justify-end border-t border-separator pt-2">
                            <button type="button" disabled={disabled(now)} onClick={() => pick(now)} className="pressable h-9 rounded-lg px-3 text-footnote font-semibold text-accent disabled:opacity-40">
                                {t('Today')}
                            </button>
                        </div>
                    </div>
                )}
            </div>

            {error ? (
                <p id={`${id}-error`} role="alert" className="px-1 text-footnote text-danger">
                    {error}
                </p>
            ) : hint ? (
                <p id={`${id}-hint`} className="px-1 text-footnote text-fg-3">
                    {hint}
                </p>
            ) : null}
        </div>
    );
}
