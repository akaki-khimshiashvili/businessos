import { Check, ChevronDown, ChevronRight, Heart, Minus, Plus, X, Moon, Sun } from 'lucide-react';
import { memo, useEffect, useRef, useState, type KeyboardEvent as ReactKeyboardEvent, type ReactNode, type RefObject } from 'react';
import { sortSizes, swatch } from './colors';
import { money, useT } from './i18n';
import { Link, rememberCount, rememberedCount, type Nav } from './router';
import { holdToast, saved, toast, toggleSaved, useStore, notify, MAX_QTY } from './store';
import { useTemplate } from './themes';
import type { Channel, Product, ShopLogo } from './types';

/* Photos ------------------------------------------------------------------------------------------------------- */

/** Photos already shown once: drawn again (Back, another page) without fading in a second time. */
const shownPhotos = new Set<string>();

/** Starts fetching a product's large photo before its page opens (the pointer is heading to its card). */
export function preloadPhoto(product: Product): void {
    if (product.image && !shownPhotos.has(product.image)) {
        const image = new Image();
        image.src = product.image;
    }
}

/**
 * The product's photo, or (no photo yet) a quiet tile in the product's own color with its initial in the template's
 * display face, so a catalog without photos still looks deliberate. The box always has the template's shape, so the
 * page never moves when a photo arrives.
 */
export function ProductPhoto({ product, sizes, eager = false, large = false, plain = false }: { product: Product; sizes?: string; eager?: boolean; large?: boolean; plain?: boolean }) {
    const [retried, setRetried] = useState(false);
    const [failed, setFailed] = useState(false);
    // After a failed load, one more try with the large photo alone (a size may still have been in the making).
    const src = product.image && retried ? `${product.image}${product.image.includes('?') ? '&' : '?'}retry=1` : product.image;
    const [loaded, setLoaded] = useState(() => src !== null && shownPhotos.has(src));

    if (src && !failed) {
        return (
            <img
                ref={(image) => {
                    // Cached: complete before React sees it, so no fade.
                    if (image?.complete && image.naturalWidth > 0 && !loaded) {
                        shownPhotos.add(src);
                        setLoaded(true);
                    }
                }}
                src={src}
                srcSet={large || retried ? undefined : (product.srcset ?? undefined)}
                sizes={large || retried ? undefined : sizes}
                alt={product.name}
                loading={eager ? 'eager' : 'lazy'}
                fetchPriority={eager ? 'high' : 'auto'}
                decoding="async"
                draggable={false}
                onLoad={() => {
                    shownPhotos.add(src);
                    setLoaded(true);
                }}
                onError={() => (retried ? setFailed(true) : setRetried(true))}
                data-loaded={loaded || undefined}
                className="photo-img card-photo size-full object-cover"
            />
        );
    }

    const color = swatch(product.colors[0]);

    return (
        <div
            role="img"
            aria-label={product.name}
            className="card-photo relative flex size-full items-center justify-center overflow-hidden"
            style={color ? { backgroundImage: `radial-gradient(120% 90% at 30% 15%, color-mix(in oklab, ${color} 30%, transparent), transparent 70%)` } : undefined}
        >
            {/* "plain": under text of its own (a category tile), so no letter competes with it. */}
            {!plain && (
                <span className="display text-[clamp(2.5rem,10vw,5.5rem)] leading-none text-ink/25 select-none" aria-hidden="true">
                    {Array.from(product.name.trim())[0] ?? '·'}
                </span>
            )}
            {!plain && product.colors.length > 0 && (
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
    const t = useT();
    const off = product.regularPrice ? Math.round((1 - product.price / product.regularPrice) * 100) : 0;

    return (
        <span className={`flex flex-wrap items-baseline gap-x-2 gap-y-0.5 tabular-nums ${large ? 'text-2xl font-semibold' : 'text-[0.95rem] font-medium'}`}>
            <span className={product.regularPrice ? 'text-sale' : 'text-ink'}>{money(product.price)}</span>
            {product.regularPrice !== null && (
                <>
                    <span className={`text-muted line-through ${large ? 'text-base font-normal' : 'text-sm font-normal'}`}>
                        <span className="sr-only">{t('Was')} </span>
                        {money(product.regularPrice)}
                    </span>
                    {large && off > 0 && <span className="text-sm font-semibold text-sale">−{off}%</span>}
                </>
            )}
        </span>
    );
}

/** Small labels on a photo: Sold out / Sale / Few left. */
export function Badges({ product }: { product: Product }) {
    const t = useT();

    if (!product.available) {
        return <span className="badge bg-surface/90 text-muted">{t('Sold out')}</span>;
    }

    return (
        <span className="flex flex-wrap gap-1.5">
            {product.regularPrice !== null && <span className="badge max-w-40 truncate bg-sale text-white">{product.sale ?? t('Sale')}</span>}
            {product.fewLeft && <span className="badge bg-surface/90 text-ink">{t('Few left')}</span>}
        </span>
    );
}

/* Product cards and the grid ------------------------------------------------------------------------------------ */

/** What a card's photo is drawn at, per screen width (the browser picks the smallest photo that is sharp enough). */
function photoSizes(columns: 3 | 4): string {
    return columns === 4 ? '(min-width: 1280px) 300px, (min-width: 1024px) 23vw, (min-width: 768px) 31vw, 48vw' : '(min-width: 1280px) 330px, (min-width: 768px) 31vw, 48vw';
}

export const ProductCard = memo(function ProductCard({ product, nav, eager = false }: { product: Product; nav: Nav; eager?: boolean }) {
    const { card, columns } = useTemplate();
    const raised = card === 'raised';
    const sizes = sortSizes(product.sizes);
    const sizeSummary = sizes.length > 3 ? `${sizes[0]}–${sizes[sizes.length - 1]}` : sizes.join(', ');

    return (
        <div className={`card group relative flex h-full flex-col gap-3 ${raised ? 'rounded-theme bg-surface p-2 shadow-[0_1px_2px_rgb(0_0_0/0.04),0_8px_24px_-12px_rgb(0_0_0/0.12)]' : ''}`}>
            <div className={`photo relative overflow-hidden bg-tint ${product.available ? '' : 'sold-out'}`}>
                <ProductPhoto product={product} eager={eager} sizes={photoSizes(columns)} />
                <span className="pointer-events-none absolute top-2.5 left-2.5 right-12">
                    <Badges product={product} />
                </span>
            </div>
            <div className={`flex min-w-0 flex-1 flex-col gap-1 ${raised ? 'px-1.5 pb-2' : ''}`}>
                <h3 className="line-clamp-2 text-[0.875rem] leading-snug text-pretty [overflow-wrap:break-word] min-[380px]:text-[0.95rem]">
                    {/* The whole card is the link (the heart sits above it). */}
                    <Link nav={nav} to={`p/${product.slug}`} onIntent={() => preloadPhoto(product)} className="focus-ring after:absolute after:inset-0 after:content-['']">
                        {product.name}
                    </Link>
                </h3>
                <Price product={product} />
                {(product.colors.length > 1 || sizeSummary) && (
                    <p className="flex min-w-0 items-center gap-2 text-xs text-muted">
                        {product.colors.length > 1 && (
                            <span className="flex shrink-0 gap-1">
                                {product.colors.slice(0, 4).map((color) => (
                                    <ColorDot key={color} name={color} className="size-2.5" />
                                ))}
                            </span>
                        )}
                        <span className="truncate">{sizeSummary}</span>
                    </p>
                )}
            </div>
            <SaveButton productId={product.id} className={`absolute z-10 ${raised ? 'top-4 right-4' : 'top-2 right-2'}`} small />
        </div>
    );
});

/** How many cards are drawn at first, and how many more each time the buyer nears the end of the list. */
const BATCH = 24;

/**
 * A grid of product cards, drawn in batches: big catalogs open fast, and the next cards appear well before the buyer
 * reaches the end. How many were drawn is remembered for the history entry, so Back draws as many and lands on the
 * same card. Photos load only as they come near the screen.
 */
export function ProductGrid({
    products,
    nav,
    historyKey,
    list,
    limit,
}: {
    products: Product[];
    nav: Nav;
    historyKey: string;
    list: string;
    limit?: number;
}) {
    const { columns } = useTemplate();
    const [shown, setShown] = useState(() => Math.max(BATCH, rememberedCount(historyKey, list) ?? 0));
    const marker = useRef<HTMLLIElement>(null);
    const total = limit ? Math.min(limit, products.length) : products.length;
    const hasMore = shown < total;

    useEffect(() => {
        rememberCount(historyKey, list, shown);
    }, [historyKey, list, shown]);

    useEffect(() => {
        if (!hasMore || !marker.current) {
            return;
        }

        const observer = new IntersectionObserver(([entry]) => entry.isIntersecting && setShown((count) => count + BATCH), { rootMargin: '1600px 0px' });
        observer.observe(marker.current);

        return () => observer.disconnect();
    }, [hasMore, shown]);

    return (
        <ul className={`grid grid-cols-2 gap-x-3 gap-y-8 sm:gap-x-5 md:grid-cols-3 ${columns === 4 ? 'lg:grid-cols-4' : 'lg:gap-x-8'}`}>
            {products.slice(0, Math.min(shown, total)).map((product, index) => (
                <li key={product.id} className="min-w-0">
                    <ProductCard product={product} nav={nav} eager={index < columns} />
                </li>
            ))}
            {hasMore && <li ref={marker} className="col-span-full h-px" aria-hidden="true" />}
        </ul>
    );
}

/* Saving for later --------------------------------------------------------------------------------------------- */

export function SaveButton({ productId, className = '', small = false }: { productId: number; className?: string; small?: boolean }) {
    const t = useT();
    const ids = useStore(saved);
    const isSaved = ids.includes(productId);

    return (
        <button
            type="button"
            onClick={(event) => {
                event.preventDefault();
                notify(toggleSaved(productId) ? t('Saved for later') : t('Removed from saved'));
            }}
            aria-pressed={isSaved}
            aria-label={isSaved ? t('Remove from saved') : t('Save for later')}
            className={`press focus-ring flex items-center justify-center rounded-full ${
                small ? 'size-9 bg-surface/85 text-ink shadow-sm backdrop-blur' : 'size-14 shrink-0 border border-line bg-surface text-ink hover:border-ink/40'
            } ${className}`}
        >
            <Heart className={`heart ${small ? 'size-4' : 'size-5'} ${isSaved ? 'fill-sale text-sale' : ''}`} data-on={isSaved || undefined} strokeWidth={2} />
        </button>
    );
}

/* Controls ------------------------------------------------------------------------------------------------------ */

export function QuantityStepper({ value, onChange, label, compact = false }: { value: number; onChange: (value: number) => void; label: string; compact?: boolean }) {
    const t = useT();
    const size = compact ? 'size-9' : 'size-12';

    return (
        <div className={`flex shrink-0 items-center rounded-button border border-line bg-surface ${compact ? 'h-9' : 'h-14'}`} role="group" aria-label={label}>
            <button type="button" onClick={() => onChange(value - 1)} disabled={value <= 1} className={`press focus-ring flex ${size} items-center justify-center rounded-button disabled:opacity-35`} aria-label={t('Fewer')}>
                <Minus className="size-4" />
            </button>
            <span className={`text-center font-semibold tabular-nums ${compact ? 'w-6 text-sm' : 'w-8'}`} aria-live="polite">
                {value}
            </span>
            <button type="button" onClick={() => onChange(value + 1)} disabled={value >= MAX_QTY} className={`press focus-ring flex ${size} items-center justify-center rounded-button disabled:opacity-35`} aria-label={t('More')}>
                <Plus className="size-4" />
            </button>
        </div>
    );
}

/** A chip that toggles (sizes, colors, filters). */
export function Chip({ selected, onClick, children, disabled = false, label }: { selected: boolean; onClick: () => void; children: ReactNode; disabled?: boolean; label?: string }) {
    return (
        <button
            type="button"
            aria-pressed={selected}
            aria-label={label}
            disabled={disabled}
            onClick={onClick}
            className={`press focus-ring flex min-h-11 max-w-full min-w-11 items-center justify-center gap-2 rounded-button border px-4 text-sm font-medium wrap-any ${
                selected ? 'border-accent bg-accent text-accent-ink' : 'border-line bg-surface text-ink hover:border-ink/40'
            } disabled:cursor-not-allowed disabled:opacity-40 disabled:line-through`}
        >
            {children}
        </button>
    );
}

export function ChannelIcon({ channel, className = 'size-5' }: { channel: Channel; className?: string }) {
    if (channel === 'instagram') {
        return (
            <svg viewBox="0 0 24 24" className={`shrink-0 ${className}`} fill="none" stroke="currentColor" strokeWidth="1.8" aria-hidden="true">
                <rect x="3" y="3" width="18" height="18" rx="5" />
                <circle cx="12" cy="12" r="4.2" />
                <circle cx="17.4" cy="6.6" r="1" fill="currentColor" stroke="none" />
            </svg>
        );
    }

    if (channel === 'messenger') {
        return (
            <svg viewBox="0 0 24 24" className={`shrink-0 ${className}`} fill="currentColor" aria-hidden="true">
                <path d="M12 2.5C6.6 2.5 2.5 6.4 2.5 11.4c0 2.7 1.2 5 3.1 6.6v3.5l3.2-1.8c1 .3 2.1.4 3.2.4 5.4 0 9.5-3.9 9.5-8.8S17.4 2.5 12 2.5Zm1 11.8-2.4-2.6-4.7 2.6 5.2-5.5 2.5 2.6 4.6-2.6-5.2 5.5Z" />
            </svg>
        );
    }

    return (
        <svg viewBox="0 0 24 24" className={`shrink-0 ${className}`} fill="currentColor" aria-hidden="true">
            <path d="M12 2.5a9.4 9.4 0 0 0-8.1 14.2L2.5 21.5l4.9-1.3A9.4 9.4 0 1 0 12 2.5Zm0 17.1c-1.4 0-2.8-.4-4-1.1l-.3-.2-2.9.8.8-2.8-.2-.3A7.7 7.7 0 1 1 12 19.6Zm4.3-5.8c-.2-.1-1.4-.7-1.6-.8-.2-.1-.4-.1-.5.1l-.7.9c-.1.2-.3.2-.5.1a6.3 6.3 0 0 1-3.1-2.7c-.2-.4.2-.4.7-1.2.1-.1 0-.3 0-.4l-.7-1.7c-.2-.5-.4-.4-.5-.4h-.5a.9.9 0 0 0-.7.3 2.8 2.8 0 0 0-.9 2.1c0 1.2.9 2.4 1 2.6.1.2 1.8 2.7 4.3 3.8 1.6.7 2.2.7 3 .6.5-.1 1.4-.6 1.6-1.2.2-.6.2-1.1.1-1.2l-.4-.3Z" />
        </svg>
    );
}

/**
 * A dropdown in the shop's own style (the browser's own list looks out of place on a designed page): a button showing
 * the choice, and a list that opens under it. Arrow keys move, Enter picks, Escape or a tap outside closes.
 */
export function Dropdown<T extends string>({
    value,
    options,
    onChange,
    label,
    className = '',
    align = 'right',
}: {
    value: T;
    options: { value: T; label: string }[];
    onChange: (value: T) => void;
    label: string;
    className?: string;
    align?: 'left' | 'right';
}) {
    const [open, setOpen] = useState(false);
    const [active, setActive] = useState(value);
    const root = useRef<HTMLDivElement>(null);
    const button = useRef<HTMLButtonElement>(null);
    const current = options.find((option) => option.value === value) ?? options[0];

    useEffect(() => {
        if (!open) {
            return;
        }

        setActive(value);
        const onPointer = (event: PointerEvent) => !root.current?.contains(event.target as Node) && setOpen(false);
        document.addEventListener('pointerdown', onPointer);

        return () => document.removeEventListener('pointerdown', onPointer);
    }, [open, value]);

    const pick = (next: T) => {
        onChange(next);
        setOpen(false);
        button.current?.focus();
    };

    const onKeyDown = (event: ReactKeyboardEvent<HTMLDivElement>) => {
        const index = options.findIndex((option) => option.value === active);

        if (!open) {
            if (['ArrowDown', 'ArrowUp', 'Enter', ' '].includes(event.key)) {
                event.preventDefault();
                setOpen(true);
            }

            return;
        }

        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            setActive(options[Math.min(options.length - 1, Math.max(0, index + (event.key === 'ArrowDown' ? 1 : -1)))].value);
        } else if (event.key === 'Home' || event.key === 'End') {
            event.preventDefault();
            setActive(options[event.key === 'Home' ? 0 : options.length - 1].value);
        } else if (event.key === 'Enter' || event.key === ' ') {
            event.preventDefault();
            pick(active);
        } else if (event.key === 'Escape') {
            event.preventDefault();
            setOpen(false);
            button.current?.focus();
        } else if (event.key === 'Tab') {
            setOpen(false);
        }
    };

    return (
        <div ref={root} className={`relative min-w-0 ${className}`} onKeyDown={onKeyDown}>
            <button
                ref={button}
                type="button"
                onClick={() => setOpen((shown) => !shown)}
                aria-haspopup="listbox"
                aria-expanded={open}
                aria-label={`${label}: ${current.label}`}
                className="press focus-ring rounded-button flex h-11 w-full min-w-0 items-center justify-between gap-2 border border-line bg-surface pr-3 pl-4 text-sm font-semibold hover:border-ink/40"
            >
                <span className="truncate">{current.label}</span>
                <ChevronDown className={`size-4 shrink-0 text-muted transition-transform duration-200 ${open ? 'rotate-180' : ''}`} aria-hidden="true" />
            </button>
            <ul
                role="listbox"
                aria-label={label}
                data-open={open}
                inert={!open}
                className={`dropdown rounded-theme absolute top-full z-40 mt-2 min-w-full overflow-hidden border border-line bg-surface p-1.5 shadow-[0_18px_40px_-18px_rgb(0_0_0/0.35)] ${align === 'right' ? 'right-0 origin-top-right' : 'left-0 origin-top-left'}`}
            >
                {options.map((option) => {
                    const selected = option.value === value;

                    return (
                        <li
                            key={option.value}
                            role="option"
                            aria-selected={selected}
                            onPointerEnter={() => setActive(option.value)}
                            onClick={() => pick(option.value)}
                            className={`flex min-h-11 cursor-pointer items-center justify-between gap-6 rounded-[calc(var(--radius)*0.6)] px-3 text-sm whitespace-nowrap ${active === option.value ? 'bg-tint' : ''} ${selected ? 'font-semibold text-ink' : 'text-muted'}`}
                        >
                            {option.label}
                            {selected && <Check className="size-4 shrink-0 text-accent" strokeWidth={2.5} aria-hidden="true" />}
                        </li>
                    );
                })}
            </ul>
        </div>
    );
}

/* Page furniture ------------------------------------------------------------------------------------------------ */

/** Where the page sits: Home › Dresses › Black dress. The last one is the page itself. */
export function Breadcrumbs({ nav, items }: { nav: Nav; items: { label: string; to?: string }[] }) {
    const t = useT();

    return (
        <nav aria-label={t('Breadcrumbs')} className="min-w-0">
            <ol className="flex min-w-0 items-center gap-1 text-sm text-muted">
                {items.map((item, index) => (
                    <li key={index} className={`flex items-center gap-1 ${item.to === undefined ? 'min-w-0' : 'shrink-0'}`}>
                        {index > 0 && <ChevronRight className="size-3.5 shrink-0 opacity-60" aria-hidden="true" />}
                        {item.to !== undefined ? (
                            <Link nav={nav} to={item.to} className="press focus-ring max-w-[14ch] truncate rounded hover:text-ink sm:max-w-[24ch]">
                                {item.label}
                            </Link>
                        ) : (
                            <span className="truncate text-ink" aria-current="page">
                                {item.label}
                            </span>
                        )}
                    </li>
                ))}
            </ol>
        </nav>
    );
}

export function SectionHeader({ title, nav, to, linkLabel }: { title: string; nav: Nav; to?: string; linkLabel?: string }) {
    return (
        <div className="mb-6 flex items-end justify-between gap-4">
            <h2 className="display wrap-any min-w-0 text-[clamp(1.5rem,3.5vw,2.25rem)]">{title}</h2>
            {to !== undefined && linkLabel && (
                <Link nav={nav} to={to} className="press focus-ring flex shrink-0 items-center gap-1 rounded-button py-1 text-sm font-semibold underline-offset-4 hover:underline">
                    {linkLabel}
                    <ChevronRight className="size-4" aria-hidden="true" />
                </Link>
            )}
        </div>
    );
}

export function EmptyState({ title, text, action }: { title: string; text?: string; action?: ReactNode }) {
    return (
        <div className="mx-auto flex max-w-md flex-col items-center gap-3 px-6 py-24 text-center">
            <h2 className="display text-2xl text-balance">{title}</h2>
            {text && <p className="text-pretty text-muted">{text}</p>}
            {action && <div className="mt-3">{action}</div>}
        </div>
    );
}

/* Panels -------------------------------------------------------------------------------------------------------- */

/**
 * A panel over the page: a bottom sheet on phones and a side panel on wider screens ("side"), or a panel dropping from
 * the top ("top", for search). It enters and leaves along the same path. Escape or the scrim closes it; focus moves
 * into it and back to where it was. Its contents are drawn only while it is open (or closing).
 */
export function Sheet({
    open,
    onClose,
    title,
    children,
    footer,
    placement = 'side',
    initialFocus,
    hideTitle = false,
}: {
    open: boolean;
    onClose: () => void;
    title: string;
    children: ReactNode;
    footer?: ReactNode;
    placement?: 'side' | 'top' | 'left' | 'right';
    initialFocus?: RefObject<HTMLElement | null>;
    hideTitle?: boolean;
}) {
    const t = useT();
    const panel = useRef<HTMLDivElement>(null);
    const [mounted, setMounted] = useState(open);
    // The latest handler without re-running the focus effect on every render (which would steal focus from inputs).
    const closeRef = useRef(onClose);
    closeRef.current = onClose;

    useEffect(() => {
        if (open) {
            setMounted(true);

            return;
        }

        const timer = window.setTimeout(() => setMounted(false), 360);

        return () => window.clearTimeout(timer);
    }, [open]);

    useEffect(() => {
        if (!open) {
            return;
        }

        const previous = document.activeElement as HTMLElement | null;
        const onKey = (event: KeyboardEvent) => event.key === 'Escape' && closeRef.current();
        document.addEventListener('keydown', onKey);
        // After the contents are drawn.
        const frame = requestAnimationFrame(() => (initialFocus?.current ?? panel.current)?.focus({ preventScroll: true }));

        return () => {
            cancelAnimationFrame(frame);
            document.removeEventListener('keydown', onKey);
            previous?.focus({ preventScroll: true });
        };
    }, [open, initialFocus]);

    return (
        <div className={`fixed inset-0 z-50 ${open ? '' : 'pointer-events-none'}`} aria-hidden={!open}>
            <div className="scrim absolute inset-0 bg-black/40" data-open={open} onClick={onClose} />
            <div
                ref={panel}
                role="dialog"
                aria-modal="true"
                aria-label={title}
                tabIndex={-1}
                inert={!open}
                data-open={open}
                data-placement={placement}
                className={`sheet absolute flex flex-col bg-surface shadow-2xl outline-none ${
                    placement === 'top'
                        ? 'inset-x-0 top-0 max-h-[92dvh] rounded-b-3xl'
                        : placement === 'left'
                          ? 'inset-y-0 left-0 w-[min(88vw,24rem)] rounded-r-3xl'
                          : placement === 'right'
                            ? 'inset-y-0 right-0 w-[min(88vw,24rem)] rounded-l-3xl'
                            : 'inset-x-0 bottom-0 max-h-[92dvh] rounded-t-3xl md:inset-y-0 md:right-0 md:left-auto md:max-h-none md:w-[28rem] md:rounded-none'
                }`}
            >
                {!hideTitle && (
                    <div className="flex shrink-0 items-center justify-between gap-4 border-b border-line px-5 py-3.5">
                        <h2 className="min-w-0 truncate text-lg font-semibold">{title}</h2>
                        <button type="button" onClick={onClose} className="press focus-ring -mr-2 flex size-10 shrink-0 items-center justify-center rounded-full hover:bg-tint" aria-label={t('Close')}>
                            <X className="size-5" />
                        </button>
                    </div>
                )}
                {/* Drawn as soon as it opens (so focus can land inside), and kept while it slides away. */}
                <div className="min-h-0 flex-1 overflow-y-auto overscroll-contain">{open || mounted ? children : null}</div>
                {footer && (open || mounted) && <div className="shrink-0 border-t border-line px-5 pt-4 pb-[max(1rem,env(safe-area-inset-bottom))]">{footer}</div>}
            </div>
        </div>
    );
}

/** The one message at the bottom of the screen ("Added to bag · View bag"). */
export function Toaster() {
    const current = useStore(toast);
    const [last, setLast] = useState(current);

    // Keep the text while it slides away.
    useEffect(() => {
        if (current) {
            setLast(current);
        }
    }, [current]);

    return (
        <div
            role="status"
            aria-live="polite"
            data-show={current !== null}
            onPointerEnter={() => holdToast(true)}
            onPointerLeave={() => holdToast(false)}
            className="toast fixed left-1/2 z-[60] flex w-[min(92vw,26rem)] -translate-x-1/2 items-center justify-between gap-3 rounded-2xl bg-ink py-2 pr-2 pl-5 text-sm font-medium text-bg shadow-2xl"
        >
            <span className="min-w-0 py-1.5 text-pretty">{last?.message}</span>
            {last?.action ? (
                <button
                    type="button"
                    onClick={() => {
                        last.action?.run();
                        toast.set(null);
                    }}
                    className="press focus-ring shrink-0 rounded-xl bg-bg/15 px-3.5 py-2 font-semibold"
                >
                    {last.action.label}
                </button>
            ) : (
                <span className="h-9" aria-hidden="true" />
            )}
        </div>
    );
}

export type Mode = 'light' | 'dark';

/** The buyer's choice of a light or dark page, in the footer and the phone menu. */
export function ModeChoice({ dark, onMode }: { dark: boolean; onMode: (mode: Mode) => void }) {
    const t = useT();

    return (
        <div className="flex gap-1" role="group" aria-label={t('Appearance')}>
            {(['light', 'dark'] as Mode[]).map((option) => {
                const selected = dark === (option === 'dark');
                const Icon = option === 'dark' ? Moon : Sun;

                return (
                    <button
                        key={option}
                        type="button"
                        onClick={() => onMode(option)}
                        aria-pressed={selected}
                        className={`press focus-ring rounded-button flex h-10 items-center gap-1.5 px-3.5 text-sm font-medium ${selected ? 'bg-ink text-bg' : 'text-muted hover:bg-tint hover:text-ink'}`}
                    >
                        <Icon className="size-4" aria-hidden="true" />
                        {option === 'dark' ? t('Dark') : t('Light')}
                    </button>
                );
            })}
        </div>
    );
}

/**
 * The shop's logo where its name would be, or the name itself. Its height is fixed by "className" and its width capped,
 * so a tall, wide or oversized picture never changes the size of what holds it.
 */
export function ShopMark({ shop, className }: { shop: { name: string; logo?: ShopLogo | null }; className: string }) {
    const [failed, setFailed] = useState<string | null>(null);
    const logo = shop.logo;

    if (!logo || failed === logo.image) {
        return <>{shop.name}</>;
    }

    // A backing only where the logo would vanish into the page.
    const backing = logo.tone === 'dark' ? 'rounded-md dark:bg-white dark:px-2 dark:py-1' : logo.tone === 'light' ? 'rounded-md bg-[#141414] px-2 py-1 dark:bg-transparent dark:px-0 dark:py-0' : '';

    return <img src={logo.image} alt={shop.name} onError={() => setFailed(logo.image)} draggable={false} className={`block w-auto object-contain ${backing} ${className}`} />;
}
