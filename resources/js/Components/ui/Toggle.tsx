import { useId, type ReactNode } from 'react';
import { cn } from '@/lib/cn';

interface ToggleProps {
    checked: boolean;
    onChange: (checked: boolean) => void;
    label: ReactNode;
    description?: ReactNode;
    className?: string;
    /** A smaller switch in front of its label, for dense lists. */
    compact?: boolean;
}

/** iOS-style switch. The whole row is the tap target. */
export function Toggle({ checked, onChange, label, description, className, compact = false }: ToggleProps) {
    const id = useId();

    return (
        <label htmlFor={id} className={cn('flex cursor-pointer items-center gap-4', compact ? 'min-h-9 flex-row-reverse justify-end gap-3' : 'min-h-11 justify-between', className)}>
            <span className="flex flex-col">
                <span className="text-callout text-fg">{label}</span>
                {description && <span className="text-footnote text-fg-3">{description}</span>}
            </span>
            <span className="relative inline-flex shrink-0">
                <input id={id} type="checkbox" role="switch" checked={checked} onChange={(e) => onChange(e.target.checked)} className="peer sr-only" />
                <span
                    className={cn(
                        'rounded-full transition-colors duration-200 ease-out',
                        compact ? 'h-[22px] w-[38px]' : 'h-[26px] w-[44px]',
                        'peer-focus-visible:outline-2 peer-focus-visible:outline-offset-2 peer-focus-visible:outline-accent',
                        checked ? 'bg-accent' : 'bg-fg/18',
                    )}
                />
                <span
                    className={cn(
                        'absolute top-[2px] left-[2px] rounded-full bg-white shadow-[0_1px_3px_rgb(0_0_0/0.22)]',
                        compact ? 'size-[18px]' : 'size-[22px]',
                        'transition-transform duration-200 ease-[cubic-bezier(0.23,1,0.32,1)]',
                        checked && (compact ? 'translate-x-4' : 'translate-x-[18px]'),
                    )}
                />
            </span>
        </label>
    );
}
