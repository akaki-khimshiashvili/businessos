import { useEffect, useRef, useState } from 'react';
import { cn } from '@/lib/cn';
import { useT } from '@/lib/i18n';
import type { ClinicLook, ClinicSections, ClinicWords } from '@/Components/clinic/studio/types';

export interface PreviewPatch {
    look: ClinicLook;
    words: ClinicWords;
    sections: ClinicSections;
}

const DESKTOP = { width: 1280, height: 800 };

/** base64url of the patch as JSON (Unicode safe), for the preview page's ?state= parameter. */
export function encodeState(patch: PreviewPatch): string {
    const bytes = new TextEncoder().encode(JSON.stringify(patch));
    let binary = '';
    bytes.forEach((byte) => {
        binary += String.fromCharCode(byte);
    });

    return btoa(binary).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
}

/**
 * The clinic website as buyers see it. A site that exists gets each change as a message to the page (no reload); before
 * the first deploy the changes travel in the address instead, a moment after they stop.
 */
export function ClinicPreview({ baseUrl, template, patch, stateInUrl, device }: { baseUrl: string; template: string; patch: PreviewPatch; stateInUrl: boolean; device: 'computer' | 'phone' }) {
    const t = useT();
    const frame = useRef<HTMLIFrameElement>(null);
    const box = useRef<HTMLDivElement>(null);
    const [size, setSize] = useState({ width: 0, height: 0 });
    const [loaded, setLoaded] = useState(false);
    const [bust, setBust] = useState(0);
    const [urlState, setUrlState] = useState(() => (stateInUrl ? encodeState(patch) : ''));
    const latest = useRef(patch);
    latest.current = patch;

    const send = () => frame.current?.contentWindow?.postMessage({ type: 'clinic-studio', patch: latest.current }, window.location.origin);

    // Before the first deploy: the state goes in the address, debounced.
    useEffect(() => {
        if (!stateInUrl) {
            return;
        }

        const timer = window.setTimeout(() => setUrlState(encodeState(patch)), 500);

        return () => window.clearTimeout(timer);
    }, [stateInUrl, patch]);

    // After it exists: instant, without a reload.
    useEffect(() => {
        if (!stateInUrl) {
            send();
        }
    }, [patch, stateInUrl]);

    useEffect(() => {
        const onMessage = (event: MessageEvent) => {
            if (event.origin !== window.location.origin || event.source !== frame.current?.contentWindow) {
                return;
            }

            if (event.data?.type === 'clinic-preview-ready') {
                send();
            } else if (event.data?.type === 'clinic-preview-reload') {
                setLoaded(false);
                setBust((value) => value + 1);
            }
        };
        window.addEventListener('message', onMessage);

        return () => window.removeEventListener('message', onMessage);
    }, []);

    useEffect(() => {
        if (!box.current) {
            return;
        }

        const observer = new ResizeObserver(([entry]) => setSize({ width: entry.contentRect.width, height: entry.contentRect.height }));
        observer.observe(box.current);

        return () => observer.disconnect();
    }, []);

    const params = new URLSearchParams();

    if (stateInUrl && urlState) {
        params.set('state', urlState);
    }

    if (bust > 0) {
        params.set('v', String(bust));
    }

    const query = params.toString();
    const src = `${baseUrl.replace(/\/$/, '')}/${template}${query ? `?${query}` : ''}`;

    // A new design is a new page: the skeleton shows again until it has loaded.
    const lastTemplate = useRef(template);
    useEffect(() => {
        if (lastTemplate.current !== template) {
            lastTemplate.current = template;
            setLoaded(false);
        }
    }, [template]);

    const scale = size.width === 0 ? 0.5 : Math.min(1, size.width / DESKTOP.width, size.height / DESKTOP.height);

    const iframe = (
        <iframe
            key={`${device}-${template}-${bust}`}
            ref={frame}
            src={src}
            title={t('Preview')}
            onLoad={() => {
                setLoaded(true);
                send();
            }}
            className={cn('border-0 bg-white', device === 'phone' ? 'size-full' : '')}
            style={device === 'computer' ? { width: DESKTOP.width, height: DESKTOP.height, transform: `scale(${scale})`, transformOrigin: 'top left' } : undefined}
        />
    );

    return (
        <div ref={box} className="relative flex size-full min-h-0 items-center justify-center">
            {device === 'phone' ? (
                <div className="relative h-[min(52rem,100%)] w-97.5 max-w-full overflow-hidden rounded-[2.25rem] border-[6px] border-fg/90 bg-white shadow-raised">
                    {iframe}
                    <Skeleton visible={!loaded} />
                </div>
            ) : (
                <div className="relative overflow-hidden rounded-lg bg-white shadow-raised" style={{ width: DESKTOP.width * scale, height: DESKTOP.height * scale }}>
                    {iframe}
                    <Skeleton visible={!loaded} />
                </div>
            )}
        </div>
    );
}

function Skeleton({ visible }: { visible: boolean }) {
    return (
        <div aria-hidden="true" className={cn('pointer-events-none absolute inset-0 flex flex-col gap-4 bg-surface-2 p-6 transition-opacity duration-200 ease-[cubic-bezier(0.23,1,0.32,1)]', visible ? 'opacity-100' : 'opacity-0')}>
            <div className="h-8 w-1/3 animate-pulse rounded-lg bg-surface-3" />
            <div className="h-24 w-full animate-pulse rounded-xl bg-surface-3" />
            <div className="h-4 w-2/3 animate-pulse rounded bg-surface-3" />
            <div className="h-4 w-1/2 animate-pulse rounded bg-surface-3" />
            <div className="mt-2 grid grid-cols-3 gap-3">
                <div className="h-20 animate-pulse rounded-xl bg-surface-3" />
                <div className="h-20 animate-pulse rounded-xl bg-surface-3" />
                <div className="h-20 animate-pulse rounded-xl bg-surface-3" />
            </div>
        </div>
    );
}
