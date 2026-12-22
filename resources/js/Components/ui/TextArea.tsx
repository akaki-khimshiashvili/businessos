import { useId, type TextareaHTMLAttributes } from 'react';
import { cn } from '@/lib/cn';

interface TextAreaProps extends TextareaHTMLAttributes<HTMLTextAreaElement> {
    label: string;
    error?: string;
    /** A line under the field saying what to write (hidden while there is an error). */
    hint?: string;
}

export function TextArea({ label, error, hint, className, id, rows = 3, ...props }: TextAreaProps) {
    const generatedId = useId();
    const inputId = id ?? generatedId;

    return (
        <div className={cn('flex flex-col gap-1.5', className)}>
            <label htmlFor={inputId} className="px-1 text-footnote font-medium text-fg-2">
                {label}
            </label>
            <textarea
                id={inputId}
                rows={rows}
                aria-invalid={error ? true : undefined}
                aria-describedby={hint && !error ? `${inputId}-hint` : undefined}
                className={cn(
                    'resize-y rounded-lg border bg-surface px-4 py-3 text-body text-fg outline-none transition-[border-color,background-color,box-shadow] duration-150 ease-out placeholder:text-fg-3',
                    'focus:border-accent focus:shadow-[0_0_0_3px_var(--accent-soft)]',
                    error ? 'border-danger' : 'border-line hover:border-(--scrollbar-thumb)',
                )}
                {...props}
            />
            {hint && !error && (
                <p id={`${inputId}-hint`} className="px-1 text-footnote text-pretty text-fg-3">
                    {hint}
                </p>
            )}
            {error && (
                <p role="alert" className="px-1 text-footnote text-danger">
                    {error}
                </p>
            )}
        </div>
    );
}
