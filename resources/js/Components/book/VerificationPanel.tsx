import { useEffect, useRef, useState } from 'react';
import { Spinner } from '@/Components/ui/Spinner';
import { call, type Verification } from '@/lib/book';
import { cn } from '@/lib/cn';
import { useT } from '@/lib/i18n';

interface Props<V> {
    verification: Verification;
    verifyUrl: string;
    resendUrl: string;
    /** Where to start a new booking once this one has lapsed. */
    bookUrl: string;
    /** The booking changed: the right code made it real, or a new code was sent. */
    onChange: (visit: V) => void;
    /** The five minutes ran out. */
    onExpired?: () => void;
}

/** "4:07" from a number of seconds. */
function clock(seconds: number): string {
    const safe = Math.max(0, seconds);

    return `${Math.floor(safe / 60)}:${String(safe % 60).padStart(2, '0')}`;
}

function secondsUntil(iso: string, now: number): number {
    return Math.max(0, Math.ceil((new Date(iso).getTime() - now) / 1000));
}

/**
 * "Enter the code we sent you" for a website booking that is not real yet: one large code field, the time left, and
 * a way to ask for a new code. Used on the confirmation, the visit page and the text message page.
 */
export function VerificationPanel<V extends { verification: Verification | null }>({ verification, verifyUrl, resendUrl, bookUrl, onChange, onExpired }: Props<V>) {
    const t = useT();
    const [state, setState] = useState(verification);
    const [code, setCode] = useState('');
    const [busy, setBusy] = useState<'verify' | 'resend' | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [sent, setSent] = useState(false);
    const [now, setNow] = useState(() => Date.now());
    const input = useRef<HTMLInputElement>(null);
    const expiredCalled = useRef(false);

    useEffect(() => {
        setState(verification);
    }, [verification]);

    useEffect(() => {
        const timer = window.setInterval(() => setNow(Date.now()), 1000);

        return () => window.clearInterval(timer);
    }, []);

    const left = secondsUntil(state.expiresAt, now);
    const wait = secondsUntil(state.resendAt, now);
    const expired = left <= 0;

    useEffect(() => {
        if (expired && !expiredCalled.current) {
            expiredCalled.current = true;
            onExpired?.();
        }
    }, [expired, onExpired]);

    const submit = async (value: string) => {
        if (busy || value.length !== 6 || expired) {
            return;
        }

        setBusy('verify');
        setError(null);
        const reply = await call<{ visit: V; verification?: Verification | null }>('POST', verifyUrl, { code: value });
        setBusy(null);

        if (reply.ok && reply.data) {
            onChange(reply.data.visit);

            return;
        }

        if (reply.data && 'verification' in reply.data && reply.data.verification) {
            setState(reply.data.verification);
        }

        setCode('');
        setError(reply.data?.errors?.code?.[0] ?? reply.data?.message ?? t('Something went wrong. Please try again.'));
        input.current?.focus();
    };

    const resend = async () => {
        if (busy || wait > 0) {
            return;
        }

        setBusy('resend');
        setError(null);
        const reply = await call<{ visit: V }>('POST', resendUrl);
        setBusy(null);

        if (reply.ok && reply.data) {
            setSent(true);
            setCode('');
            setState(reply.data.visit.verification ?? state);
            onChange(reply.data.visit);
            input.current?.focus();

            return;
        }

        const next = (reply.data as { verification?: Verification | null } | null)?.verification;

        if (next) {
            setState(next);
        }

        setError(reply.data?.message ?? t('Something went wrong. Please try again.'));
    };

    if (expired) {
        return (
            <div role="alert" className="flex flex-col gap-3 rounded-2xl bg-warning-soft p-4 text-left">
                <p className="text-[1rem] font-semibold text-fg">{t('The time ran out')}</p>
                <p className="text-[0.9375rem] text-pretty text-fg-2">{t('We did not get the code in time, so the booking was cancelled and the time is free again.')}</p>
                <a href={bookUrl} className="pressable sheen flex h-12 w-full items-center justify-center rounded-full bg-accent text-[1rem] font-semibold text-accent-fg">{t('Book again')}</a>
            </div>
        );
    }

    return (
        <form
            onSubmit={(event) => {
                event.preventDefault();
                void submit(code);
            }}
            className="flex flex-col gap-3 rounded-2xl bg-surface-2 p-4 text-left"
            aria-label={t('Confirm your phone number')}
        >
            <div className="flex flex-col gap-1">
                <p className="text-[1rem] font-semibold text-fg">{t('Waiting for verification')}</p>
                <p className="text-[0.9375rem] text-pretty text-fg-2">
                    {state.phoneEnd ? t('Enter the code we sent to the number ending in :end.', { end: state.phoneEnd }) : t('Enter the code we sent you.')}
                </p>
                <p className="text-[0.9375rem] text-pretty text-fg-2">{t('After verification you can see your booking details right here.')}</p>
            </div>

            <label htmlFor="booking-code" className="sr-only">{t('Code from the text message')}</label>
            <input
                ref={input}
                id="booking-code"
                data-autofocus
                autoFocus
                value={code}
                onChange={(event) => {
                    const digits = event.target.value.replace(/\D+/g, '').slice(0, 6);
                    setCode(digits);
                    setError(null);

                    if (digits.length === 6) {
                        void submit(digits);
                    }
                }}
                inputMode="numeric"
                autoComplete="one-time-code"
                pattern="[0-9]*"
                maxLength={12}
                placeholder="••••••"
                aria-invalid={error ? true : undefined}
                aria-describedby={error ? 'booking-code-error' : undefined}
                disabled={busy === 'verify'}
                className={cn(
                    'h-16 w-full rounded-2xl border bg-surface text-center text-[2rem] font-semibold tracking-[0.4em] text-fg tabular-nums outline-none transition-[border-color,box-shadow] duration-150 ease-out placeholder:text-fg-3',
                    'focus:border-accent focus:shadow-[0_0_0_4px_var(--accent-soft)]',
                    error ? 'border-danger' : 'border-transparent',
                )}
            />
            {error && <p id="booking-code-error" role="alert" className="text-[0.8125rem] font-medium text-danger">{error}</p>}
            {sent && !error && <p role="status" className="text-[0.8125rem] text-fg-2">{t('A new code is on its way.')}</p>}

            <p className="text-[0.8125rem] text-fg-3 tabular-nums" aria-live="off">
                {t('Time left: :time', { time: clock(left) })}
            </p>

            <button
                type="submit"
                disabled={code.length !== 6 || busy !== null}
                aria-busy={busy === 'verify'}
                className="pressable sheen relative flex h-14 w-full items-center justify-center rounded-full bg-accent text-[1.0625rem] font-semibold text-accent-fg disabled:opacity-40"
            >
                <span className={cn('transition-opacity duration-150', busy === 'verify' && 'opacity-0')}>{t('Confirm booking')}</span>
                {busy === 'verify' && <Spinner className="absolute" />}
            </button>

            {state.resendsLeft > 0 ? (
                <button
                    type="button"
                    onClick={resend}
                    disabled={wait > 0 || busy !== null}
                    aria-busy={busy === 'resend'}
                    className="pressable flex min-h-11 items-center justify-center gap-2 rounded-full px-4 text-[0.9375rem] font-semibold text-accent tabular-nums disabled:text-fg-3"
                >
                    {busy === 'resend' && <Spinner className="size-4" />}
                    {wait > 0 ? t('Send a new code in :time', { time: clock(wait) }) : t('Send a new code')}
                </button>
            ) : (
                <p className="text-center text-[0.8125rem] text-fg-3">{t('No more codes can be sent for this booking.')}</p>
            )}
        </form>
    );
}
