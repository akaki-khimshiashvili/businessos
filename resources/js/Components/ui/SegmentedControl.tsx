import { motion, useReducedMotion } from 'motion/react';
import { useEffect, useLayoutEffect, useRef, useState, type ReactNode } from 'react';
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

/**
 * One pill that glides to the selected option. It is measured from the real button, so options
 * of different widths (long Georgian labels) work, and it moves on tap instead of waiting for the server.
 */
export function SegmentedControl<T extends string>({ value, options, onChange, label, className }: SegmentedControlProps<T>) {
    const reduceMotion = useReducedMotion();
    const buttons = useRef(new Map<T, HTMLButtonElement>());
    const [selected, setSelected] = useState(value);
    const [pill, setPill] = useState<{ x: number; width: number } | null>(null);
    const hasMeasured = useRef(false);

    // The server's answer wins: follows back/forward navigation and rejected changes.
    useEffect(() => setSelected(value), [value]);

    useLayoutEffect(() => {
        const measure = () => {
            const button = buttons.current.get(selected);

            if (button) {
                setPill({ x: button.offsetLeft, width: button.offsetWidth });
            }
        };

        measure();

        const observer = new ResizeObserver(measure);
        buttons.current.forEach((button) => observer.observe(button));

        return () => observer.disconnect();
    }, [selected, options.length]);

    const animateNow = hasMeasured.current && !reduceMotion;

    if (pill) {
        hasMeasured.current = true;
    }

    return (
        <div role="radiogroup" aria-label={label} className={cn('material relative inline-flex w-fit max-w-full min-h-9 rounded-xl border border-line p-0.5 shadow-card', className)}>
            {pill && (
                <motion.span
                    aria-hidden="true"
                    initial={false}
                    animate={{ x: pill.x - 2, width: pill.width }}
                    transition={animateNow ? spring.default : { duration: 0 }}
                    className="absolute inset-y-0.5 left-0.5 rounded-[0.6rem] bg-surface shadow-[0_1px_3px_rgb(0_0_0/0.12),0_0_0_0.5px_rgb(0_0_0/0.04)] dark:bg-surface-3"
                />
            )}
            {options.map((option) => {
                const isSelected = option.value === selected;

                return (
                    <button
                        key={option.value}
                        ref={(node) => {
                            if (node) {
                                buttons.current.set(option.value, node);
                            } else {
                                buttons.current.delete(option.value);
                            }
                        }}
                        type="button"
                        role="radio"
                        aria-checked={isSelected}
                        aria-label={option.ariaLabel}
                        onClick={() => {
                            if (option.value !== selected) {
                                setSelected(option.value);
                                onChange(option.value);
                            }
                        }}
                        className={cn(
                            'relative flex min-w-0 flex-auto items-center justify-center gap-1.5 rounded-lg px-1.5 py-1 text-center text-footnote leading-tight font-semibold transition-colors duration-150 sm:px-3',
                            isSelected ? 'text-fg' : 'text-fg-2 hover:text-fg',
                        )}
                    >
                        {/* Segments share the width equally; a label that does not fit wraps between words (the control grows) instead of being cut. */}
                        <span className="relative flex min-w-0 flex-wrap items-center justify-center gap-x-1.5 gap-y-0.5 [overflow-wrap:normal] [&>span]:text-pretty [&>svg]:size-4 [&>svg]:shrink-0">
                            {typeof option.label === 'string' ? <span>{option.label}</span> : option.label}
                        </span>
                    </button>
                );
            })}
        </div>
    );
}
