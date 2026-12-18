import * as DropdownMenu from '@radix-ui/react-dropdown-menu';
import { Check, ChevronsUpDown, type LucideIcon } from 'lucide-react';
import { Fragment, useId, type CSSProperties } from 'react';
import { GLOSS, type GlossTone } from '@/Components/ui/Glass';
import { cn } from '@/lib/cn';

export interface MenuSelectOption<T extends string> {
    value: T;
    label: string;
    icon?: LucideIcon;
    tone?: GlossTone;
}

export interface MenuSelectGroup<T extends string> {
    /** Optional heading; groups after the first are set apart by a hairline. */
    label?: string;
    options: MenuSelectOption<T>[];
}

interface MenuSelectProps<T extends string> {
    label: string;
    value: T;
    onChange: (value: T) => void;
    groups: MenuSelectGroup<T>[];
    disabled?: boolean;
    className?: string;
    /** A shorter field for dense forms. */
    compact?: boolean;
}

/** The colored icon tile used on chat cards, so the menu speaks the same visual language. */
function OptionIcon({ icon: Icon, tone }: { icon?: LucideIcon; tone?: GlossTone }) {
    if (!Icon) {
        return null;
    }

    return (
        <span
            className="flex size-7 shrink-0 items-center justify-center rounded-[9px] bg-[color-mix(in_oklab,var(--tone)_15%,transparent)] text-(--tone) [&_svg]:size-4"
            style={{ '--tone': tone ? GLOSS[tone] : 'var(--fg-2)' } as CSSProperties}
            aria-hidden="true"
        >
            <Icon strokeWidth={2.2} />
        </span>
    );
}

/**
 * A select with a designed menu: icons, group headings and a check on the current choice.
 * Looks like Select when closed; use the native Select where a plain list is enough.
 */
export function MenuSelect<T extends string>({ label, value, onChange, groups, disabled = false, className, compact = false }: MenuSelectProps<T>) {
    const labelId = useId();
    const selected = groups.flatMap((group) => group.options).find((option) => option.value === value);

    return (
        <div className={cn('flex flex-col gap-1.5', className)}>
            <span id={labelId} className="px-1 text-footnote font-medium text-fg-2">
                {label}
            </span>

            <DropdownMenu.Root modal={false}>
                <DropdownMenu.Trigger
                    disabled={disabled}
                    aria-labelledby={labelId}
                    className={cn(
                        cn('group flex w-full items-center gap-3 rounded-lg border border-transparent bg-surface-2 pr-3 text-left text-body', compact ? 'h-10 pl-1' : 'h-12 pl-2.5'),
                        ' text-fg outline-none',
                        'transition-[border-color,background-color,box-shadow] duration-150 ease-out hover:bg-surface-3 disabled:cursor-not-allowed disabled:opacity-60',
                        'focus-visible:border-accent focus-visible:bg-surface focus-visible:shadow-[0_0_0_4px_var(--accent-soft)]',
                        'data-[state=open]:border-accent data-[state=open]:bg-surface data-[state=open]:shadow-[0_0_0_4px_var(--accent-soft)]',
                    )}
                >
                    <OptionIcon icon={selected?.icon} tone={selected?.tone} />
                    <span className={cn('min-w-0 flex-1 truncate', !selected?.icon && 'pl-1.5')}>{selected?.label}</span>
                    <ChevronsUpDown className="size-4 shrink-0 text-fg-3 transition-colors group-hover:text-fg-2" aria-hidden="true" />
                </DropdownMenu.Trigger>

                <DropdownMenu.Portal>
                    <DropdownMenu.Content
                        align="start"
                        sideOffset={6}
                        collisionPadding={12}
                        className={cn(
                            'z-50 w-(--radix-dropdown-menu-trigger-width) max-h-(--radix-dropdown-menu-content-available-height) min-w-56 scroll-area overflow-y-auto rounded-xl bg-surface p-1.5 outline-none',
                            'shadow-[0_0_0_1px_var(--line),0_12px_32px_-8px_rgb(0_0_0/0.28),0_4px_10px_-4px_rgb(0_0_0/0.12)]',
                            'origin-(--radix-dropdown-menu-content-transform-origin) transition-[opacity,transform] duration-150 ease-out',
                            'starting:scale-[0.97] starting:opacity-0 motion-reduce:starting:scale-100',
                        )}
                    >
                        <DropdownMenu.RadioGroup value={value} onValueChange={(next) => next !== value && onChange(next as T)}>
                            {groups.map((group, index) => (
                                <Fragment key={group.label ?? index}>
                                    {index > 0 && <DropdownMenu.Separator className="mx-2 my-1.5 h-px bg-separator" />}
                                    {group.label && <DropdownMenu.Label className="px-2.5 pt-1.5 pb-1 text-footnote font-semibold text-fg-2">{group.label}</DropdownMenu.Label>}
                                    {group.options.map((option) => (
                                        <DropdownMenu.RadioItem
                                            key={option.value}
                                            value={option.value}
                                            className={cn(
                                                'flex min-h-11 cursor-pointer items-center gap-3 rounded-lg px-2 py-1.5 text-callout text-fg outline-none select-none',
                                                'transition-colors duration-100 data-highlighted:bg-fg/6 data-[state=checked]:font-semibold',
                                            )}
                                        >
                                            <OptionIcon icon={option.icon} tone={option.tone} />
                                            <span className={cn('min-w-0 flex-1', !option.icon && 'pl-1')}>{option.label}</span>
                                            <DropdownMenu.ItemIndicator>
                                                <Check className="size-4 text-accent" strokeWidth={2.5} aria-hidden="true" />
                                            </DropdownMenu.ItemIndicator>
                                        </DropdownMenu.RadioItem>
                                    ))}
                                </Fragment>
                            ))}
                        </DropdownMenu.RadioGroup>
                    </DropdownMenu.Content>
                </DropdownMenu.Portal>
            </DropdownMenu.Root>
        </div>
    );
}
