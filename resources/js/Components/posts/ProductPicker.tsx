import * as DropdownMenu from "@radix-ui/react-dropdown-menu";
import { Check, ChevronDown, Search, Tag, X } from "lucide-react";
import { useState } from "react";
import { cn } from "@/lib/cn";
import { useT } from "@/lib/i18n";
import type { FeedAccount, FeedPost, FeedProduct } from "./AccountFeed";
import { send } from "./request";

/** The most products one post can show (the server's limit). */
const MAX_PRODUCTS = 10;

/**
 * Which products one photo of the post shows: buyers who answer the post, share it or send its link are told their
 * prices and stock. Found automatically (posted from here, named in the text, or its photo); the owner can pick
 * several.
 */
export function ProductPicker({
    post,
    account,
    products,
    onChange,
    modal = false,
    photo = 0,
}: {
    post: FeedPost;
    account: FeedAccount;
    products: FeedProduct[];
    onChange: (change: Pick<FeedPost, "productIds" | "productTags">) => void;
    /** Inside the post window the menu has to be modal, or the window blocks scrolling it. */
    modal?: boolean;
    /** Which photo, counted from 0. */
    photo?: number;
}) {
    const t = useT();
    const [draft, setDraft] = useState<number[] | null>(null);
    const [search, setSearch] = useState("");
    const [saving, setSaving] = useState(false);
    const [failed, setFailed] = useState(false);

    const saved = post.productTags
        .filter((tag) => tag.photo === photo)
        .map((tag) => tag.productId);
    const chosen = draft ?? saved;
    const picked = chosen.flatMap((id) => products.filter((p) => p.id === id));
    const query = search.trim().toLocaleLowerCase();
    const shown = query
        ? products.filter((p) => p.name.toLocaleLowerCase().includes(query))
        : products;

    /** The post with these products on this photo. */
    const withChosen = (ids: number[]) => {
        const productTags = [
            ...post.productTags.filter((tag) => tag.photo !== photo),
            ...ids.map((productId) => ({ productId, photo })),
        ].sort((a, b) => a.photo - b.photo);

        return {
            productTags,
            productIds: [...new Set(productTags.map((tag) => tag.productId))],
        };
    };

    const save = async (next: number[]) => {
        if (next.join() === saved.join()) {
            return;
        }

        const previous = {
            productIds: post.productIds,
            productTags: post.productTags,
        };
        onChange(withChosen(next));
        setSaving(true);
        setFailed(false);

        try {
            await send("PUT", route("posts.product"), {
                account: account.id,
                post: post.id,
                photo,
                products: next,
            });
        } catch {
            onChange(previous);
            setFailed(true);
        } finally {
            setSaving(false);
        }
    };

    const toggle = (id: number) =>
        setDraft(
            chosen.includes(id)
                ? chosen.filter((value) => value !== id)
                : [...chosen, id].slice(0, MAX_PRODUCTS),
        );

    return (
        <div className={cn("flex flex-col gap-1.5", saving && "opacity-60")}>
            <DropdownMenu.Root
                modal={modal}
                onOpenChange={(open) => {
                    if (open) {
                        setDraft(saved);
                        setSearch("");

                        return;
                    }

                    // Saved once, when the menu closes, so ticking several is one change.
                    const next = draft ?? saved;
                    setDraft(null);
                    void save(next);
                }}
            >
                <DropdownMenu.Trigger
                    disabled={saving}
                    title={t(
                        "Buyers who answer this post, share it or send its link are told these products' prices.",
                    )}
                    className="group flex min-h-9 w-full items-center gap-1.5 rounded-lg bg-fg/4.5 px-2.5 py-1.5 text-left text-caption font-semibold outline-none focus-visible:outline-2 focus-visible:outline-accent"
                >
                    <Tag
                        className={cn(
                            "size-3.5 shrink-0",
                            picked.length === 0 ? "text-fg-3" : "text-accent",
                        )}
                        aria-hidden="true"
                    />
                    <span
                        className={cn(
                            "min-w-0 flex-1 text-pretty",
                            picked.length === 0 ? "text-fg-3" : "text-fg",
                        )}
                    >
                        {picked.length === 0
                            ? t("Which product is this?")
                            : t("Products: :count", { count: picked.length })}
                    </span>
                    <ChevronDown
                        className="size-3.5 shrink-0 text-fg-3 transition-transform duration-200 group-data-[state=open]:rotate-180"
                        aria-hidden="true"
                    />
                </DropdownMenu.Trigger>

                <DropdownMenu.Portal>
                    <DropdownMenu.Content
                        align="start"
                        sideOffset={6}
                        collisionPadding={12}
                        className={cn(
                            "z-[60] flex max-h-[min(20rem,var(--radix-dropdown-menu-content-available-height))] w-max max-w-[calc(100vw-24px)] min-w-[max(14rem,var(--radix-dropdown-menu-trigger-width))] flex-col rounded-xl bg-surface outline-none",
                            "shadow-[0_0_0_1px_var(--line),0_12px_32px_-8px_rgb(0_0_0/0.28),0_4px_10px_-4px_rgb(0_0_0/0.12)]",
                            "origin-(--radix-dropdown-menu-content-transform-origin) transition-[opacity,transform] duration-150 ease-out",
                            "starting:scale-[0.97] starting:opacity-0 motion-reduce:starting:scale-100",
                        )}
                    >
                        {products.length > 7 && (
                            <div className="flex items-center gap-2 border-b border-separator px-3">
                                <Search
                                    className="size-4 shrink-0 text-fg-3"
                                    aria-hidden="true"
                                />
                                <input
                                    value={search}
                                    onChange={(event) =>
                                        setSearch(event.target.value)
                                    }
                                    // The menu would take the letters to jump between items.
                                    onKeyDown={(event) => {
                                        if (event.key !== "Escape") {
                                            event.stopPropagation();
                                        }
                                    }}
                                    placeholder={t("Search products")}
                                    aria-label={t("Search products")}
                                    className="min-h-11 w-full bg-transparent text-callout text-fg outline-none placeholder:text-fg-3"
                                />
                            </div>
                        )}
                        <div className="scroll-area min-h-0 overflow-y-auto overscroll-contain p-1.5">
                            {shown.map((product) => (
                                <DropdownMenu.CheckboxItem
                                    key={product.id}
                                    checked={chosen.includes(product.id)}
                                    onCheckedChange={() => toggle(product.id)}
                                    onSelect={(event) => event.preventDefault()}
                                    className="group/item flex min-h-10 max-w-80 cursor-pointer items-center gap-2.5 rounded-lg px-2.5 py-1.5 text-callout text-fg outline-none select-none data-highlighted:bg-fg/6 data-[state=checked]:font-semibold"
                                >
                                    <span className="flex size-4.5 shrink-0 items-center justify-center rounded ring-1 ring-fg/30 ring-inset group-data-[state=checked]/item:bg-accent group-data-[state=checked]/item:ring-accent">
                                        <DropdownMenu.ItemIndicator>
                                            <Check
                                                className="size-3.5 text-canvas"
                                                strokeWidth={3}
                                                aria-hidden="true"
                                            />
                                        </DropdownMenu.ItemIndicator>
                                    </span>
                                    <span className="min-w-0 flex-1 text-pretty">
                                        {product.name}
                                    </span>
                                </DropdownMenu.CheckboxItem>
                            ))}
                            {shown.length === 0 && (
                                <p className="px-2.5 py-3 text-footnote text-fg-3">
                                    {t("Nothing found")}
                                </p>
                            )}
                        </div>
                    </DropdownMenu.Content>
                </DropdownMenu.Portal>
            </DropdownMenu.Root>

            {picked.length > 0 && (
                <ul
                    aria-label={t("Products in this post")}
                    className="flex flex-wrap gap-1"
                >
                    {picked.map((product) => (
                        <li
                            key={product.id}
                            className="flex max-w-full items-center gap-1 rounded-md bg-accent-soft py-1 pr-1 pl-2 text-caption font-semibold text-fg"
                        >
                            <span className="min-w-0 text-pretty">
                                {product.name}
                            </span>
                            <button
                                type="button"
                                disabled={saving}
                                onClick={() =>
                                    void save(
                                        saved.filter((id) => id !== product.id),
                                    )
                                }
                                aria-label={t("Remove :name", {
                                    name: product.name,
                                })}
                                className="pressable flex size-5 shrink-0 items-center justify-center rounded text-fg-2 hover:bg-fg/10 hover:text-fg"
                            >
                                <X className="size-3" aria-hidden="true" />
                            </button>
                        </li>
                    ))}
                </ul>
            )}

            {failed && (
                <p role="alert" className="text-caption text-danger">
                    {t("Not saved. Try again.")}
                </p>
            )}
        </div>
    );
}
