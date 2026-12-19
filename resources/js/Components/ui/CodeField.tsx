import { TriangleAlert } from 'lucide-react';
import { Fragment, useEffect, useId, useRef, useState } from 'react';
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
 * drawn as separate digit cells, grouped in halves with a dash between them. The cell being typed in blinks a caret
 * and draws a beam under itself.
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
    const groupEnd = Math.floor(length / 2);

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
                <div className="flex items-center gap-1.5 sm:gap-2" aria-hidden="true">
                    {Array.from({ length }, (_, i) => {
                        const char = value[i] ?? '';
                        const isActive = i === activeIndex && focused && !disabled && value.length < length;

                        return (
                            <Fragment key={i}>
                                {i === groupEnd && <span className="mx-0.5 h-px w-2.5 shrink-0 bg-fg-3/60 sm:w-3.5" />}
                                <div
                                    className={cn(
                                        'relative flex h-16 min-w-0 flex-1 items-center justify-center overflow-hidden rounded-xl border bg-surface-2/70 font-mono text-[1.625rem] font-medium tabular-nums text-fg',
                                        'transition-[border-color,box-shadow,background-color] duration-200 ease-out',
                                        error ? 'border-danger auth-field-shake' : char ? 'border-fg/25 bg-surface' : 'border-line',
                                        isActive && !error && 'border-fg/30 bg-surface shadow-[0_0_0_4px_var(--accent-soft)]',
                                    )}
                                >
                                    {char}
                                    {isActive && !char && <span className="auth-caret h-7 w-0.5 rounded-full bg-accent" />}
                                    <span
                                        className={cn(
                                            'absolute inset-x-0 bottom-0 h-0.5 origin-left transition-[transform,background-color] duration-300 ease-[cubic-bezier(0.23,1,0.32,1)]',
                                            error ? 'scale-x-100 bg-danger' : isActive ? 'scale-x-100 bg-accent' : char ? 'scale-x-100 bg-fg/20' : 'scale-x-0 bg-accent',
                                        )}
                                    />
                                </div>
                            </Fragment>
                        );
                    })}
                </div>
            </div>
            {error && (
                <p id={`${id}-error`} role="alert" className="flex items-center justify-center gap-1.5 text-footnote text-danger">
                    <TriangleAlert className="size-3.5 shrink-0" aria-hidden="true" />
                    {error}
                </p>
            )}
        </div>
    );
}
