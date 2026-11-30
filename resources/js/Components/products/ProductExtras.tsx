import { Link, router } from "@inertiajs/react";
import { BellRing, ChevronRight, Download, Megaphone, Sparkles, X } from "lucide-react";
import type { ReactNode } from "react";
import { ChannelLabel, type ChatChannel } from "@/Components/inbox/shared";
import { LinkButton } from "@/Components/ui/Button";
import { cn } from "@/lib/cn";
import { useT } from "@/lib/i18n";

export interface WaitingBuyer {
    id: number;
    buyer: string;
    channel: ChatChannel | null;
    /** "M · black"; empty for a product without sizes or colors. */
    variant: string;
    askedAt: string;
    /** It came back in stock after they asked: write to them. */
    back: boolean;
    chatUrl: string;
}

function Card({ id, icon, title, description, children }: { id?: string; icon: ReactNode; title: string; description: string; children: ReactNode }) {
    return (
        <section id={id} className="flex scroll-mt-24 flex-col gap-4 rounded-3xl bg-surface p-5 shadow-card sm:p-6">
            <div className="flex items-start gap-3">
                <span className="flex size-10 shrink-0 items-center justify-center rounded-2xl bg-accent-soft text-accent [&_svg]:size-5" aria-hidden="true">
                    {icon}
                </span>
                <div className="min-w-0">
                    <h2 className="text-headline text-fg">{title}</h2>
                    <p className="mt-0.5 text-footnote text-pretty text-fg-2">{description}</p>
                </div>
            </div>
            {children}
        </section>
    );
}

/**
 * Buyers who asked for a sold-out size of this product. Once it is back, the team opens each chat and writes to them;
 * "Done" takes them off the list.
 */
export function WaitingBuyers({ waiting }: { waiting: WaitingBuyer[] }) {
    const t = useT();
    const back = waiting.filter((entry) => entry.back).length;

    return (
        <Card
            id="waiting"
            icon={<BellRing />}
            title={t("Waiting for this")}
            description={
                waiting.length === 0
                    ? t("When a buyer asks for a size that is sold out, they are listed here. When it is back in stock, you get a notification to write to them.")
                    : back > 0
                      ? t("It is back in stock: write to these buyers before they buy elsewhere.")
                      : t("These buyers asked while it was sold out. You get a notification when it is back in stock.")
            }
        >
            {waiting.length > 0 && (
                <ul className="flex flex-col divide-y divide-separator overflow-hidden rounded-2xl bg-surface-2/60">
                    {waiting.map((entry) => (
                        <li key={entry.id} className="flex items-center gap-2 pr-2">
                            <Link href={entry.chatUrl} className="flex min-w-0 flex-1 items-center gap-3 px-4 py-3 transition-colors duration-100 hover:bg-surface-2">
                                <span className="flex min-w-0 flex-1 flex-col gap-0.5">
                                    <span className="flex min-w-0 flex-wrap items-center gap-x-2">
                                        <span className="truncate text-callout font-semibold text-fg">{entry.buyer}</span>
                                        {entry.channel && <ChannelLabel channel={entry.channel} compact />}
                                    </span>
                                    <span className="text-footnote text-fg-3">
                                        {[entry.variant, t("asked :when", { when: entry.askedAt })].filter(Boolean).join("  ·  ")}
                                    </span>
                                </span>
                                <span
                                    className={cn(
                                        "shrink-0 rounded-full px-2.5 py-1 text-caption font-semibold",
                                        entry.back ? "bg-success-soft text-success" : "bg-surface text-fg-3",
                                    )}
                                >
                                    {entry.back ? t("Back in stock") : t("Still sold out")}
                                </span>
                                <ChevronRight className="size-4 shrink-0 text-fg-3" aria-hidden="true" />
                            </Link>
                            <button
                                type="button"
                                onClick={() => router.delete(route("stock-requests.destroy", entry.id), { preserveScroll: true })}
                                aria-label={t("Remove :name from the list", { name: entry.buyer })}
                                title={t("Done")}
                                className="hit-area flex size-8 shrink-0 items-center justify-center rounded-full text-fg-3 hover:bg-surface hover:text-fg"
                            >
                                <X className="size-4" aria-hidden="true" />
                            </button>
                        </li>
                    ))}
                </ul>
            )}
        </Card>
    );
}

/**
 * Posting this product on Instagram and Facebook happens on the Posts page; this card takes it there with the product
 * (photo and AI caption) already chosen. The photo can also be saved to post it by hand.
 */
export function PostThisProduct({ productId, imageDownloadUrl }: { productId: number; imageDownloadUrl: string | null }) {
    const t = useT();

    return (
        <Card icon={<Megaphone />} title={t("Post it on Instagram and Facebook")} description={t("The AI writes the caption from the price, sizes and delivery. Publish now or at a time you pick.")}>
            <div className="flex flex-wrap gap-2">
                <LinkButton href={route("posts.create", { product: productId })} icon={<Sparkles className="size-4.5" />}>
                    {t("Create a post")}
                </LinkButton>
                {imageDownloadUrl && (
                    <a
                        href={imageDownloadUrl}
                        download
                        className="pressable inline-flex h-11 items-center gap-1.5 rounded-xl bg-surface-2 px-4 text-callout font-semibold text-fg shadow-[inset_0_0_0_1px_var(--line)] hover:bg-surface-3"
                    >
                        <Download className="size-4" aria-hidden="true" />
                        {t("Download photo")}
                    </a>
                )}
            </div>
        </Card>
    );
}
