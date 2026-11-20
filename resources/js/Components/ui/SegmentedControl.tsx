import { motion, useReducedMotion } from 'motion/react';
import { useId, type ReactNode } from 'react';
import { cn } from '@/lib/cn';
import { spring } from '@/lib/motion';

interface Option<T extends string> {
    value: T;
    label: ReactNode;
    ariaLabel?: string;
}

interface SegmentedControlProps<T extends string> {
    value: T;
    options: Option<T>[];
    onChange: (value: T) => void;
    label: string;
    className?: string;
}

/** The selected pill slides between options; it is rarely used, so the motion earns its place. */
export function SegmentedControl<T extends string>({ value, options, onChange, label, className }: SegmentedControlProps<T>) {
    const layoutId = useId();
    const reduceMotion = useReducedMotion();

    return (
        <div role="radiogroup" aria-label={label} className={cn('flex h-9 rounded-[10px] bg-surface-2 p-0.5', className)}>
            {options.map((option) => {
                const selected = option.value === value;

                return (
                    <button
                        key={option.value}
                        type="button"
                        role="radio"
                        aria-checked={selected}
                        aria-label={option.ariaLabel}
                        onClick={() => onChange(option.value)}
                        className={cn(
                            'relative flex flex-1 items-center justify-center gap-1.5 rounded-lg px-3 text-footnote font-semibold transition-colors duration-150',
                            selected ? 'text-fg' : 'text-fg-2 hover:text-fg',
                        )}
                    >
                        {selected && (
                            <motion.span
                                layoutId={layoutId}
                                transition={reduceMotion ? { duration: 0 } : spring.default}
                                className="absolute inset-0 rounded-lg bg-surface shadow-[0_1px_3px_rgb(0_0_0/0.12),0_0_0_0.5px_rgb(0_0_0/0.04)] dark:bg-surface-3"
                            />
                        )}
                        <span className="relative flex items-center gap-1.5 [&>svg]:size-4">{option.label}</span>
                    </button>
                );
            })}
        </div>
    );
}
