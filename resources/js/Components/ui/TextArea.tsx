import { useId, type TextareaHTMLAttributes } from 'react';
import { cn } from '@/lib/cn';

interface TextAreaProps extends TextareaHTMLAttributes<HTMLTextAreaElement> {
    label: string;
    error?: string;
}

export function TextArea({ label, error, className, id, rows = 3, ...props }: TextAreaProps) {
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
                className={cn(
                    'resize-y rounded-xl border bg-surface-2 px-4 py-3 text-body text-fg outline-none transition-[border-color,background-color,box-shadow] duration-150 ease-out placeholder:text-fg-3',
                    'focus:border-accent focus:bg-surface focus:shadow-[0_0_0_4px_var(--accent-soft)]',
                    error ? 'border-danger' : 'border-transparent',
                )}
                {...props}
            />
            {error && (
                <p role="alert" className="px-1 text-footnote text-danger">
                    {error}
                </p>
            )}
        </div>
    );
}
