import { Check, ChevronDown, ChevronRight, Heart, Minus, Plus, X, Moon, Ruler, Sun } from 'lucide-react';
import { memo, useEffect, useId, useLayoutEffect, useRef, useState, type KeyboardEvent as ReactKeyboardEvent, type PointerEvent as ReactPointerEvent, type ReactNode, type RefObject } from 'react';
import { sortSizes, swatch, swatchFill } from './colors';
import { useMyAdvice } from './fit';
import { money, useT } from './i18n';
import { Link, rememberCount, rememberedCount, type Nav } from './router';
import { holdToast, saved, toast, toggleSaved, useStore, notify, MAX_QTY } from './store';
import { useTemplate } from './themes';
import type { Channel, Product, ShopLogo } from './types';

/* Text ---------------------------------------------------------------------------------------------------------- */

/** A name whose short hyphenated words ("15-ის") stay on one line: browsers would otherwise break them at the hyphen. */
export function KeepHyphens({ text }: { text: string }) {
    if (!text.includes('-')) {
        return <>{text}</>;
    }

    return (
        <>
            {text.split(/(\s+)/).map((word, index) =>
                word.includes('-') && word.length <= 12 ? (
                    <span key={index} className="whitespace-nowrap">
                        {word}
                    </span>
                ) : (
                    word
                ),
            )}
        </>
    );
}

/** A long list folded to its first items, with a button that shows the rest (none when nearly all of it fits anyway). */
export function useFold<T>(items: T[], limit: number, keep?: (item: T) => boolean): { shown: T[]; folds: boolean; open: boolean; toggle: () => void } {
    const [open, setOpen] = useState(false);
    const folds = items.length > limit + 2;
    const shown = !folds || open ? items : items.filter((item, index) => index < limit || keep?.(item));

    return { shown, folds, open, toggle: () => setOpen((current) => !current) };
}

export function FoldButton({ open, onClick, label, className = '' }: { open: boolean; onClick: () => void; label: string; className?: string }) {
    const t = useT();

    return (
        <button type="button" onClick={onClick} aria-expanded={open} className={`press focus-ring flex min-h-11 w-fit items-center gap-1.5 rounded-lg text-sm font-semibold ${className}`}>
            {open ? t('Show less') : label}
            <ChevronDown className={`size-4 transition-transform duration-200 ${open ? 'rotate-180' : ''}`} aria-hidden="true" />
        </button>
    );
}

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
            style={color ? { backgroundImage: `radial-gradient(120% 90% at 30% 15%, color-mix(in oklab, ${color} 16%, transparent), transparent 70%)` } : undefined}
        >
            {/* "plain": under text of its own (a category tile), so no letter competes with it. */}
            {!plain && (
                <span className="display text-[clamp(2.5rem,10vw,5.5rem)] leading-none text-ink/25 select-none" aria-hidden="true">
                    {Array.from(product.name.trim())[0] ?? '·'}
                </span>
            )}
            {!plain && product.colors.length > 0 && (
                <span className="absolute right-3 bottom-3 flex gap-1 max-sm:hidden" aria-hidden="true">
                    {product.colors.slice(0, 5).map((name) => (
                        <ColorDot key={name} name={name} className="size-3" />
                    ))}
                </span>
            )}
        </div>
    );
}

export function ColorDot({ name, className = 'size-4' }: { name: string; className?: string }) {
    const fill = swatchFill(name);

    if (!fill) {
        return null;
    }

    return <span className={`inline-block shrink-0 rounded-full ring-1 ring-ink/15 ${className}`} style={{ background: fill }} />;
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
        <span className="flex min-w-0 flex-wrap gap-1.5">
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
    const t = useT();
    const raised = card === 'raised';
    const sizes = sortSizes(product.sizes);
    // The buyer's own size (from the size advisor), only while this item has it in stock.
    const suggested = useMyAdvice(product)?.size ?? null;
    const mySize = suggested !== null && product.variants.some((variant) => variant.available && variant.size === suggested) ? suggested : null;
    const sizeSummary = sizes.length > 3 ? `${sizes[0]}–${sizes[sizes.length - 1]}` : sizes.join(', ');

    return (
        <div className={`card group relative flex h-full flex-col gap-3 ${raised ? 'rounded-theme bg-surface p-2 shadow-[0_1px_2px_rgb(0_0_0/0.04),0_8px_24px_-12px_rgb(0_0_0/0.12)]' : ''}`}>
            <div className={`photo relative overflow-hidden bg-tint ${product.available ? '' : 'sold-out'}`}>
                <ProductPhoto product={product} eager={eager} sizes={photoSizes(columns)} />
                <span className={`pointer-events-none absolute bottom-2.5 left-2.5 flex sm:top-2.5 sm:right-12 sm:bottom-auto ${mySize ? 'right-18' : 'right-2.5'}`}>
                    <Badges product={product} />
                </span>
                {mySize && (
                    <span className="badge pointer-events-none absolute right-2.5 bottom-2.5 inline-flex! max-w-[calc(100%-1.25rem)] items-center gap-1.5 bg-ink text-bg" data-my-size={mySize}>
                        <Ruler className="size-3.5 shrink-0" aria-hidden="true" />
                        <span className="max-sm:sr-only">{t('Your size')}:</span>
                        <span className="truncate">{mySize}</span>
                    </span>
                )}
            </div>
            <div className={`flex min-w-0 flex-1 flex-col gap-1 ${raised ? 'px-1.5 pb-2' : ''}`}>
                <h3 className="line-clamp-2 text-[0.875rem] leading-snug text-pretty [overflow-wrap:break-word] min-[380px]:text-[0.95rem]">
                    {/* The whole card is the link (the heart sits above it). */}
                    <Link nav={nav} to={`p/${product.slug}`} onIntent={() => preloadPhoto(product)} className="focus-ring after:absolute after:inset-0 after:content-['']">
                        <KeepHyphens text={product.name} />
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

    // A shortened list ("See all" leads to the rest) shows whole rows only, at every width: 2, 3 or 4 to a row.
    const cut = limit !== undefined && products.length > limit;
    const whole = (perRow: number) => Math.max(perRow, Math.floor(total / perRow) * perRow);
    const visibility = (index: number) =>
        cut ? `${index < whole(2) ? 'block' : 'hidden'} ${index < whole(3) ? 'md:block' : 'md:hidden'} ${columns === 4 ? (index < whole(4) ? 'lg:block' : 'lg:hidden') : ''}` : '';

    return (
        <ul className={`grid grid-cols-2 gap-x-3 gap-y-8 sm:gap-x-5 md:grid-cols-3 ${columns === 4 ? 'lg:grid-cols-4' : 'lg:gap-x-8'}`}>
            {products.slice(0, Math.min(shown, total)).map((product, index) => (
                <li key={product.id} className={`min-w-0 ${visibility(index)}`}>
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
    const list = useRef<HTMLUListElement>(null);
    const id = useId();
    const { up, room } = useListRoom(open, button, list);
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

    useEffect(() => {
        if (open) {
            list.current?.querySelector('[data-active]')?.scrollIntoView({ block: 'nearest' });
        }
    }, [open, active]);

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
                aria-controls={id}
                aria-activedescendant={open ? `${id}-${active}` : undefined}
                aria-label={`${label}: ${current.label}`}
                className="press focus-ring rounded-button flex h-11 w-full min-w-0 items-center justify-between gap-2 border border-line bg-surface pr-3 pl-4 text-sm font-semibold hover:border-ink/40"
            >
                <span className="truncate">{current.label}</span>
                <ChevronDown className={`size-4 shrink-0 text-muted transition-transform duration-200 ${open ? 'rotate-180' : ''}`} aria-hidden="true" />
            </button>
            <ul
                ref={list}
                id={id}
                role="listbox"
                aria-label={label}
                data-open={open}
                inert={!open}
                data-up={up || undefined}
                style={{ maxHeight: room }}
                className={`${DROPDOWN_LIST} w-max max-w-[min(20rem,calc(100vw-2rem))] min-w-full ${align === 'right' ? 'right-0' : 'left-0'} ${up ? 'bottom-full mb-2' : 'top-full mt-2'} ${up ? (align === 'right' ? 'origin-bottom-right' : 'origin-bottom-left') : align === 'right' ? 'origin-top-right' : 'origin-top-left'}`}
            >
                {options.map((option) => {
                    const selected = option.value === value;

                    return (
                        <li
                            key={option.value}
                            id={`${id}-${option.value}`}
                            role="option"
                            data-active={active === option.value || undefined}
                            aria-selected={selected}
                            onPointerEnter={() => setActive(option.value)}
                            onClick={() => pick(option.value)}
                            className={`flex min-h-11 cursor-pointer items-center justify-between gap-6 rounded-inner px-3 py-2 text-sm ${active === option.value ? 'bg-tint' : ''} ${selected ? 'font-semibold text-ink' : 'text-muted'}`}
                        >
                            <span className="wrap-any min-w-0">{option.label}</span>
                            {selected && <Check className="size-4 shrink-0 text-accent" strokeWidth={2.5} aria-hidden="true" />}
                        </li>
                    );
                })}
            </ul>
        </div>
    );
}

/** The open list of a dropdown: the shop's surface and corners, and its own scrolling when it is long. */
const DROPDOWN_LIST = 'dropdown rounded-panel absolute z-40 overflow-y-auto overscroll-contain border border-line bg-surface p-1.5 shadow-[0_18px_40px_-18px_rgb(0_0_0/0.35)]';

/** The tallest an open list gets, and the least it is still useful at. */
const LIST_HEIGHT = 320;
const LIST_LEAST = 150;

/** Where a list opens, under its field or above it, and how tall it can be there (measured as it opens). */
function useListRoom(open: boolean, field: RefObject<HTMLElement | null>, list: RefObject<HTMLElement | null>): { up: boolean; room: number } {
    const [place, setPlace] = useState({ up: false, room: LIST_HEIGHT });

    useLayoutEffect(() => {
        if (!open || !field.current || !list.current) {
            return;
        }

        const box = field.current.getBoundingClientRect();
        // Inside a panel, the panel's scrolling part is all the room there is.
        const area = field.current.closest('[data-sheet-body]')?.getBoundingClientRect() ?? { top: 0, bottom: window.innerHeight };
        const below = area.bottom - box.bottom - 16;
        const above = box.top - area.top - 16;
        const up = below < Math.min(LIST_LEAST, list.current.scrollHeight) && above > below;
        setPlace({ up, room: Math.max(LIST_LEAST, Math.min(LIST_HEIGHT, up ? above : below)) });
    }, [open, field, list]);

    return place;
}

/**
 * A text field with suggestions in the shop's own style (the browser's own list looks different in every browser). Any
 * other text can be typed too: arrow keys move, Enter or a tap picks, Escape closes only the list.
 */
export function SuggestField({
    value,
    onChange,
    suggestions,
    input,
}: {
    value: string;
    onChange: (value: string) => void;
    /** What to offer, and the other words that find it ("Tbilisi" for "თბილისი"). */
    suggestions: { value: string; also?: string }[];
    input: Record<string, unknown> & { id: string };
}) {
    const [open, setOpen] = useState(false);
    const [active, setActive] = useState(-1);
    const root = useRef<HTMLDivElement>(null);
    const box = useRef<HTMLInputElement>(null);
    const list = useRef<HTMLUListElement>(null);
    const typed = value.trim().toLocaleLowerCase();
    const exact = suggestions.some((item) => item.value.toLocaleLowerCase() === typed);
    const matches = typed === '' || exact ? suggestions : suggestions.filter((item) => `${item.value} ${item.also ?? ''}`.toLocaleLowerCase().includes(typed));
    const shown = open && matches.length > 0;
    const { up, room } = useListRoom(shown, box, list);
    const listId = `${input.id}-list`;

    useEffect(() => {
        list.current?.querySelector('[data-active]')?.scrollIntoView({ block: 'nearest' });
    }, [active, shown]);

    const pick = (next: string) => {
        onChange(next);
        setOpen(false);
        setActive(-1);
    };

    const onKeyDown = (event: ReactKeyboardEvent<HTMLInputElement>) => {
        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            setOpen(true);
            setActive((index) => Math.min(matches.length - 1, Math.max(0, index + (event.key === 'ArrowDown' ? 1 : -1))));
        } else if (event.key === 'Enter' && shown && matches[active]) {
            event.preventDefault();
            pick(matches[active].value);
        } else if (event.key === 'Escape' && shown) {
            // Only the list: the panel around it stays.
            event.nativeEvent.stopImmediatePropagation();
            event.stopPropagation();
            setOpen(false);
        }
    };

    return (
        <div ref={root} className="relative" onBlur={(event) => !root.current?.contains(event.relatedTarget as Node | null) && setOpen(false)}>
            <input
                {...input}
                ref={box}
                role="combobox"
                aria-expanded={shown}
                aria-controls={listId}
                aria-autocomplete="list"
                aria-activedescendant={shown && active >= 0 ? `${listId}-${active}` : undefined}
                autoComplete="off"
                value={value}
                onClick={() => setOpen(true)}
                onChange={(event) => {
                    onChange(event.target.value);
                    setOpen(true);
                    setActive(-1);
                }}
                onKeyDown={onKeyDown}
            />
            <ul
                ref={list}
                id={listId}
                role="listbox"
                data-open={shown}
                data-up={up || undefined}
                inert={!shown}
                style={{ maxHeight: room }}
                // The field keeps the focus (and the phone its keyboard) while a suggestion is tapped.
                onMouseDown={(event) => event.preventDefault()}
                className={`${DROPDOWN_LIST} inset-x-0 ${up ? 'bottom-full mb-2 origin-bottom' : 'top-full mt-2 origin-top'}`}
            >
                {matches.map((item, index) => (
                    <li
                        key={item.value}
                        id={`${listId}-${index}`}
                        role="option"
                        aria-selected={item.value === value}
                        data-active={index === active || undefined}
                        onPointerEnter={() => setActive(index)}
                        onClick={() => pick(item.value)}
                        className={`rounded-inner flex min-h-11 cursor-pointer items-center justify-between gap-4 px-3 text-[0.95rem] ${index === active ? 'bg-tint' : ''} ${item.value === value ? 'font-semibold' : ''}`}
                    >
                        {item.value}
                        {item.value === value && <Check className="size-4 shrink-0 text-accent" strokeWidth={2.5} aria-hidden="true" />}
                    </li>
                ))}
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
    toolbar,
}: {
    open: boolean;
    onClose: () => void;
    title: string;
    children: ReactNode;
    footer?: ReactNode;
    placement?: 'side' | 'top' | 'left' | 'right';
    initialFocus?: RefObject<HTMLElement | null>;
    hideTitle?: boolean;
    /** Stays under the title while the contents scroll (a search field). */
    toolbar?: ReactNode;
}) {
    const t = useT();
    const panel = useRef<HTMLDivElement>(null);
    const [mounted, setMounted] = useState(open);
    // The latest handler without re-running the focus effect on every render (which would steal focus from inputs).
    const closeRef = useRef(onClose);
    closeRef.current = onClose;
    const dragHandle = useSheetDrag(panel, () => closeRef.current(), placement === 'side');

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
                        ? 'inset-x-0 top-0 max-h-[92dvh] rounded-b-(--sheet-radius)'
                        : placement === 'left'
                          ? 'inset-y-0 left-0 w-[min(88vw,24rem)] rounded-r-(--sheet-radius)'
                          : placement === 'right'
                            ? 'inset-y-0 right-0 w-[min(88vw,24rem)] rounded-l-(--sheet-radius)'
                            : 'inset-x-0 bottom-0 max-h-[92dvh] rounded-t-(--sheet-radius) md:inset-y-0 md:right-0 md:left-auto md:max-h-none md:w-[28rem] md:rounded-none'
                }`}
            >
                {!hideTitle && (
                    <div className={`relative shrink-0 border-b border-line ${placement === 'side' ? 'max-md:cursor-grab max-md:touch-none' : ''}`} {...dragHandle}>
                        {placement === 'side' && <span className="absolute top-1.5 left-1/2 h-1 w-9 -translate-x-1/2 rounded-full bg-ink/15 md:hidden" aria-hidden="true" />}
                        {/* From the top, the title lines up with the page's own edges. */}
                        <div className={`flex items-center justify-between gap-4 px-5 py-3.5 ${placement === 'top' ? 'mx-auto max-w-7xl lg:px-8' : ''}`}>
                            <h2 className="min-w-0 truncate text-lg font-semibold">{title}</h2>
                            <button type="button" onClick={onClose} className="press focus-ring -mr-2 flex size-10 shrink-0 items-center justify-center rounded-full hover:bg-tint" aria-label={t('Close')}>
                                <X className="size-5" />
                            </button>
                        </div>
                    </div>
                )}
                {toolbar && (open || mounted) && <div className="shrink-0 border-b border-line px-5 py-3">{toolbar}</div>}
                {/* Drawn as soon as it opens (so focus can land inside), and kept while it slides away. */}
                <div className="scroll-fade min-h-0 flex-1 overflow-y-auto overscroll-contain" data-sheet-body>{open || mounted ? children : null}</div>
                {footer && (open || mounted) && <div className="shrink-0 border-t border-line px-5 pt-4 pb-[max(1rem,env(safe-area-inset-bottom))]">{footer}</div>}
            </div>
        </div>
    );
}

/**
 * On phones, a bottom sheet is pulled down by its title to close: it follows the finger, resists being pulled up, and
 * a quick flick is enough. Anything less and it springs back.
 */
function useSheetDrag(panel: RefObject<HTMLElement | null>, close: () => void, enabled: boolean) {
    const drag = useRef<{ id: number; y: number; at: number; lastY: number; speed: number; moved: number } | null>(null);

    if (!enabled) {
        return {};
    }

    const end = (event: ReactPointerEvent<HTMLElement>) => {
        const current = drag.current;
        const element = panel.current;

        if (!current || !element || event.pointerId !== current.id) {
            return;
        }

        drag.current = null;
        // Held still before letting go is not a flick.
        const speed = event.timeStamp - current.at > 80 ? 0 : current.speed;
        // The sheet's own transition takes over from where the finger left it.
        element.style.transition = '';

        if (event.type === 'pointerup' && (speed > 0.5 || (current.moved > element.offsetHeight * 0.3 && speed > -0.2))) {
            // Straight on down: closing goes through the history, a moment later.
            element.style.transform = 'translateY(100%)';
            window.setTimeout(() => (element.style.transform = ''), 380);
            close();
        } else {
            element.style.transform = '';
        }
    };

    return {
        onPointerDown: (event: ReactPointerEvent<HTMLElement>) => {
            if (drag.current || event.pointerType === 'mouse' || window.innerWidth >= 768 || (event.target as HTMLElement).closest('button')) {
                return;
            }

            event.currentTarget.setPointerCapture(event.pointerId);
            drag.current = { id: event.pointerId, y: event.clientY, at: event.timeStamp, lastY: event.clientY, speed: 0, moved: 0 };
        },
        onPointerMove: (event: ReactPointerEvent<HTMLElement>) => {
            const current = drag.current;

            if (!current || !panel.current || event.pointerId !== current.id) {
                return;
            }

            const moved = event.clientY - current.y;
            current.speed = (event.clientY - current.lastY) / Math.max(1, event.timeStamp - current.at);
            current.lastY = event.clientY;
            current.at = event.timeStamp;
            current.moved = moved;
            panel.current.style.transition = 'none';
            panel.current.style.transform = `translateY(${moved > 0 ? moved : moved * 0.12}px)`;
        },
        onPointerUp: end,
        onPointerCancel: end,
    };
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
            className="toast fixed left-1/2 z-[60] flex w-[min(92vw,26rem)] -translate-x-1/2 items-center justify-between gap-3 rounded-panel bg-ink py-2 pr-2 pl-5 text-sm font-medium text-bg shadow-2xl"
        >
            <span className="min-w-0 py-1.5 text-pretty">{last?.message}</span>
            {last?.action ? (
                <button
                    type="button"
                    onClick={() => {
                        last.action?.run();
                        toast.set(null);
                    }}
                    className="press focus-ring rounded-inner shrink-0 bg-bg/15 px-3.5 py-2 font-semibold"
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
