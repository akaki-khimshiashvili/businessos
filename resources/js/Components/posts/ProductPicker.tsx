import { useState } from "react";
import { cn } from "@/lib/cn";
import { useT } from "@/lib/i18n";
import type { FeedAccount, FeedPost, FeedProduct } from "./AccountFeed";
import { ProductMenu } from "./ProductMenu";
import { send } from "./request";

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
    const [saving, setSaving] = useState(false);
    const [failed, setFailed] = useState(false);

    const saved = post.productTags
        .filter((tag) => tag.photo === photo)
        .map((tag) => tag.productId);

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

    return (
        <div className={cn("flex flex-col gap-1.5", saving && "opacity-60")}>
            <ProductMenu
                products={products}
                chosen={saved}
                onCommit={(next) => void save(next)}
                disabled={saving}
                modal={modal}
                title={t(
                    "Buyers who answer this post, share it or send its link are told these products' prices.",
                )}
            />

            {failed && (
                <p role="alert" className="text-caption text-danger">
                    {t("Not saved. Try again.")}
                </p>
            )}
        </div>
    );
}
