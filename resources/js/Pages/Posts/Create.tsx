import { Link, useForm, useHttp } from "@inertiajs/react";
import { CalendarClock, Check, CircleAlert, ImagePlus, Images, Send, Sparkles, X, Zap } from "lucide-react";
import { useEffect, useMemo, useRef, useState, type FormEvent, type ReactNode } from "react";
import { ChannelLabel } from "@/Components/inbox/shared";
import { ProductMenu } from "@/Components/posts/ProductMenu";
import { Page } from "@/Components/Page";
import { PageHeader } from "@/Components/PageHeader";
import { Button } from "@/Components/ui/Button";
import { cn } from "@/lib/cn";
import { useLocale, useT } from "@/lib/i18n";

interface Account {
    id: number;
    provider: "instagram" | "facebook";
    name: string;
    isDemo: boolean;
    active: boolean;
    /** From the login's permissions; null when Meta could not say. */
    canPublish: boolean | null;
}

interface ProductOption {
    id: number;
    name: string;
    imageUrl: string | null;
}

interface Props {
    accounts: Account[];
    products: ProductOption[];
    /** Opened from a product's page: the first photo starts labelled with it. */
    productId: number | null;
    limits: { photos: number; caption: number };
}

type FormData = {
    caption: string;
    photos: File[];
    /** The products labelled on each photo, in the photos' order. */
    photo_products: number[][];
    accounts: number[];
    when: "now" | "later";
    scheduled_at: string;
};

/** "2026-12-01T10:00" an hour from now, for the time picker. */
function inAnHour(): string {
    const date = new Date(Date.now() + 60 * 60 * 1000);
    date.setMinutes(0, 0, 0);
    const pad = (value: number) => String(value).padStart(2, "0");

    return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}T${pad(date.getHours())}:00`;
}

export default function PostCreate({ accounts, products, productId, limits }: Props) {
    const t = useT();
    const usable = accounts.filter((account) => account.active && account.canPublish !== false);
    const form = useForm<FormData>({
        caption: "",
        photos: [],
        photo_products: [],
        accounts: usable.map((account) => account.id),
        when: "now",
        scheduled_at: inAnHour(),
    });

    const uploads = useMemo(() => form.data.photos.map((file) => URL.createObjectURL(file)), [form.data.photos]);
    const photoCount = form.data.photos.length;
    // What the post shows, the first photo's first. Before any photo, the product the page was opened for.
    const labelled = [...new Set(form.data.photo_products.flat())];
    const shownProducts = photoCount === 0 && productId !== null ? [productId] : labelled;

    const addPhotos = (files: File[]) =>
        form.setData((data) => {
            const photos = [...data.photos, ...files].slice(0, limits.photos);
            const labels = photos.map((_, index) => data.photo_products[index] ?? []);

            if (data.photos.length === 0 && productId !== null && labels.length > 0) {
                labels[0] = [productId];
            }

            return { ...data, photos, photo_products: labels };
        });

    const removePhoto = (position: number) =>
        form.setData((data) => ({
            ...data,
            photos: data.photos.filter((_, index) => index !== position),
            photo_products: data.photo_products.filter((_, index) => index !== position),
        }));

    const labelPhoto = (position: number, ids: number[]) =>
        form.setData((data) => ({
            ...data,
            photo_products: data.photos.map((_, index) => (index === position ? ids : (data.photo_products[index] ?? []))),
        }));

    useEffect(() => () => uploads.forEach((url) => URL.revokeObjectURL(url)), [uploads]);

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post(route("posts.store"), { forceFormData: true });
    };

    const photoErrors = Object.entries(form.errors)
        .filter(([key]) => key === "photos" || key.startsWith("photos."))
        .map(([, message]) => message);

    return (
        <Page>
            <PageHeader title={t("New post")} back={{ href: route("posts.index"), label: t("Posts") }} subtitle={t("Publish on your Instagram and Facebook from here, now or at a time you pick.")} />

            <form onSubmit={submit} noValidate className="flex flex-col gap-6 lg:grid lg:grid-cols-[minmax(0,1fr)_24rem] lg:items-start lg:gap-8">
                <div className="flex flex-col gap-6">
                    <Card title={t("Photos")} aside={<span className="text-footnote text-fg-3 tabular-nums">{t(":count of :max", { count: photoCount, max: limits.photos })}</span>}>
                        <PhotoGrid uploads={uploads} canAdd={photoCount < limits.photos} onAdd={addPhotos} onRemove={removePhoto}>
                            {(index) => <ProductMenu products={products} chosen={form.data.photo_products[index] ?? []} onCommit={(ids) => labelPhoto(index, ids)} />}
                        </PhotoGrid>
                        {photoCount > 0 && <p className="text-footnote text-pretty text-fg-2">{t("Label each photo with the products on it: buyers who ask about the post are told their prices and stock.")}</p>}
                        <p className="text-footnote text-fg-3">{t("JPG, PNG or WebP. Photos that are too tall or too wide are cropped from the middle to fit Instagram (4:5 to 1.91:1).")}</p>
                        {photoErrors.length > 0 && <p className="text-footnote text-danger">{photoErrors[0]}</p>}
                    </Card>

                    <CaptionCard form={form} productIds={shownProducts} maxLength={limits.caption} />
                </div>

                <div className="flex flex-col gap-6 lg:sticky lg:top-6">
                    <Card title={t("Where")}>
                        {accounts.length === 0 ? (
                            <p className="text-callout text-fg-2">
                                {t("Connect your Instagram or Facebook first.")}{" "}
                                <Link href={route("settings.channels")} className="font-semibold text-accent hover:underline">
                                    {t("Connected accounts")}
                                </Link>
                            </p>
                        ) : (
                            <ul className="flex flex-col gap-2">
                                {accounts.map((account) => (
                                    <AccountRow
                                        key={account.id}
                                        account={account}
                                        checked={form.data.accounts.includes(account.id)}
                                        onToggle={(checked) =>
                                            form.setData("accounts", checked ? [...form.data.accounts, account.id] : form.data.accounts.filter((id) => id !== account.id))
                                        }
                                    />
                                ))}
                            </ul>
                        )}
                        {form.errors.accounts && <p className="text-footnote text-danger">{form.errors.accounts}</p>}
                    </Card>

                    <Card title={t("When")}>
                        <div role="radiogroup" aria-label={t("When")} className="grid grid-cols-2 gap-2">
                            <Choice selected={form.data.when === "now"} onSelect={() => form.setData("when", "now")} icon={<Zap />} label={t("Now")} />
                            <Choice selected={form.data.when === "later"} onSelect={() => form.setData("when", "later")} icon={<CalendarClock />} label={t("Later")} />
                        </div>
                        {form.data.when === "later" && (
                            <label className="flex flex-col gap-1.5">
                                <span className="px-1 text-footnote font-medium text-fg-2">{t("Date and time (Tbilisi)")}</span>
                                <input
                                    type="datetime-local"
                                    value={form.data.scheduled_at}
                                    onChange={(event) => form.setData("scheduled_at", event.target.value)}
                                    className="h-12 rounded-lg border border-transparent bg-surface-2 px-4 text-body text-fg outline-none focus:border-accent focus:shadow-[0_0_0_4px_var(--accent-soft)]"
                                />
                            </label>
                        )}
                        {form.errors.scheduled_at && <p className="text-footnote text-danger">{form.errors.scheduled_at}</p>}
                    </Card>

                    <Preview photo={uploads[0] ?? null} count={photoCount} caption={form.data.caption} />

                    <Button type="submit" loading={form.processing} disabled={form.data.accounts.length === 0} icon={form.data.when === "now" ? <Send className="size-4.5" /> : <CalendarClock className="size-4.5" />}>
                        {form.data.when === "now" ? t("Publish now") : t("Schedule")}
                    </Button>
                </div>
            </form>
        </Page>
    );
}

function Card({ title, aside, children }: { title: string; aside?: ReactNode; children: ReactNode }) {
    return (
        <section className="flex flex-col gap-4 rounded-xl bg-surface p-5 shadow-card sm:p-6">
            <div className="flex items-baseline justify-between gap-3">
                <h2 className="text-headline text-fg">{title}</h2>
                {aside}
            </div>
            {children}
        </section>
    );
}

function Choice({ selected, onSelect, icon, label }: { selected: boolean; onSelect: () => void; icon: ReactNode; label: string }) {
    return (
        <button
            type="button"
            role="radio"
            aria-checked={selected}
            onClick={onSelect}
            className={cn(
                "pressable flex h-12 items-center justify-center gap-2 rounded-lg text-callout font-semibold ring-1 transition-colors duration-150 ring-inset [&_svg]:size-4.5",
                selected ? "bg-fg text-canvas ring-transparent" : "text-fg-2 ring-separator hover:bg-fg/4.5 hover:text-fg",
            )}
        >
            {icon}
            {label}
        </button>
    );
}

function PhotoGrid({
    uploads,
    canAdd,
    onAdd,
    onRemove,
    children,
}: {
    uploads: string[];
    canAdd: boolean;
    onAdd: (files: File[]) => void;
    onRemove: (index: number) => void;
    /** What goes under each photo. */
    children: (index: number) => ReactNode;
}) {
    const t = useT();
    const input = useRef<HTMLInputElement>(null);

    return (
        <div className="grid grid-cols-2 items-start gap-2.5 sm:grid-cols-3">
            {uploads.map((src, index) => (
                <div key={src} className="flex min-w-0 flex-col gap-1.5">
                    <Thumb src={src} label={t("Photo :number", { number: index + 1 })} onRemove={() => onRemove(index)} first={index === 0} />
                    {children(index)}
                </div>
            ))}
            {canAdd && (
                <button
                    type="button"
                    onClick={() => input.current?.click()}
                    className="pressable flex aspect-[4/5] flex-col items-center justify-center gap-1.5 rounded-xl border-2 border-dashed border-separator text-footnote font-semibold text-fg-2 hover:border-accent hover:text-accent"
                >
                    <ImagePlus className="size-6" aria-hidden="true" />
                    {t("Add photos")}
                </button>
            )}
            <input
                ref={input}
                type="file"
                accept="image/jpeg,image/png,image/webp"
                multiple
                className="sr-only"
                onChange={(event) => {
                    onAdd(Array.from(event.target.files ?? []));
                    event.target.value = "";
                }}
            />
        </div>
    );
}

function Thumb({ src, label, onRemove, first }: { src: string; label: string; onRemove: () => void; first: boolean }) {
    const t = useT();

    return (
        <div className="relative aspect-[4/5] overflow-hidden rounded-xl bg-surface-2">
            <img src={src} alt={label} className="size-full object-cover" />
            {first && <span className="absolute bottom-1.5 left-1.5 rounded-full bg-black/60 px-2 py-0.5 text-caption font-semibold text-white">{t("Cover")}</span>}
            <button
                type="button"
                onClick={onRemove}
                aria-label={t("Remove :name", { name: label })}
                className="absolute top-1.5 right-1.5 flex size-7 items-center justify-center rounded-full bg-black/60 text-white hover:bg-black/80"
            >
                <X className="size-4" aria-hidden="true" />
            </button>
        </div>
    );
}

/** The caption, written by hand or by the AI from the labelled products (prices, sizes in stock, delivery, how to order). */
function CaptionCard({ form, productIds, maxLength }: { form: ReturnType<typeof useForm<FormData>>; productIds: number[]; maxLength: number }) {
    const t = useT();
    const locale = useLocale();
    const [language, setLanguage] = useState<"ka" | "en" | "ru">(locale === "en" ? "en" : "ka");
    const [failed, setFailed] = useState(false);
    const writer = useHttp<Record<string, never>, { caption: string; byAi: boolean }>({});

    const write = async (nextLanguage = language) => {
        if (productIds.length === 0) {
            return;
        }

        setFailed(false);

        try {
            const result = await writer.post(route("posts.caption", { products: productIds.slice(0, 10), language: nextLanguage }));
            form.setData("caption", result.caption);
        } catch {
            setFailed(true);
        }
    };

    return (
        <Card title={t("Caption")} aside={<span className={cn("text-footnote tabular-nums", form.data.caption.length > maxLength ? "text-danger" : "text-fg-3")}>{form.data.caption.length} / {maxLength}</span>}>
            <div className="flex flex-wrap items-center gap-2">
                {(["ka", "en", "ru"] as const).map((code) => (
                    <button
                        key={code}
                        type="button"
                        aria-pressed={language === code}
                        onClick={() => setLanguage(code)}
                        className={cn(
                            "pressable h-9 rounded-full px-3.5 text-footnote font-semibold ring-1 transition-colors duration-150 ring-inset",
                            language === code ? "bg-fg text-canvas ring-transparent" : "text-fg-2 ring-separator hover:bg-fg/4.5 hover:text-fg",
                        )}
                    >
                        {{ ka: "ქართული", en: "English", ru: "Русский" }[code]}
                    </button>
                ))}
                <Button size="sm" variant="secondary" onClick={() => write()} loading={writer.processing} disabled={productIds.length === 0} icon={<Sparkles className="size-4 text-accent" />} className="ml-auto">
                    {form.data.caption === "" ? t("Write with AI") : t("Write again with AI")}
                </Button>
            </div>
            {productIds.length === 0 && <p className="-mt-1 text-footnote text-fg-3">{t("Label a photo with a product and the AI writes the caption from its price, sizes and delivery.")}</p>}
            <textarea
                value={form.data.caption}
                onChange={(event) => form.setData("caption", event.target.value)}
                rows={10}
                aria-label={t("Caption")}
                aria-busy={writer.processing}
                placeholder={t("What is it, the price, the sizes, and how to order…")}
                className={cn(
                    "w-full resize-y rounded-xl border border-transparent bg-surface-2 px-4 py-3 text-callout leading-relaxed text-fg outline-none transition-[border-color,box-shadow,opacity] duration-150 placeholder:text-fg-3 focus:border-accent focus:shadow-[0_0_0_4px_var(--accent-soft)]",
                    writer.processing && "opacity-50",
                    form.errors.caption && "border-danger",
                )}
            />
            {failed && <p className="text-footnote text-danger">{t("Could not write a caption. Try again in a moment.")}</p>}
            {form.errors.caption && <p className="text-footnote text-danger">{form.errors.caption}</p>}
        </Card>
    );
}

function AccountRow({ account, checked, onToggle }: { account: Account; checked: boolean; onToggle: (checked: boolean) => void }) {
    const t = useT();
    const blocked = !account.active || account.canPublish === false;

    return (
        <li>
            <label className={cn("flex items-start gap-3 rounded-xl px-3.5 py-3 ring-1 ring-separator ring-inset", blocked ? "opacity-70" : "cursor-pointer hover:bg-surface-2/60")}>
                <input type="checkbox" checked={checked && !blocked} disabled={blocked} onChange={(event) => onToggle(event.target.checked)} className="mt-1 size-4.5 accent-[var(--accent)]" />
                <span className="flex min-w-0 flex-1 flex-col gap-0.5">
                    <span className="flex min-w-0 items-center gap-2">
                        <span className="truncate text-callout font-semibold text-fg">{account.name}</span>
                        <ChannelLabel channel={account.provider} compact />
                        {account.isDemo && <span className="rounded-full bg-surface-2 px-2 py-0.5 text-caption font-semibold text-fg-3">{t("Demo")}</span>}
                    </span>
                    {!account.active ? (
                        <span className="text-footnote text-danger">{t("Not connected right now. Connect it again on Connected accounts.")}</span>
                    ) : account.canPublish === false ? (
                        <span className="flex items-start gap-1.5 text-footnote text-warning">
                            <CircleAlert className="mt-0.5 size-3.5 shrink-0" aria-hidden="true" />
                            <span>
                                {account.provider === "facebook"
                                    ? t("Posting is not allowed yet. Add the “pages_manage_posts” permission in the Meta app, then connect the Page again.")
                                    : t("Posting is not allowed yet. Add the “instagram_content_publish” permission in the Meta app, then connect the account again.")}{" "}
                                <Link href={route("settings.channels")} className="font-semibold underline">
                                    {t("Connected accounts")}
                                </Link>
                            </span>
                        </span>
                    ) : (
                        <span className="text-footnote text-fg-3">
                            {account.canPublish === null ? t("Meta did not say whether posting is allowed; publishing will tell.") : t("Ready to post")}
                        </span>
                    )}
                </span>
            </label>
        </li>
    );
}

/** Roughly how it will look in the feed: the cover photo and the first lines of the caption. */
function Preview({ photo, count, caption }: { photo: string | null; count: number; caption: string }) {
    const t = useT();

    return (
        <section className="overflow-hidden rounded-xl bg-surface shadow-card" aria-label={t("Preview")}>
            <div className="relative aspect-[4/5] bg-surface-2">
                {photo ? (
                    <img src={photo} alt="" className="size-full object-cover" />
                ) : (
                    <div className="flex size-full flex-col items-center justify-center gap-2 text-fg-3">
                        <Images className="size-8" aria-hidden="true" />
                        <span className="text-footnote">{t("Your photo will show here")}</span>
                    </div>
                )}
                {count > 1 && <span className="absolute top-3 right-3 rounded-full bg-black/60 px-2.5 py-1 text-caption font-semibold text-white tabular-nums">1/{count}</span>}
            </div>
            <p className="line-clamp-4 px-4 py-3 text-footnote whitespace-pre-line text-fg-2">
                {caption.trim() !== "" ? caption : <span className="text-fg-3">{t("The caption will show here")}</span>}
            </p>
            <p className="flex items-center gap-1.5 border-t border-separator px-4 py-2.5 text-caption text-fg-3">
                <Check className="size-3.5" aria-hidden="true" />
                {t("Instagram shows the start of the caption; the rest under “more”.")}
            </p>
        </section>
    );
}
