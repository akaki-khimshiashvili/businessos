import { Mail } from "lucide-react";
import { useState } from "react";
import { Button } from "@/Components/ui/Button";
import { Sheet } from "@/Components/ui/Sheet";
import { useT } from "@/lib/i18n";
import type { FeedAccount } from "./AccountFeed";
import type { Comment } from "./PostViewer";
import { send } from "./request";

/** Writing to a commenter privately, in a window of its own so it is not taken for a public comment. */
export function PrivateMessageSheet({
    open,
    onOpenChange,
    comment,
    account,
    postId,
    onSent,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    comment: Comment;
    account: FeedAccount;
    postId: string;
    onSent: (body: { comments: Comment[]; next: string | null }) => void;
}) {
    const t = useT();
    const [text, setText] = useState("");
    const [error, setError] = useState<string | null>(null);
    const [sending, setSending] = useState(false);
    const author = comment.author ?? t("Someone");
    const publicNote = { text: t("We sent you a private message 💌") };

    const submit = async () => {
        const message = text.trim();

        if (message === "" || sending) {
            return;
        }

        setSending(true);
        setError(null);

        try {
            onSent(
                await send<{ comments: Comment[]; next: string | null }>(
                    "POST",
                    route("posts.comments.message"),
                    {
                        account: account.id,
                        post: postId,
                        comment: comment.id,
                        message,
                    },
                ),
            );
            onOpenChange(false);
        } catch (problem) {
            setError(
                problem instanceof Error && problem.message
                    ? problem.message
                    : t("That did not work. Try again."),
            );
        } finally {
            setSending(false);
        }
    };

    return (
        <Sheet
            open={open}
            onOpenChange={onOpenChange}
            title={t("Private message to :name", { name: author })}
        >
            <div className="flex flex-col gap-4">
                <blockquote className="border-l-2 border-line pl-3 text-callout break-words whitespace-pre-line text-fg-2">
                    {comment.text}
                </blockquote>

                <form
                    onSubmit={(event) => {
                        event.preventDefault();
                        void submit();
                    }}
                    className="flex flex-col gap-3"
                >
                    <textarea
                        autoFocus
                        value={text}
                        onChange={(event) => setText(event.target.value)}
                        rows={4}
                        maxLength={1000}
                        placeholder={t("Write a private message…")}
                        aria-label={t("Write a private message…")}
                        className="field-sizing-content max-h-60 min-h-28 w-full resize-none rounded-lg border border-line bg-surface px-3.5 py-2.5 text-callout text-fg outline-none placeholder:text-fg-3 focus:border-accent focus:shadow-[0_0_0_3px_var(--accent-soft)]"
                    />
                    {error !== null && (
                        <p role="alert" className="text-footnote text-danger">
                            {error}
                        </p>
                    )}
                    <p className="text-caption text-pretty text-fg-3">
                        {account.provider === "instagram"
                            ? t(
                                  "This goes to their Instagram messages. Under the post, only “:text” appears.",
                                  publicNote,
                              )
                            : t(
                                  "This goes to their Messenger. Under the post, only “:text” appears.",
                                  publicNote,
                              )}
                    </p>
                    <Button
                        type="submit"
                        loading={sending}
                        disabled={text.trim() === ""}
                        icon={<Mail className="size-4.5" />}
                    >
                        {t("Send privately")}
                    </Button>
                </form>
            </div>
        </Sheet>
    );
}
