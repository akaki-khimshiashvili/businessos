import { Link, router, usePage } from "@inertiajs/react";
import { BellRing, Check, Download, Megaphone, MessageCircle, Phone, Send, Sparkles, X } from "lucide-react";
import { useState, type ReactNode } from "react";
import { ChannelLabel, type ChatChannel } from "@/Components/inbox/shared";
import { LinkButton } from "@/Components/ui/Button";
import { cn } from "@/lib/cn";
import { useT } from "@/lib/i18n";

export interface WaitingBuyer {
    id: number;
    productId: number;
    buyer: string;
    customerId: number | null;
    channel: ChatChannel | null;
    /** "M · black"; empty for a product without sizes or colors. */
    variant: string;
    askedAt: string;
    /** It came back in stock after they asked. */
    back: boolean;
    /** Their answer to "would you like a reminder when it is back?": null while not answered (or not asked). */
    wantsReminder: boolean | null;
    /**
     * waiting: still sold out; told: they got the "it is back" message; queued: back, and the AI assistant sends it in
     * the next daytime round; send: back, and only the team can send it from here;
     * call: back, but Meta no longer lets the shop write to them (their last message is over 7 days old);
     * skipped: back, but they said no thanks to a reminder.
     */
    status: "waiting" | "told" | "queued" | "send" | "call" | "skipped";
    /** The AI assistant messaged them, by itself. */
    toldByAssistant: boolean;
    /** Who told them: a team member's name, or "AI assistant". */
    toldBy: string | null;
    phone: string | null;
    chatUrl: string;
}

function Card({ id, icon, title, description, children }: { id?: string; icon: ReactNode; title: string; description: string; children: ReactNode }) {
    return (
        <section id={id} className="flex scroll-mt-24 flex-col gap-4 rounded-xl bg-surface p-5 shadow-card sm:p-6">
            <div className="flex items-start gap-3">
                <span className="flex size-10 shrink-0 items-center justify-center rounded-xl icon-tile [&_svg]:size-5" aria-hidden="true">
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
    const back = waiting.filter((entry) => entry.back);
    const forTeam = back.filter((entry) => entry.status === "send" || entry.status === "call").length;

    return (
        <Card
            id="waiting"
            icon={<BellRing />}
            title={t("Waiting for this")}
            description={
                waiting.length === 0
                    ? t("When a buyer asks for a size that is sold out, they are listed here. When it is back, the AI assistant tells them and asks if they want to order it.")
                    : forTeam > 0
                      ? t("It is back in stock. Write to the buyers the assistant could not reach, before they buy elsewhere.")
                      : back.length > 0
                        ? t("It is back in stock, and the buyers who asked were told.")
                        : t("These buyers asked while it was sold out. When it is back, the AI assistant tells them where Meta allows it, and you hear about the rest.")
            }
        >
            {waiting.length > 0 && <WaitingList waiting={waiting} />}
        </Card>
    );
}

/**
 * Buyers waiting for a size: who they are, how to reach them and where they stand, with the action the team can take.
 */
export function WaitingList({ waiting }: { waiting: WaitingBuyer[] }) {
    const t = useT();
    const [sending, setSending] = useState<number | null>(null);
    const { can } = usePage().props;

    const tell = (entry: WaitingBuyer) => {
        setSending(entry.id);
        router.post(route("stock-requests.tell", entry.id), {}, { preserveScroll: true, onFinish: () => setSending(null) });
    };

    return (
        <ul className="flex flex-col divide-y divide-separator overflow-hidden rounded-xl bg-surface-2/60">
            {waiting.map((entry) => (
                <li key={entry.id} className="flex items-center gap-2 pr-2">
                    <Link href={entry.chatUrl} className="flex min-w-0 flex-1 flex-wrap items-center gap-x-3 gap-y-1.5 px-4 py-3 transition-colors duration-100 hover:bg-surface-2">
                        <span className="flex min-w-0 basis-full flex-col gap-0.5">
                            <span className="flex min-w-0 flex-wrap items-center gap-x-2">
                                <span className="truncate text-callout font-semibold text-fg">{entry.buyer}</span>
                                {entry.channel && <ChannelLabel channel={entry.channel} compact />}
                            </span>
                            <span className="text-footnote text-fg-3">
                                {[
                                    entry.variant,
                                    t("asked :when", { when: entry.askedAt }),
                                    entry.wantsReminder === true ? t("wants a reminder") : entry.wantsReminder === false ? t("no reminder, thanks") : null,
                                    entry.phone,
                                ]
                                    .filter(Boolean)
                                    .join("  ·  ")}
                            </span>
                        </span>
                        <WaitingStatus entry={entry} />
                        <span className="inline-flex shrink-0 items-center gap-1 text-caption font-semibold text-accent">
                            <MessageCircle className="size-3.5" aria-hidden="true" />
                            {t("Chat")}
                        </span>
                    </Link>
                    {entry.status === "send" && can.chats && (
                        <button
                            type="button"
                            onClick={() => tell(entry)}
                            disabled={sending !== null}
                            title={t("Sends: it is back in stock, would you like to order it?")}
                            className="inline-flex h-8 shrink-0 items-center gap-1.5 rounded-full bg-accent px-3 text-caption font-semibold text-accent-fg transition-[opacity,transform] duration-150 hover:bg-accent-hover active:scale-[0.97] disabled:opacity-60"
                        >
                            <Send className="size-3.5" aria-hidden="true" />
                            {sending === entry.id ? t("Sending…") : t("Tell them")}
                        </button>
                    )}
                    {entry.status === "call" && entry.phone && (
                        <a
                            href={`tel:${entry.phone}`}
                            title={t("Meta allows messages only within 7 days of the buyer's last message.")}
                            className="inline-flex h-8 shrink-0 items-center gap-1.5 rounded-full bg-surface px-3 text-caption font-semibold text-fg shadow-card"
                        >
                            <Phone className="size-3.5" aria-hidden="true" />
                            {t("Call")}
                        </a>
                    )}
                    <button
                        type="button"
                        onClick={() => router.delete(route("stock-requests.destroy", entry.id), { preserveScroll: true })}
                        aria-label={t("Remove :name from the list", { name: entry.buyer })}
                        title={t("Remove from the list")}
                        className="hit-area flex size-8 shrink-0 items-center justify-center rounded-full text-fg-3 hover:bg-surface hover:text-fg"
                    >
                        <X className="size-4" aria-hidden="true" />
                    </button>
                </li>
            ))}
        </ul>
    );
}

function WaitingStatus({ entry }: { entry: WaitingBuyer }) {
    const t = useT();

    const [label, tone] = {
        waiting: [t("Still sold out"), "bg-surface text-fg-3"],
        told: [entry.toldBy ? t("Told by :name", { name: entry.toldBy }) : t("Told"), "bg-success-soft text-success"],
        queued: [t("AI will send it"), "bg-accent-soft text-accent"],
        send: [t("Back in stock"), "bg-success-soft text-success"],
        call: [t("Too late to message"), "bg-warning-soft text-warning"],
        skipped: [t("Not interested"), "bg-surface text-fg-3"],
    }[entry.status];

    return (
        <span
            className={cn("inline-flex max-w-full items-center gap-1 truncate rounded-full px-2.5 py-1 text-caption font-semibold", tone)}
            title={entry.status === "call" ? t("Meta allows messages only within 7 days of the buyer's last message.") : undefined}
        >
            {entry.status === "told" && <Check className="size-3.5 shrink-0" aria-hidden="true" />}
            <span className="truncate">{label}</span>
        </span>
    );
}

/**
 * Posting this product on Instagram and Facebook happens on the Posts page; this card takes it there with the product
 * ready to label the first photo with. The photo can also be saved to post it by hand.
 */
export function PostThisProduct({ productId, imageDownloadUrl }: { productId: number; imageDownloadUrl: string | null }) {
    const t = useT();

    return (
        <Card icon={<Megaphone />} title={t("Post it on Instagram and Facebook")} description={t("Add your photos and text. Publish now or at a time you pick.")}>
            <div className="flex flex-wrap gap-2">
                <LinkButton href={route("posts.create", { product: productId })} icon={<Sparkles className="size-4.5" />}>
                    {t("Create a post")}
                </LinkButton>
                {imageDownloadUrl && (
                    <a
                        href={imageDownloadUrl}
                        download
                        className="pressable inline-flex h-11 items-center gap-1.5 rounded-lg bg-surface-2 px-4 text-callout font-semibold text-fg shadow-[inset_0_0_0_1px_var(--line)] hover:bg-surface-3"
                    >
                        <Download className="size-4" aria-hidden="true" />
                        {t("Download photo")}
                    </a>
                )}
            </div>
        </Card>
    );
}
