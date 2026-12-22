import { Crop, ImagePlus, LayoutGrid, Package, Search, Trash2 } from "lucide-react";
import {
    useEffect,
    useMemo,
    useRef,
    useState,
    type ButtonHTMLAttributes,
    type PointerEvent as ReactPointerEvent,
    type ReactNode,
} from "react";
import { Button } from "@/Components/ui/Button";
import { Select } from "@/Components/ui/Select";
import { Sheet } from "@/Components/ui/Sheet";
import { cn } from "@/lib/cn";
import { useT } from "@/lib/i18n";
import { xsrfToken } from "@/lib/realtime";
import { HERO_SLOTS } from "@/storefront/heroSlots";
import type { HeroStyle } from "@/storefront/themes";

/** A hero photo as the editor holds it: the made photo, its address, and the product it leads to. */
export interface EditorHeroPhoto {
    id: string;
    product: number | null;
    image: string;
}

export interface HeroProduct {
    id: number;
    name: string;
    imageUrl: string | null;
    thumbUrl: string | null;
}

/** The part of a photo the owner framed, as fractions of the whole photo. */
interface CropRect {
    x: number;
    y: number;
    width: number;
    height: number;
}

/** What a photo is being framed from: a file just chosen, or a product's photo. */
type Source = { src: string; file: File | null; product: number | null };

/** Where the framing leads: a new photo in the next free place, or a new framing of the photo at an index. */
type Job = Source & { index: number };

/**
 * The Photos step: the photos at the top of the home page, one place per photo of the chosen hero. The owner fills a
 * place with a photo of their own or a product's photo, framed to that place's shape; the places left empty take
 * product photos by themselves.
 */
export function HeroPhotoControls({
    hero,
    photos,
    products,
    onChange,
    onGoToLayout,
}: {
    hero: HeroStyle;
    photos: EditorHeroPhoto[];
    products: HeroProduct[];
    onChange: (photos: EditorHeroPhoto[]) => void;
    onGoToLayout: () => void;
}) {
    const t = useT();
    const slots = HERO_SLOTS[hero] ?? [];
    const [job, setJob] = useState<Job | null>(null);
    const [picking, setPicking] = useState<number | null>(null);
    const [error, setError] = useState<string | null>(null);
    const fileInput = useRef<HTMLInputElement>(null);
    const fileFor = useRef(0);
    // Where each photo made in this visit came from, so it can be framed again.
    const sources = useRef(new Map<string, Source>());
    const productById = useMemo(
        () => new Map(products.map((product) => [product.id, product])),
        [products],
    );

    if (slots.length === 0) {
        return (
            <div className="flex flex-col items-start gap-3 rounded-xl bg-surface-2 px-4 py-4">
                <p className="text-callout text-pretty text-fg-2">
                    {t(
                        "The top you picked is made of type alone, with no photos. Pick a photo layout to use your own photos.",
                    )}
                </p>
                <Button
                    variant="secondary"
                    icon={<LayoutGrid className="size-4" />}
                    onClick={onGoToLayout}
                >
                    {t("Go to Layout")}
                </Button>
            </div>
        );
    }

    const shown = photos.slice(0, slots.length);

    const chooseFile = (index: number) => {
        fileFor.current = index;
        fileInput.current?.click();
    };

    const sourceOf = (photo: EditorHeroPhoto): Source | null => {
        const known = sources.current.get(photo.id);

        if (known) {
            return known;
        }

        const product = photo.product !== null ? productById.get(photo.product) : undefined;

        return product?.imageUrl ? { src: product.imageUrl, file: null, product: product.id } : null;
    };

    const save = async (crop: CropRect) => {
        if (!job) {
            return;
        }

        const body = new FormData();

        if (job.file) {
            body.append("photo", job.file);
        } else if (job.product !== null) {
            body.append("product", String(job.product));
        }

        (Object.keys(crop) as (keyof CropRect)[]).forEach((key) =>
            body.append(`crop[${key}]`, crop[key].toFixed(5)),
        );

        const response = await fetch(route("website.hero.store"), {
            method: "POST",
            credentials: "same-origin",
            headers: {
                Accept: "application/json",
                "X-Requested-With": "XMLHttpRequest",
                "X-XSRF-TOKEN": xsrfToken(),
            },
            body,
        });
        const data = await response.json().catch(() => ({}));

        if (!response.ok) {
            throw new Error(
                data.message ?? t("The photo was not saved. Try again."),
            );
        }

        const previous = photos[job.index];
        const made: EditorHeroPhoto = {
            id: data.id,
            image: data.image,
            // A new framing keeps the product the photo led to; a product's photo leads to that product.
            product: job.product ?? previous?.product ?? null,
        };
        sources.current.set(made.id, { src: job.src, file: job.file, product: job.product });

        const list = [...shown];
        list[job.index] = made;
        onChange(list);
        setJob(null);
    };

    return (
        <div className="flex flex-col gap-4">
            <input
                ref={fileInput}
                type="file"
                accept="image/jpeg,image/png,image/webp"
                className="hidden"
                onChange={(event) => {
                    const file = event.target.files?.[0];
                    event.target.value = "";

                    if (!file) {
                        return;
                    }

                    if (file.size > 15 * 1024 * 1024) {
                        setError(t("The photo is larger than 15 MB."));

                        return;
                    }

                    setError(null);
                    setJob({
                        src: URL.createObjectURL(file),
                        file,
                        product: null,
                        index: fileFor.current,
                    });
                }}
            />

            <ol className="flex flex-col gap-3">
                {slots.map((slot, index) => {
                    const photo = shown[index];
                    const source = photo ? sourceOf(photo) : null;
                    const fillable = index <= shown.length;

                    return (
                        <li
                            key={`${hero}-${index}`}
                            className="flex gap-3.5 rounded-xl bg-surface-2 p-3"
                        >
                            <div
                                className="relative w-20 shrink-0 self-start overflow-hidden rounded-lg bg-surface-3"
                                style={{ aspectRatio: slot.ratio }}
                            >
                                {photo ? (
                                    <img
                                        src={photo.image}
                                        alt=""
                                        className="size-full object-cover"
                                    />
                                ) : (
                                    <span className="absolute inset-0 flex items-center justify-center p-2 text-center text-caption text-fg-3">
                                        {t("Auto")}
                                    </span>
                                )}
                            </div>

                            <div className="flex min-w-0 flex-1 flex-col gap-2">
                                <div>
                                    <p className="text-callout font-semibold">
                                        {t(slot.label)}
                                    </p>
                                    <p className="text-footnote text-pretty text-fg-3">
                                        {photo
                                            ? t("Your photo, framed for this place.")
                                            : t("Empty places show your best-selling product photos.")}
                                    </p>
                                </div>

                                {photo && (
                                    <Select
                                        label={t("Leads to")}
                                        value={photo.product ?? ""}
                                        onChange={(event) => {
                                            const list = [...shown];
                                            list[index] = {
                                                ...photo,
                                                product: event.target.value === "" ? null : Number(event.target.value),
                                            };
                                            onChange(list);
                                        }}
                                    >
                                        <option value="">{t("All products")}</option>
                                        {products.map((product) => (
                                            <option key={product.id} value={product.id}>
                                                {product.name}
                                            </option>
                                        ))}
                                    </Select>
                                )}

                                {fillable && (
                                    <div className="flex flex-wrap gap-1.5">
                                        <SmallAction
                                            icon={<ImagePlus className="size-4" />}
                                            onClick={() => chooseFile(index)}
                                        >
                                            {photo ? t("New photo") : t("Upload")}
                                        </SmallAction>
                                        <SmallAction
                                            icon={<Package className="size-4" />}
                                            onClick={() => setPicking(index)}
                                            disabled={products.length === 0}
                                        >
                                            {t("Product photo")}
                                        </SmallAction>
                                        {photo && source && (
                                            <SmallAction
                                                icon={<Crop className="size-4" />}
                                                onClick={() => setJob({ ...source, index })}
                                            >
                                                {t("Crop")}
                                            </SmallAction>
                                        )}
                                        {photo && (
                                            <SmallAction
                                                icon={<Trash2 className="size-4" />}
                                                onClick={() => onChange(shown.filter((_, at) => at !== index))}
                                                aria-label={t("Remove")}
                                            >
                                                {t("Remove")}
                                            </SmallAction>
                                        )}
                                    </div>
                                )}
                                {!fillable && (
                                    <p className="text-footnote text-fg-3">
                                        {t("Fill the place above first.")}
                                    </p>
                                )}
                            </div>
                        </li>
                    );
                })}
            </ol>

            {error && (
                <p className="rounded-xl bg-danger-soft px-4 py-3 text-footnote text-danger">
                    {error}
                </p>
            )}

            <p className="text-footnote text-pretty text-fg-3">
                {t(
                    "Photos are framed to the shape of their place. If you change the layout later, crop them again for the best fit.",
                )}
            </p>

            <ProductPicker
                open={picking !== null}
                products={products}
                onClose={() => setPicking(null)}
                onPick={(product) => {
                    if (picking === null || !product.imageUrl) {
                        return;
                    }

                    setJob({ src: product.imageUrl, file: null, product: product.id, index: picking });
                    setPicking(null);
                }}
            />

            <Sheet
                open={job !== null}
                onOpenChange={(open) => !open && setJob(null)}
                title={t("Frame the photo")}
                description={t("Drag to move it, pinch or use the slider to zoom.")}
            >
                {job && (
                    <PhotoCropper
                        key={`${job.src}-${job.index}`}
                        src={job.src}
                        ratio={slots[Math.min(job.index, slots.length - 1)].ratio}
                        onCancel={() => setJob(null)}
                        onDone={save}
                    />
                )}
            </Sheet>
        </div>
    );
}

function SmallAction({
    icon,
    children,
    className,
    ...props
}: ButtonHTMLAttributes<HTMLButtonElement> & { icon: ReactNode }) {
    return (
        <button
            type="button"
            className={cn(
                "pressable flex h-9 items-center gap-1.5 rounded-lg bg-surface px-2.5 text-footnote font-semibold text-fg-2 hover:text-fg disabled:opacity-50",
                className,
            )}
            {...props}
        >
            {icon}
            {children}
        </button>
    );
}

/** Products with a photo, searchable, as a grid of their photos. */
function ProductPicker({
    open,
    products,
    onClose,
    onPick,
}: {
    open: boolean;
    products: HeroProduct[];
    onClose: () => void;
    onPick: (product: HeroProduct) => void;
}) {
    const t = useT();
    const [query, setQuery] = useState("");
    const found = useMemo(() => {
        const needle = query.trim().toLocaleLowerCase();

        return needle === ""
            ? products
            : products.filter((product) => product.name.toLocaleLowerCase().includes(needle));
    }, [products, query]);

    return (
        <Sheet open={open} onOpenChange={(next) => !next && onClose()} title={t("Choose a product photo")}>
            <div className="flex flex-col gap-4">
                <label className="flex h-11 items-center gap-2 rounded-lg bg-surface-2 px-3.5 focus-within:shadow-[0_0_0_4px_var(--accent-soft)]">
                    <Search className="size-4 shrink-0 text-fg-3" />
                    <input
                        value={query}
                        onChange={(event) => setQuery(event.target.value)}
                        placeholder={t("Search products")}
                        className="h-full min-w-0 flex-1 bg-transparent text-body outline-none placeholder:text-fg-3"
                    />
                </label>
                <div className="grid max-h-[55dvh] grid-cols-3 gap-2.5 overflow-y-auto sm:grid-cols-4">
                    {found.map((product) => (
                        <button
                            key={product.id}
                            type="button"
                            onClick={() => onPick(product)}
                            className="pressable group flex min-w-0 flex-col gap-1.5 text-left"
                        >
                            <span className="block aspect-square w-full overflow-hidden rounded-lg bg-surface-2">
                                {product.thumbUrl && (
                                    <img
                                        src={product.thumbUrl}
                                        alt=""
                                        loading="lazy"
                                        className="size-full object-cover transition-transform duration-200 group-hover:scale-[1.03]"
                                    />
                                )}
                            </span>
                            <span className="line-clamp-2 text-caption text-fg-2">{product.name}</span>
                        </button>
                    ))}
                    {found.length === 0 && (
                        <p className="col-span-full py-6 text-center text-footnote text-fg-3">
                            {t("No products found")}
                        </p>
                    )}
                </div>
            </div>
        </Sheet>
    );
}

/**
 * Framing a photo to a shape: the frame stays still and the photo moves under it (drag, pinch, wheel or the slider).
 * The photo always covers the frame, so the result never has empty edges.
 */
function PhotoCropper({
    src,
    ratio,
    onCancel,
    onDone,
}: {
    src: string;
    ratio: number;
    onCancel: () => void;
    onDone: (crop: CropRect) => Promise<void>;
}) {
    const t = useT();
    const frame = useRef<HTMLDivElement>(null);
    const [box, setBox] = useState({ width: 0, height: 0 });
    const [natural, setNatural] = useState<{ width: number; height: number } | null>(null);
    const [zoom, setZoom] = useState(1);
    const [center, setCenter] = useState({ x: 0.5, y: 0.5 });
    const [dragging, setDragging] = useState(false);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const pointers = useRef(new Map<number, { x: number; y: number }>());
    const pinch = useRef<{ distance: number; zoom: number } | null>(null);

    useEffect(() => {
        if (!frame.current) {
            return;
        }

        const observer = new ResizeObserver(([entry]) =>
            setBox({ width: entry.contentRect.width, height: entry.contentRect.height }),
        );
        observer.observe(frame.current);

        return () => observer.disconnect();
    }, []);

    // The photo's drawn size, and how much of it the frame shows.
    const scale = natural && box.width > 0 ? Math.max(box.width / natural.width, box.height / natural.height) * zoom : 0;
    const drawn = natural ? { width: natural.width * scale, height: natural.height * scale } : { width: 0, height: 0 };
    const visible = {
        width: drawn.width > 0 ? Math.min(1, box.width / drawn.width) : 1,
        height: drawn.height > 0 ? Math.min(1, box.height / drawn.height) : 1,
    };
    const clamp = (point: { x: number; y: number }) => ({
        x: Math.min(1 - visible.width / 2, Math.max(visible.width / 2, point.x)),
        y: Math.min(1 - visible.height / 2, Math.max(visible.height / 2, point.y)),
    });
    const at = clamp(center);
    const left = box.width / 2 - at.x * drawn.width;
    const top = box.height / 2 - at.y * drawn.height;

    const setZoomClamped = (value: number) => setZoom(Math.min(4, Math.max(1, value)));

    const onPointerDown = (event: ReactPointerEvent<HTMLDivElement>) => {
        event.currentTarget.setPointerCapture(event.pointerId);
        pointers.current.set(event.pointerId, { x: event.clientX, y: event.clientY });
        setDragging(true);

        if (pointers.current.size === 2) {
            const [a, b] = [...pointers.current.values()];
            pinch.current = { distance: Math.hypot(a.x - b.x, a.y - b.y), zoom };
        }
    };

    const onPointerMove = (event: ReactPointerEvent<HTMLDivElement>) => {
        const last = pointers.current.get(event.pointerId);

        if (!last || drawn.width === 0) {
            return;
        }

        pointers.current.set(event.pointerId, { x: event.clientX, y: event.clientY });

        if (pointers.current.size === 2 && pinch.current) {
            const [a, b] = [...pointers.current.values()];
            setZoomClamped((pinch.current.zoom * Math.hypot(a.x - b.x, a.y - b.y)) / pinch.current.distance);

            return;
        }

        // The photo follows the finger 1:1.
        setCenter(
            clamp({
                x: at.x - (event.clientX - last.x) / drawn.width,
                y: at.y - (event.clientY - last.y) / drawn.height,
            }),
        );
    };

    const onPointerUp = (event: ReactPointerEvent<HTMLDivElement>) => {
        pointers.current.delete(event.pointerId);
        pinch.current = null;
        setDragging(pointers.current.size > 0);
    };

    const done = async () => {
        setBusy(true);
        setError(null);

        try {
            await onDone({
                x: at.x - visible.width / 2,
                y: at.y - visible.height / 2,
                width: visible.width,
                height: visible.height,
            });
        } catch (exception) {
            setError(exception instanceof Error ? exception.message : String(exception));
            setBusy(false);
        }
    };

    return (
        <div className="flex flex-col gap-4">
            <div
                ref={frame}
                className="relative mx-auto touch-none overflow-hidden rounded-xl bg-surface-3 select-none"
                style={{ aspectRatio: ratio, width: `min(100%, calc(52dvh * ${ratio}))`, cursor: dragging ? "grabbing" : "grab" }}
                onPointerDown={onPointerDown}
                onPointerMove={onPointerMove}
                onPointerUp={onPointerUp}
                onPointerCancel={onPointerUp}
                onWheel={(event) => setZoomClamped(zoom * (event.deltaY < 0 ? 1.06 : 1 / 1.06))}
            >
                <img
                    src={src}
                    alt=""
                    draggable={false}
                    onLoad={(event) =>
                        setNatural({ width: event.currentTarget.naturalWidth, height: event.currentTarget.naturalHeight })
                    }
                    className={cn("absolute top-0 left-0 max-w-none", natural ? "opacity-100" : "opacity-0")}
                    style={{
                        width: drawn.width,
                        height: drawn.height,
                        transform: `translate(${left}px, ${top}px)`,
                    }}
                />
                {/* Thirds, while moving: help placing the subject. */}
                <div
                    className={cn(
                        "pointer-events-none absolute inset-0 transition-opacity duration-150",
                        dragging ? "opacity-100" : "opacity-0",
                    )}
                    aria-hidden="true"
                >
                    <span className="absolute inset-y-0 left-1/3 w-px bg-white/60" />
                    <span className="absolute inset-y-0 left-2/3 w-px bg-white/60" />
                    <span className="absolute inset-x-0 top-1/3 h-px bg-white/60" />
                    <span className="absolute inset-x-0 top-2/3 h-px bg-white/60" />
                </div>
            </div>

            <label className="flex items-center gap-3 px-1">
                <span className="text-footnote text-fg-2">{t("Zoom")}</span>
                <input
                    type="range"
                    min={1}
                    max={4}
                    step={0.01}
                    value={zoom}
                    onChange={(event) => setZoomClamped(Number(event.target.value))}
                    className="min-w-0 flex-1 accent-(--accent)"
                />
            </label>

            {error && <p className="rounded-xl bg-danger-soft px-4 py-3 text-footnote text-danger">{error}</p>}

            <div className="flex gap-2">
                <Button variant="ghost" onClick={onCancel} className="flex-1">
                    {t("Cancel")}
                </Button>
                <Button onClick={done} loading={busy} disabled={!natural} className="flex-1">
                    {t("Use this photo")}
                </Button>
            </div>
        </div>
    );
}
