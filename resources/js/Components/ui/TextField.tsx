import { Eye, EyeOff } from 'lucide-react';
import { useId, useState, type InputHTMLAttributes, type ReactNode, type Ref } from 'react';
import { cn } from '@/lib/cn';
import { useT } from '@/lib/i18n';

interface TextFieldProps extends Omit<InputHTMLAttributes<HTMLInputElement>, 'size' | 'prefix'> {
    label: string;
    error?: string;
    hint?: ReactNode;
    prefix?: ReactNode;
    trailing?: ReactNode;
    /** Keeps the label for screen readers only (rows of fields under one heading). */
    hideLabel?: boolean;
    /** A shorter field for dense forms. */
    compact?: boolean;
    ref?: Ref<HTMLInputElement>;
}

export function TextField({ label, error, hint, prefix, trailing, hideLabel = false, compact = false, className, id, ref, ...props }: TextFieldProps) {
    const generatedId = useId();
    const inputId = id ?? generatedId;
    const describedBy = error ? `${inputId}-error` : hint ? `${inputId}-hint` : undefined;

    return (
        <div className={cn('flex flex-col gap-1.5', className)}>
            <label htmlFor={inputId} className={cn('px-1 text-footnote font-medium text-fg-2', hideLabel && 'sr-only')}>
                {label}
            </label>
            <div
                className={cn(
                    compact ? 'h-10' : 'h-12',
                    'flex items-center rounded-lg border bg-surface-2 transition-[border-color,background-color,box-shadow] duration-150 ease-out',
                    'focus-within:border-accent focus-within:bg-surface focus-within:shadow-[0_0_0_4px_var(--accent-soft)]',
                    error ? 'border-danger' : 'border-transparent',
                )}
            >
                {prefix && <span className="pl-4 text-body text-fg-3 tabular-nums select-none">{prefix}</span>}
                <input
                    ref={ref}
                    id={inputId}
                    aria-invalid={error ? true : undefined}
                    aria-describedby={describedBy}
                    className={cn(
                        compact ? 'px-3' : 'px-4',
                        'h-full min-w-0 flex-1 bg-transparent text-body text-fg outline-none placeholder:text-fg-3',
                        prefix && 'pl-2',
                    )}
                    {...props}
                />
                {trailing}
            </div>
            {error ? (
                <p id={`${inputId}-error`} role="alert" className="px-1 text-footnote text-danger">
                    {error}
                </p>
            ) : hint ? (
                <p id={`${inputId}-hint`} className="px-1 text-footnote text-fg-3">
                    {hint}
                </p>
            ) : null}
        </div>
    );
}

export function PasswordField(props: Omit<TextFieldProps, 'type' | 'trailing'>) {
    const [visible, setVisible] = useState(false);
    const t = useT();

    return (
        <TextField
            {...props}
            type={visible ? 'text' : 'password'}
            trailing={
                <button
                    type="button"
                    onClick={() => setVisible((v) => !v)}
                    className="pressable mr-1 flex size-10 items-center justify-center rounded-lg text-fg-3 hover:text-fg"
                    aria-label={visible ? t('Hide password') : t('Show password')}
                    aria-pressed={visible}
                >
                    {visible ? <EyeOff className="size-5" /> : <Eye className="size-5" />}
                </button>
            }
        />
    );
}
