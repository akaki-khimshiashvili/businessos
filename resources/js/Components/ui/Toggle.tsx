import { useId, type ReactNode } from 'react';
import { cn } from '@/lib/cn';

interface ToggleProps {
    checked: boolean;
    onChange: (checked: boolean) => void;
    label: ReactNode;
    description?: ReactNode;
    className?: string;
}

/** iOS-style switch. The whole row is the tap target. */
export function Toggle({ checked, onChange, label, description, className }: ToggleProps) {
    const id = useId();

    return (
        <label htmlFor={id} className={cn('flex min-h-11 cursor-pointer items-center justify-between gap-4', className)}>
            <span className="flex flex-col">
                <span className="text-callout text-fg">{label}</span>
                {description && <span className="text-footnote text-fg-3">{description}</span>}
            </span>
            <span className="relative inline-flex shrink-0">
                <input id={id} type="checkbox" role="switch" checked={checked} onChange={(e) => onChange(e.target.checked)} className="peer sr-only" />
                <span
                    className={cn(
                        'h-[31px] w-[51px] rounded-full transition-colors duration-200 ease-out',
                        'peer-focus-visible:outline-2 peer-focus-visible:outline-offset-2 peer-focus-visible:outline-accent',
                        checked ? 'bg-success' : 'bg-surface-3',
                    )}
                />
                <span
                    className={cn(
                        'absolute top-[2px] left-[2px] size-[27px] rounded-full bg-white shadow-[0_3px_8px_rgb(0_0_0/0.15),0_1px_1px_rgb(0_0_0/0.16)]',
                        'transition-transform duration-200 ease-[cubic-bezier(0.23,1,0.32,1)]',
                        checked && 'translate-x-5',
                    )}
                />
            </span>
        </label>
    );
}
