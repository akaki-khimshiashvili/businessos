import { X } from 'lucide-react';
import { useEffect, useRef, useState, type ReactNode } from 'react';
import { swatch } from './colors';
import { money, useT } from './i18n';
import type { Channel, Product } from './types';

/**
 * The product's photo, or (no photo yet) a quiet tile in the product's own color with its initial in the template's
 * display face, so a catalog without photos still looks deliberate.
 */
export function ProductPhoto({ product, className = '', eager = false }: { product: Product; className?: string; eager?: boolean }) {
    const [failed, setFailed] = useState(false);
    const [loaded, setLoaded] = useState(false);

    if (product.image && !failed) {
        // Lazy: the browser fetches it only as it nears the screen. The tint holds its place, and the photo fades in
        // once it is ready (a cached one is complete at once, with no fade).
        return (
            <div className="size-full bg-tint">
                <img
                    ref={(image) => {
                        if (image?.complete && image.naturalWidth > 0) {
                            setLoaded(true);
                        }
                    }}
                    src={product.image}
                    alt={product.name}
                    loading={eager ? 'eager' : 'lazy'}
                    fetchPriority={eager ? 'high' : 'auto'}
                    decoding="async"
                    onLoad={() => setLoaded(true)}
                    onError={() => setFailed(true)}
                    className={`card-photo size-full object-cover transition-opacity duration-300 ${loaded ? 'opacity-100' : 'opacity-0'} ${className}`}
                />
            </div>
        );
    }

    const color = swatch(product.colors[0]);

    return (
        <div
            role="img"
            aria-label={product.name}
            className={`card-photo relative flex size-full items-center justify-center overflow-hidden bg-tint ${className}`}
            style={color ? { backgroundImage: `radial-gradient(120% 90% at 30% 15%, color-mix(in oklab, ${color} 30%, transparent), transparent 70%)` } : undefined}
        >
            <span className="display text-[clamp(3rem,12vw,6rem)] leading-none text-ink/25 select-none" aria-hidden="true">
                {Array.from(product.name.trim())[0] ?? '·'}
            </span>
            {product.colors.length > 0 && (
                <span className="absolute bottom-3 left-3 flex gap-1" aria-hidden="true">
                    {product.colors.slice(0, 5).map((name) => (
                        <ColorDot key={name} name={name} className="size-3" />
                    ))}
                </span>
            )}
        </div>
    );
}

export function ColorDot({ name, className = 'size-4' }: { name: string; className?: string }) {
    const color = swatch(name);

    if (!color) {
        return null;
    }

    return <span className={`inline-block shrink-0 rounded-full ring-1 ring-ink/15 ${className}`} style={{ backgroundColor: color }} />;
}

export function Price({ product, large = false }: { product: Product; large?: boolean }) {
    return (
        <span className={`flex flex-wrap items-baseline gap-x-2 tabular-nums ${large ? 'text-2xl font-semibold' : 'text-[0.95rem] font-medium'}`}>
            <span className={product.regularPrice ? 'text-sale' : 'text-ink'}>{money(product.price)}</span>
            {product.regularPrice !== null && <span className={`text-muted line-through ${large ? 'text-base font-normal' : 'text-sm font-normal'}`}>{money(product.regularPrice)}</span>}
        </span>
    );
}

/** Small labels on a card: Sold out / Sale / Few left. */
export function Badges({ product }: { product: Product }) {
    const t = useT();

    if (!product.available) {
        return <span className="rounded-button bg-surface/90 px-2.5 py-1 text-xs font-semibold text-muted backdrop-blur">{t('Sold out')}</span>;
    }

    return (
        <span className="flex flex-wrap gap-1.5">
            {product.regularPrice !== null && <span className="rounded-button bg-sale px-2.5 py-1 text-xs font-semibold text-white">{product.sale ?? t('Sale')}</span>}
            {product.fewLeft && <span className="rounded-button bg-surface/90 px-2.5 py-1 text-xs font-semibold text-ink backdrop-blur">{t('Few left')}</span>}
        </span>
    );
}

export function ChannelIcon({ channel, className = 'size-5' }: { channel: Channel; className?: string }) {
    if (channel === 'instagram') {
        return (
            <svg viewBox="0 0 24 24" className={className} fill="none" stroke="currentColor" strokeWidth="1.8" aria-hidden="true">
                <rect x="3" y="3" width="18" height="18" rx="5" />
                <circle cx="12" cy="12" r="4.2" />
                <circle cx="17.4" cy="6.6" r="1" fill="currentColor" stroke="none" />
            </svg>
        );
    }

    if (channel === 'messenger') {
        return (
            <svg viewBox="0 0 24 24" className={className} fill="currentColor" aria-hidden="true">
                <path d="M12 2.5C6.6 2.5 2.5 6.4 2.5 11.4c0 2.7 1.2 5 3.1 6.6v3.5l3.2-1.8c1 .3 2.1.4 3.2.4 5.4 0 9.5-3.9 9.5-8.8S17.4 2.5 12 2.5Zm1 11.8-2.4-2.6-4.7 2.6 5.2-5.5 2.5 2.6 4.6-2.6-5.2 5.5Z" />
            </svg>
        );
    }

    return (
        <svg viewBox="0 0 24 24" className={className} fill="currentColor" aria-hidden="true">
            <path d="M12 2.5a9.4 9.4 0 0 0-8.1 14.2L2.5 21.5l4.9-1.3A9.4 9.4 0 1 0 12 2.5Zm0 17.1c-1.4 0-2.8-.4-4-1.1l-.3-.2-2.9.8.8-2.8-.2-.3A7.7 7.7 0 1 1 12 19.6Zm4.3-5.8c-.2-.1-1.4-.7-1.6-.8-.2-.1-.4-.1-.5.1l-.7.9c-.1.2-.3.2-.5.1a6.3 6.3 0 0 1-3.1-2.7c-.2-.4.2-.4.7-1.2.1-.1 0-.3 0-.4l-.7-1.7c-.2-.5-.4-.4-.5-.4h-.5a.9.9 0 0 0-.7.3 2.8 2.8 0 0 0-.9 2.1c0 1.2.9 2.4 1 2.6.1.2 1.8 2.7 4.3 3.8 1.6.7 2.2.7 3 .6.5-.1 1.4-.6 1.6-1.2.2-.6.2-1.1.1-1.2l-.4-.3Z" />
        </svg>
    );
}

/**
 * A panel for the filters: a bottom sheet on phones, a side panel on wider screens. Escape or the scrim closes it;
 * focus moves into it on open and back to the button on close.
 */
export function Sheet({ open, onClose, title, children, footer }: { open: boolean; onClose: () => void; title: string; children: ReactNode; footer?: ReactNode }) {
    const t = useT();
    const panel = useRef<HTMLDivElement>(null);

    useEffect(() => {
        if (!open) {
            return;
        }

        const previous = document.activeElement as HTMLElement | null;
        const onKey = (event: KeyboardEvent) => event.key === 'Escape' && onClose();
        document.addEventListener('keydown', onKey);
        document.documentElement.style.overflow = 'hidden';
        panel.current?.focus();

        return () => {
            document.removeEventListener('keydown', onKey);
            document.documentElement.style.overflow = '';
            previous?.focus();
        };
    }, [open, onClose]);

    return (
        <div className={`fixed inset-0 z-50 ${open ? '' : 'pointer-events-none'}`} aria-hidden={!open}>
            <div className={`scrim absolute inset-0 bg-black/40 ${open ? 'opacity-100' : 'opacity-0'}`} onClick={onClose} />
            <div
                ref={panel}
                role="dialog"
                aria-modal="true"
                aria-label={title}
                tabIndex={-1}
                inert={!open}
                data-open={open}
                className="sheet absolute inset-x-0 bottom-0 flex max-h-[88dvh] flex-col rounded-t-3xl bg-surface shadow-2xl outline-none md:inset-y-0 md:right-0 md:left-auto md:max-h-none md:w-[26rem] md:rounded-none"
            >
                <div className="flex items-center justify-between gap-4 border-b border-line px-5 py-4">
                    <h2 className="text-lg font-semibold">{title}</h2>
                    <button type="button" onClick={onClose} className="press focus-ring -mr-2 flex size-10 items-center justify-center rounded-full hover:bg-tint" aria-label={t('Close')}>
                        <X className="size-5" />
                    </button>
                </div>
                <div className="flex-1 overflow-y-auto overscroll-contain px-5 py-5">{children}</div>
                {footer && <div className="border-t border-line px-5 py-4 pb-[max(1rem,env(safe-area-inset-bottom))]">{footer}</div>}
            </div>
        </div>
    );
}

/** One short message at the bottom of the screen. */
export function useToast(): [ReactNode, (message: string) => void] {
    const [message, setMessage] = useState<string | null>(null);
    const [show, setShow] = useState(false);
    const timer = useRef<number | undefined>(undefined);

    const notify = (text: string) => {
        setMessage(text);
        setShow(true);
        window.clearTimeout(timer.current);
        timer.current = window.setTimeout(() => setShow(false), 3800);
    };

    const node = (
        <div
            role="status"
            aria-live="polite"
            data-show={show}
            className="toast fixed bottom-[max(1.25rem,env(safe-area-inset-bottom))] left-1/2 z-[60] w-[min(92vw,26rem)] -translate-x-1/2 rounded-2xl bg-ink px-5 py-3.5 text-center text-sm font-medium text-bg shadow-2xl"
        >
            {message}
        </div>
    );

    return [node, notify];
}

/** A chip that toggles (sizes, colors, categories). */
export function Chip({ selected, onClick, children, disabled = false, label }: { selected: boolean; onClick: () => void; children: ReactNode; disabled?: boolean; label?: string }) {
    return (
        <button
            type="button"
            aria-pressed={selected}
            aria-label={label}
            disabled={disabled}
            onClick={onClick}
            className={`press focus-ring flex min-h-11 min-w-11 items-center justify-center gap-2 rounded-button border px-4 text-sm font-medium ${
                selected ? 'border-accent bg-accent text-accent-ink' : 'border-line bg-surface text-ink hover:border-ink/40'
            } disabled:cursor-not-allowed disabled:opacity-40 disabled:line-through`}
        >
            {children}
        </button>
    );
}
