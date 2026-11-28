import { Link, type InertiaLinkProps } from '@inertiajs/react';
import type { ButtonHTMLAttributes, ReactNode, Ref } from 'react';
import { cn } from '@/lib/cn';
import { Spinner } from './Spinner';

type Variant = 'primary' | 'secondary' | 'ghost' | 'danger' | 'danger-soft' | 'success' | 'success-soft';
type Size = 'sm' | 'md' | 'lg';

const variants: Record<Variant, string> = {
    primary: 'sheen bg-accent text-accent-fg hover:bg-accent-hover',
    secondary: 'bg-surface-2 text-fg shadow-[inset_0_0_0_1px_var(--line)] hover:bg-surface-3',
    ghost: 'bg-transparent text-accent hover:bg-accent-soft',
    danger: 'bg-danger text-white shadow-[inset_0_1px_0_rgb(255_255_255/0.2),0_6px_16px_-8px_var(--danger)] hover:opacity-90',
    'danger-soft': 'bg-danger-soft text-danger hover:opacity-80',
    // Moving a sale forward (creating an order): green, like money coming in. Dark text on the brighter dark-mode green.
    success: 'sheen bg-success text-white shadow-[inset_0_1px_0_rgb(255_255_255/0.2),0_6px_16px_-8px_var(--success)] hover:brightness-105 dark:text-[#06210f]',
    'success-soft': 'bg-success-soft text-success hover:bg-success/20',
};

/* Heights keep tap targets at 44px+ on phones. */
const sizes: Record<Size, string> = {
    sm: 'h-9 px-3.5 text-footnote font-semibold rounded-[10px] gap-1.5',
    md: 'h-12 px-5 text-callout font-semibold rounded-xl gap-2',
    lg: 'h-14 px-6 text-headline rounded-2xl gap-2',
};

export function buttonClasses(variant: Variant = 'primary', size: Size = 'md', fullWidth = false, className?: string) {
    return cn(
        'pressable relative inline-flex shrink-0 items-center justify-center whitespace-nowrap select-none',
        'disabled:cursor-not-allowed disabled:opacity-50',
        variants[variant],
        sizes[size],
        fullWidth && 'w-full',
        className,
    );
}

interface ButtonProps extends ButtonHTMLAttributes<HTMLButtonElement> {
    variant?: Variant;
    size?: Size;
    fullWidth?: boolean;
    loading?: boolean;
    icon?: ReactNode;
    ref?: Ref<HTMLButtonElement>;
}

export function Button({ variant, size, fullWidth, loading = false, icon, className, children, disabled, type = 'button', ref, ...props }: ButtonProps) {
    return (
        <button ref={ref} type={type} disabled={disabled || loading} aria-busy={loading || undefined} className={buttonClasses(variant, size, fullWidth, className)} {...props}>
            {/* Label blurs out while loading so the swap reads as one control changing state. */}
            <span
                className={cn(
                    'inline-flex items-center gap-[inherit] transition-[opacity,filter] duration-200 ease-out',
                    loading && 'opacity-0 blur-[2px]',
                )}
            >
                {icon}
                {children}
            </span>
            {loading && (
                <span className="absolute inset-0 flex items-center justify-center">
                    <Spinner />
                </span>
            )}
        </button>
    );
}

type LinkButtonProps = Omit<InertiaLinkProps, 'size'> & {
    variant?: Variant;
    size?: Size;
    fullWidth?: boolean;
    icon?: ReactNode;
};

export function LinkButton({ variant, size, fullWidth, icon, className, children, ...props }: LinkButtonProps) {
    return (
        <Link prefetch={!props.method || props.method === 'get'} className={buttonClasses(variant, size, fullWidth, typeof className === 'string' ? className : undefined)} {...props}>
            {icon}
            {children}
        </Link>
    );
}
