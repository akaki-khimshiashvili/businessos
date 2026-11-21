import { ChevronsUpDown } from 'lucide-react';
import { useId, type ReactNode, type SelectHTMLAttributes } from 'react';
import { cn } from '@/lib/cn';

interface SelectProps extends Omit<SelectHTMLAttributes<HTMLSelectElement>, 'size'> {
    label: string;
    error?: string;
    hint?: ReactNode;
    children: ReactNode;
}

/** Native select (best picker on phones) dressed like TextField. */
export function Select({ label, error, hint, className, id, children, ...props }: SelectProps) {
    const generatedId = useId();
    const selectId = id ?? generatedId;

    return (
        <div className={cn('flex flex-col gap-1.5', className)}>
            <label htmlFor={selectId} className="px-1 text-footnote font-medium text-fg-2">
                {label}
            </label>
            <div
                className={cn(
                    'relative flex h-12 items-center rounded-xl border bg-surface-2 transition-[border-color,background-color,box-shadow] duration-150 ease-out',
                    'focus-within:border-accent focus-within:bg-surface focus-within:shadow-[0_0_0_4px_var(--accent-soft)]',
                    error ? 'border-danger' : 'border-transparent',
                )}
            >
                <select
                    id={selectId}
                    aria-invalid={error ? true : undefined}
                    className="h-full w-full cursor-pointer appearance-none bg-transparent pr-10 pl-4 text-body text-fg outline-none"
                    {...props}
                >
                    {children}
                </select>
                <ChevronsUpDown className="pointer-events-none absolute right-3 size-4 text-fg-3" aria-hidden="true" />
            </div>
            {error ? (
                <p role="alert" className="px-1 text-footnote text-danger">
                    {error}
                </p>
            ) : hint ? (
                <p className="px-1 text-footnote text-fg-3">{hint}</p>
            ) : null}
        </div>
    );
}
