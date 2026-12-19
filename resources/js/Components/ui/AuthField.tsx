import { Eye, EyeOff, TriangleAlert } from 'lucide-react';
import { useId, useState, type InputHTMLAttributes, type KeyboardEvent, type ReactNode, type Ref } from 'react';
import { cn } from '@/lib/cn';
import { useT } from '@/lib/i18n';

interface AuthFieldProps extends Omit<InputHTMLAttributes<HTMLInputElement>, 'size' | 'prefix'> {
    label: string;
    error?: string;
    hint?: ReactNode;
    /** A fixed lead-in such as a calling code; keeps the label lifted. */
    prefix?: ReactNode;
    trailing?: ReactNode;
    ref?: Ref<HTMLInputElement>;
}

/**
 * The sign-in family's field: the label rests inside the box and lifts into a caption once there is something to say,
 * and a thin beam draws under the box from the left while it has focus. Same props as TextField, so pages swap freely.
 */
export function AuthField({ label, error, hint, prefix, trailing, className, id, ref, placeholder, onKeyUp, ...props }: AuthFieldProps) {
    const generatedId = useId();
    const inputId = id ?? generatedId;
    const describedBy = error ? `${inputId}-error` : hint ? `${inputId}-hint` : undefined;
    const lifted = prefix ? 'top-2 translate-y-0 text-[0.6875rem] leading-4' : undefined;

    return (
        <div className={cn('flex flex-col gap-1.5', className)}>
            <div
                className={cn(
                    'group/field relative flex h-14 items-center overflow-hidden rounded-xl border bg-surface-2/70 transition-[border-color,background-color,box-shadow] duration-200 ease-out',
                    'hover:bg-surface-2 focus-within:bg-surface focus-within:shadow-[0_0_0_4px_var(--accent-soft)]',
                    error ? 'border-danger auth-field-shake' : 'border-line focus-within:border-fg/30',
                )}
            >
                {prefix && <span className="relative z-10 mt-4 pl-4 text-body text-fg-3 tabular-nums select-none">{prefix}</span>}
                <input
                    ref={ref}
                    id={inputId}
                    placeholder={placeholder ?? ' '}
                    aria-invalid={error ? true : undefined}
                    aria-describedby={describedBy}
                    onKeyUp={onKeyUp}
                    className={cn(
                        'peer relative z-10 h-full min-w-0 flex-1 bg-transparent pt-5 text-body text-fg outline-none',
                        prefix ? 'pl-2' : 'pl-4',
                        trailing ? 'pr-1' : 'pr-4',
                        'placeholder:text-transparent focus:placeholder:text-fg-3/70',
                    )}
                    {...props}
                />
                <label
                    htmlFor={inputId}
                    className={cn(
                        'pointer-events-none absolute z-0 origin-left -translate-y-1/2 text-body text-fg-3 transition-[top,transform,font-size,color] duration-200 ease-[cubic-bezier(0.23,1,0.32,1)]',
                        'left-4',
                        lifted ?? 'top-1/2',
                        // Lift on focus, when filled (the placeholder is gone) and when the browser autofills.
                        'peer-focus:top-2 peer-focus:translate-y-0 peer-focus:text-[0.6875rem] peer-focus:leading-4 peer-focus:text-fg-2',
                        'peer-not-placeholder-shown:top-2 peer-not-placeholder-shown:translate-y-0 peer-not-placeholder-shown:text-[0.6875rem] peer-not-placeholder-shown:leading-4',
                        'peer-autofill:top-2 peer-autofill:translate-y-0 peer-autofill:text-[0.6875rem] peer-autofill:leading-4',
                        error && 'text-danger peer-focus:text-danger',
                    )}
                >
                    {label}
                </label>
                {trailing && <span className="relative z-10 flex items-center">{trailing}</span>}
                {/* The beam: draws from the left on focus, and stays as a hairline in the error colour. */}
                <span
                    aria-hidden="true"
                    className={cn(
                        'pointer-events-none absolute inset-x-0 bottom-0 h-0.5 origin-left scale-x-0 transition-transform duration-500 ease-[cubic-bezier(0.23,1,0.32,1)] group-focus-within/field:scale-x-100',
                        error ? 'scale-x-100 bg-danger' : 'bg-linear-to-r from-accent via-accent to-accent/0',
                    )}
                />
            </div>
            {error ? (
                <p id={`${inputId}-error`} role="alert" className="flex items-center gap-1.5 px-1 text-footnote text-danger">
                    <TriangleAlert className="size-3.5 shrink-0" aria-hidden="true" />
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

/** A password field with a show/hide button and a quiet Caps Lock warning. */
export function AuthPasswordField(props: Omit<AuthFieldProps, 'type' | 'trailing'>) {
    const [visible, setVisible] = useState(false);
    const [capsLock, setCapsLock] = useState(false);
    const t = useT();

    const watchCapsLock = (event: KeyboardEvent<HTMLInputElement>) => {
        setCapsLock(event.getModifierState('CapsLock'));
        props.onKeyUp?.(event);
    };

    return (
        <AuthField
            {...props}
            type={visible ? 'text' : 'password'}
            onKeyUp={watchCapsLock}
            onBlur={(event) => {
                setCapsLock(false);
                props.onBlur?.(event);
            }}
            hint={capsLock && !props.error ? <span className="font-medium text-warning">{t('Caps Lock is on')}</span> : props.hint}
            trailing={
                <button
                    type="button"
                    onClick={() => setVisible((value) => !value)}
                    className="pressable mr-1.5 flex size-10 items-center justify-center rounded-lg text-fg-3 transition-colors duration-150 hover:text-fg focus-visible:outline-2 focus-visible:outline-accent"
                    aria-label={visible ? t('Hide password') : t('Show password')}
                    aria-pressed={visible}
                >
                    {visible ? <EyeOff className="size-5" /> : <Eye className="size-5" />}
                </button>
            }
        />
    );
}
