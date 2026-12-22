import { useEffect, useRef, useState } from 'react';
import { useLocale, useT } from '@/lib/i18n';

const SCRIPT = 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit';

let loading: Promise<void> | null = null;

/** Loads Cloudflare's script once; a failed load can be tried again. */
function loadTurnstile(): Promise<void> {
    if (window.turnstile) {
        return Promise.resolve();
    }

    loading ??= new Promise<void>((resolve, reject) => {
        const script = document.createElement('script');
        script.src = SCRIPT;
        script.async = true;
        script.onload = () => resolve();
        script.onerror = () => {
            script.remove();
            loading = null;
            reject(new Error('turnstile'));
        };
        document.head.appendChild(script);
    });

    return loading;
}

/**
 * The Cloudflare Turnstile check (managed mode). It hands the token up while it is valid and null when it expires,
 * fails or is reset; `resetKey` changes after a failed send (a token works once). The box keeps its height so the form
 * does not jump while it loads.
 */
export function TurnstileWidget({ siteKey, onToken, resetKey }: { siteKey: string; onToken: (token: string | null) => void; resetKey: number }) {
    const t = useT();
    const locale = useLocale();
    const box = useRef<HTMLDivElement>(null);
    const widget = useRef<string | null>(null);
    const callback = useRef(onToken);
    const [failed, setFailed] = useState(false);
    const [attempt, setAttempt] = useState(0);

    callback.current = onToken;

    useEffect(() => {
        let cancelled = false;
        setFailed(false);
        callback.current(null);

        loadTurnstile().then(
            () => {
                if (cancelled || !box.current || !window.turnstile) {
                    return;
                }

                widget.current = window.turnstile.render(box.current, {
                    sitekey: siteKey,
                    theme: 'auto',
                    size: 'flexible',
                    language: locale,
                    callback: (token) => callback.current(token),
                    'expired-callback': () => callback.current(null),
                    'timeout-callback': () => callback.current(null),
                    'error-callback': () => callback.current(null),
                });
            },
            () => {
                if (!cancelled) {
                    setFailed(true);
                }
            },
        );

        return () => {
            cancelled = true;

            if (widget.current !== null) {
                window.turnstile?.remove(widget.current);
                widget.current = null;
            }
        };
    }, [siteKey, locale, attempt]);

    useEffect(() => {
        if (resetKey > 0 && widget.current !== null) {
            callback.current(null);
            window.turnstile?.reset(widget.current);
        }
    }, [resetKey]);

    return (
        <div className="flex flex-col gap-2">
            <div ref={box} className="min-h-[65px] w-full" aria-label={t('Confirming you are not a robot…')} />
            {failed && (
                <div role="alert" className="flex flex-col items-start gap-2 text-[0.875rem] text-danger">
                    <p>{t('Could not load the security check. Check your connection and try again.')}</p>
                    <button type="button" onClick={() => setAttempt((current) => current + 1)} className="inline-flex min-h-11 items-center font-semibold text-accent underline underline-offset-2">
                        {t('Try the security check again')}
                    </button>
                </div>
            )}
        </div>
    );
}
