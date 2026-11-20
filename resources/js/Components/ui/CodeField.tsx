import { useEffect, useId, useRef, useState } from 'react';
import { cn } from '@/lib/cn';

interface CodeFieldProps {
    value: string;
    onChange: (value: string) => void;
    onComplete?: (value: string) => void;
    error?: string;
    label: string;
    length?: number;
    disabled?: boolean;
}

/**
 * One real input (so paste, autofill from the email app and screen readers just work)
 * drawn as separate digit cells.
 */
export function CodeField({ value, onChange, onComplete, error, label, length = 6, disabled }: CodeFieldProps) {
    const id = useId();
    const inputRef = useRef<HTMLInputElement>(null);
    const [focused, setFocused] = useState(false);

    useEffect(() => {
        inputRef.current?.focus();
    }, []);

    const handleChange = (raw: string) => {
        const digits = raw.replace(/\D+/g, '').slice(0, length);
        onChange(digits);

        if (digits.length === length) {
            onComplete?.(digits);
        }
    };

    const activeIndex = Math.min(value.length, length - 1);

    return (
        <div className="flex flex-col gap-2">
            <label htmlFor={id} className="sr-only">
                {label}
            </label>
            <div className="relative">
                <input
                    ref={inputRef}
                    id={id}
                    value={value}
                    onChange={(e) => handleChange(e.target.value)}
                    onFocus={() => setFocused(true)}
                    onBlur={() => setFocused(false)}
                    inputMode="numeric"
                    autoComplete="one-time-code"
                    pattern="[0-9]*"
                    maxLength={length}
                    disabled={disabled}
                    aria-invalid={error ? true : undefined}
                    aria-describedby={error ? `${id}-error` : undefined}
                    className="absolute inset-0 z-10 h-full w-full cursor-text opacity-0"
                />
                <div className="grid gap-2" style={{ gridTemplateColumns: `repeat(${length}, minmax(0, 1fr))` }} aria-hidden="true">
                    {Array.from({ length }, (_, i) => {
                        const char = value[i] ?? '';
                        const isActive = i === activeIndex;

                        return (
                            <div
                                key={i}
                                className={cn(
                                    'flex aspect-[4/5] max-h-16 items-center justify-center rounded-xl border bg-surface-2 text-title font-semibold tabular-nums',
                                    'transition-[border-color,box-shadow,background-color] duration-150 ease-out',
                                    error ? 'border-danger' : 'border-transparent',
                                    isActive && focused && !error && 'border-accent bg-surface shadow-[0_0_0_4px_var(--accent-soft)]',
                                )}
                            >
                                {char}
                            </div>
                        );
                    })}
                </div>
            </div>
            {error && (
                <p id={`${id}-error`} role="alert" className="text-center text-footnote text-danger">
                    {error}
                </p>
            )}
        </div>
    );
}
