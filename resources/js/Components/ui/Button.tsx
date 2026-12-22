import { Link, type InertiaLinkProps } from '@inertiajs/react';
import type { ButtonHTMLAttributes, ReactNode, Ref } from 'react';
import { cn } from '@/lib/cn';
import { Spinner } from './Spinner';

type Variant = 'primary' | 'secondary' | 'ghost' | 'danger' | 'danger-soft' | 'success' | 'success-soft';
type Size = 'sm' | 'md' | 'lg';

const variants: Record<Variant, string> = {
    // Ink, not blue: the one solid button on a screen. Blue stays for links and selection.
    primary: 'bg-primary text-primary-fg hover:bg-primary-hover',
    secondary: 'bg-surface text-fg shadow-[inset_0_0_0_1px_var(--line),0_1px_2px_rgb(20_22_28/0.04)] hover:bg-surface-2',
    ghost: 'bg-transparent text-fg-2 hover:bg-fg/5 hover:text-fg',
    danger: 'bg-danger text-white hover:bg-[color-mix(in_oklab,var(--danger)_88%,black)] dark:text-[#2a0805]',
    'danger-soft': 'bg-danger-soft text-danger hover:bg-danger/18',
    // Moving a sale forward (creating an order): green, like money coming in. Dark text on the brighter dark-mode green.
    success: 'bg-success text-white hover:bg-[color-mix(in_oklab,var(--success)_88%,black)] dark:text-[#06210f]',
    'success-soft': 'bg-success-soft text-success hover:bg-success/20',
};

/* Heights keep tap targets at 44px+ on phones. */
const sizes: Record<Size, string> = {
    sm: 'h-9 px-3.5 text-footnote font-semibold rounded-lg gap-1.5',
    md: 'h-11 px-5 text-callout font-semibold rounded-lg gap-2',
    lg: 'h-13 px-6 text-headline rounded-lg gap-2',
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
