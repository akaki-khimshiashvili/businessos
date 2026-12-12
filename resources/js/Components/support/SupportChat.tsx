import { router, useForm } from "@inertiajs/react";
import { Check, Send } from "lucide-react";
import { useEffect, useRef, type FormEvent, type KeyboardEvent } from "react";
import { Badge } from "@/Components/ui/Badge";
import { Button } from "@/Components/ui/Button";
import { cn } from "@/lib/cn";
import { useT } from "@/lib/i18n";
import { STATUS_TONE, type SupportItem } from "@/Pages/Support/Index";

export interface SupportTicket extends SupportItem {
    messages: { id: number; fromAdmin: boolean; author: string | null; body: string; at: string }[];
}

/** One request as a chat: what was written, a field to write back, and a button to close it. */
export function SupportChat({ ticket }: { ticket: SupportTicket }) {
    const t = useT();
    const form = useForm({ body: "" });
    const list = useRef<HTMLUListElement>(null);
    const count = ticket.messages.length;

    // The newest message is at the bottom: stay there when one arrives.
    useEffect(() => {
        list.current?.scrollTo({ top: list.current.scrollHeight });
    }, [count]);

    const send = () => {
        if (form.data.body.trim() !== "" && !form.processing) {
            form.post(route("support.reply", ticket.id), { preserveScroll: true, onSuccess: () => form.reset() });
        }
    };

    const submit = (event: FormEvent) => {
        event.preventDefault();
        send();
    };

    // With a keyboard, Enter sends and Shift+Enter makes a new line. On phones Enter stays a new line.
    const onKeyDown = (event: KeyboardEvent) => {
        if (event.key === "Enter" && !event.shiftKey && !event.nativeEvent.isComposing && window.matchMedia("(pointer: fine)").matches) {
            event.preventDefault();
            send();
        }
    };

    return (
        <section className="flex flex-col overflow-hidden rounded-xl bg-surface shadow-card" aria-label={t("Conversation")}>
            <header className="flex flex-wrap items-center gap-3 border-b border-separator px-5 py-4">
                <h2 className="min-w-0 flex-1 text-headline break-words text-fg">{ticket.subject}</h2>
                <Badge tone={STATUS_TONE[ticket.status]}>{ticket.statusLabel}</Badge>
                {ticket.open && (
                    <Button size="sm" variant="secondary" icon={<Check className="size-4" />} onClick={() => router.post(route("support.close", ticket.id), {}, { preserveScroll: true })}>
                        {t("Close request")}
                    </Button>
                )}
            </header>

            <ul ref={list} className="scroll-area flex max-h-[55dvh] min-h-64 flex-col gap-3 overflow-y-auto p-5" aria-live="polite">
                {ticket.messages.map((message) => (
                    <li key={message.id} className={cn("flex max-w-[85%] flex-col gap-1", message.fromAdmin ? "items-start self-start" : "items-end self-end")}>
                        <p className={cn("rounded-xl px-4 py-2.5 text-callout break-words whitespace-pre-wrap text-fg", message.fromAdmin ? "bg-surface-2" : "bg-accent-soft")}>{message.body}</p>
                        <span className="px-1 text-caption text-fg-3">
                            {message.fromAdmin ? "BusinessOS" : message.author} · {message.at}
                        </span>
                    </li>
                ))}
            </ul>

            <form onSubmit={submit} className="flex flex-col gap-2 border-t border-separator p-3">
                {!ticket.open && <p className="px-2 text-footnote text-fg-3">{t("This request is closed. Write a message to open it again.")}</p>}
                <div className="flex items-end gap-2">
                    <textarea
                        rows={2}
                        maxLength={5000}
                        value={form.data.body}
                        onChange={(event) => form.setData("body", event.target.value)}
                        onKeyDown={onKeyDown}
                        aria-label={t("Write a message…")}
                        placeholder={t("Write a message…")}
                        className="min-w-0 flex-1 resize-none rounded-lg border border-transparent bg-surface-2 px-4 py-3 text-body text-fg outline-none placeholder:text-fg-3 focus:border-accent focus:bg-surface"
                    />
                    <Button type="submit" loading={form.processing} disabled={form.data.body.trim() === ""} aria-label={t("Send message")} icon={<Send className="size-5" />} />
                </div>
                {form.errors.body && (
                    <p role="alert" className="px-2 text-footnote text-danger">
                        {form.errors.body}
                    </p>
                )}
            </form>
        </section>
    );
}
