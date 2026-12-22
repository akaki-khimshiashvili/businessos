import * as DropdownMenu from '@radix-ui/react-dropdown-menu';
import { Check, ChevronDown } from 'lucide-react';
import type { ReactNode } from 'react';
import { cn } from '@/lib/cn';

export interface FilterMenuOption<T extends string> {
    value: T;
    label: string;
    /** Small leading mark, e.g. a status dot. */
    mark?: ReactNode;
    /** Shown at the right of the option, e.g. a count. */
    trailing?: ReactNode;
}

interface FilterMenuProps<T extends string> {
    /** What the filter is ("Period"); shown on the pill while nothing is chosen. */
    label: string;
    value: T | null;
    options: FilterMenuOption<T>[];
    onChange: (value: T | null) => void;
    /** Label of the "no filter" choice at the top; leave out when one option must always be chosen. */
    anyLabel?: string;
    /** Highlight the pill even without a value (e.g. a "More" menu holding the current tab). */
    active?: boolean;
    /** Text on the pill instead of the selected option's label. */
    display?: ReactNode;
    align?: 'start' | 'end';
    /** Never tint the pill: for a choice that is always set, like the sort order, which is not a filter. */
    quiet?: boolean;
    className?: string;
}

/**
 * A pill that opens a designed menu: the filter's name while unset, the choice once set (tinted).
 * Fills its grid cell on phones, sizes to its text on wider screens.
 */
export function FilterMenu<T extends string>({ label, value, options, onChange, anyLabel, active = false, display, align = 'start', quiet = false, className }: FilterMenuProps<T>) {
    const selected = options.find((option) => option.value === value);
    const isSet = !quiet && (selected !== undefined || active);

    return (
        <DropdownMenu.Root modal={false}>
            <DropdownMenu.Trigger
                aria-label={selected ? `${label}: ${selected.label}` : label}
                className={cn(
                    'group pressable inline-flex h-10 min-w-0 items-center justify-between gap-1.5 rounded-lg px-3.5 text-footnote font-medium ring-1 transition-[background-color,color,box-shadow] duration-150 outline-none ring-inset',
                    'focus-visible:ring-2 focus-visible:ring-accent',
                    isSet ? 'bg-primary text-primary-fg ring-transparent' : 'bg-surface text-fg-2 ring-line hover:bg-surface-2 hover:text-fg data-[state=open]:bg-surface-2 data-[state=open]:text-fg',
                    className,
                )}
            >
                <span className="flex min-w-0 items-center gap-1.5">
                    {selected?.mark}
                    <span className="truncate">{display ?? selected?.label ?? label}</span>
                </span>
                <ChevronDown className={cn('size-4 shrink-0 transition-transform duration-200 group-data-[state=open]:rotate-180', isSet ? 'opacity-70' : 'text-fg-3')} aria-hidden="true" />
            </DropdownMenu.Trigger>

            <DropdownMenu.Portal>
                <DropdownMenu.Content
                    align={align}
                    sideOffset={6}
                    collisionPadding={12}
                    className={cn(
                        'z-50 max-h-(--radix-dropdown-menu-content-available-height) min-w-(--radix-dropdown-menu-trigger-width) w-max max-w-[calc(100vw-24px)] scroll-area overflow-y-auto overscroll-contain rounded-xl bg-surface p-1.5 outline-none',
                        'shadow-[0_0_0_1px_var(--line),0_12px_32px_-8px_rgb(0_0_0/0.28),0_4px_10px_-4px_rgb(0_0_0/0.12)]',
                        'origin-(--radix-dropdown-menu-content-transform-origin) transition-[opacity,transform] duration-150 ease-out',
                        'starting:scale-[0.97] starting:opacity-0 motion-reduce:starting:scale-100',
                    )}
                >
                    <DropdownMenu.Label className="px-2.5 pt-1.5 pb-1 text-footnote font-semibold text-fg-2">{label}</DropdownMenu.Label>
                    <DropdownMenu.RadioGroup value={value ?? ''} onValueChange={(next) => onChange(next === '' ? null : (next as T))}>
                        {anyLabel !== undefined && <Item value="" label={anyLabel} />}
                        {options.map((option) => (
                            <Item key={option.value} value={option.value} label={option.label} mark={option.mark} trailing={option.trailing} />
                        ))}
                    </DropdownMenu.RadioGroup>
                </DropdownMenu.Content>
            </DropdownMenu.Portal>
        </DropdownMenu.Root>
    );
}

function Item({ value, label, mark, trailing }: { value: string; label: string; mark?: ReactNode; trailing?: ReactNode }) {
    return (
        <DropdownMenu.RadioItem
            value={value}
            className="flex min-h-11 cursor-pointer items-center gap-2.5 rounded-lg px-2.5 py-1.5 text-callout text-fg outline-none select-none transition-colors duration-100 data-highlighted:bg-fg/6 data-[state=checked]:font-semibold"
        >
            {mark}
            <span className="min-w-0 flex-1">{label}</span>
            {trailing}
            <span className="flex size-4 shrink-0 items-center justify-center">
                <DropdownMenu.ItemIndicator>
                    <Check className="size-4 text-accent" strokeWidth={2.5} aria-hidden="true" />
                </DropdownMenu.ItemIndicator>
            </span>
        </DropdownMenu.RadioItem>
    );
}
