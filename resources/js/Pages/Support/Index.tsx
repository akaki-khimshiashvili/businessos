import { Head, Link, useForm, usePoll } from "@inertiajs/react";
import { Bug, CreditCard, LifeBuoy, Lightbulb, MessageCircle, MessageSquareText, Plus, Send, type LucideIcon } from "lucide-react";
import { useEffect, type FormEvent } from "react";
import { Page } from "@/Components/Page";
import { PageHeader } from "@/Components/PageHeader";
import { SupportChat, type SupportTicket } from "@/Components/support/SupportChat";
import { Badge } from "@/Components/ui/Badge";
import { Button, LinkButton } from "@/Components/ui/Button";
import { EmptyState } from "@/Components/ui/EmptyState";
import { TextArea } from "@/Components/ui/TextArea";
import { TextField } from "@/Components/ui/TextField";
import { cn } from "@/lib/cn";
import { useT } from "@/lib/i18n";

type Category = "help" | "bug" | "feature" | "billing" | "other" | "first_message";
type Status = "new" | "in_progress" | "done" | "declined";

export interface SupportItem {
    id: number;
    category: Category;
    subject: string;
    preview: string;
    status: Status;
    statusLabel: string;
    open: boolean;
    /** BusinessOS wrote last. */
    answered: boolean;
    author: string | null;
    createdOn: string;
}

interface Props {
    categories: { id: Category; label: string }[];
    requests: SupportItem[];
    ticket: SupportTicket | null;
}

const ICONS: Record<Category, LucideIcon> = { help: LifeBuoy, bug: Bug, feature: Lightbulb, billing: CreditCard, other: MessageCircle, first_message: MessageSquareText };

export const STATUS_TONE: Record<Status, "neutral" | "accent" | "success" | "warning"> = { new: "neutral", in_progress: "accent", done: "success", declined: "warning" };

/** What to write, depending on the kind of message: a good first message saves a round of questions. */
const PLACEHOLDERS: Record<Category, string> = {
    help: "Describe what you need help with.",
    bug: "What happened, and what did you expect? Which page were you on?",
    feature: "What would you like BusinessOS to do, and how would it help your shop?",
    billing: "Describe what you need help with.",
    other: "Describe what you need help with.",
    first_message: "Describe what you need help with.",
};

/**
 * "Help and ideas": ask for help, report a problem or suggest a feature, then talk it through in a chat with BusinessOS.
 */
export default function SupportIndex({ categories, requests, ticket }: Props) {
    const t = useT();
    const form = useForm<{ category: Category; subject: string; message: string; page_url: string }>({
        category: "help",
        subject: "",
        message: "",
        page_url: typeof document !== "undefined" ? document.referrer : "",
    });

    // While a chat is open, new answers arrive by themselves.
    const { start, stop } = usePoll(5000, { only: ["ticket", "requests"] }, { autoStart: false });
    const openId = ticket?.id;

    useEffect(() => {
        if (openId !== undefined) {
            start();
        }

        return stop;
    }, [openId, start, stop]);

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post(route("support.store"), { preserveScroll: true, onSuccess: () => form.reset("subject", "message") });
    };

    return (
        <Page>
            <Head title={t("Help and ideas")} />
            <PageHeader
                back={ticket ? { href: route("support.index"), label: t("Help and ideas"), mobileOnly: true } : { href: route("more"), label: t("More") }}
                title={t("Help and ideas")}
                subtitle={t("Tell us what you need. We read every message and answer here.")}
                actions={
                    ticket && (
                        <LinkButton href={route("support.index")} size="sm" variant="secondary" icon={<Plus className="size-4" />}>
                            {t("New request")}
                        </LinkButton>
                    )
                }
            />

            <div className="grid grid-cols-1 gap-8 lg:grid-cols-[minmax(0,1.1fr)_minmax(0,1fr)] lg:items-start">
                {ticket ? (
                    <SupportChat key={ticket.id} ticket={ticket} />
                ) : (
                    <form onSubmit={submit} className="flex flex-col gap-5 rounded-xl bg-surface p-5 shadow-card sm:p-6">
                        <fieldset className="flex flex-col gap-2.5">
                            <legend className="mb-2.5 px-1 text-footnote font-medium text-fg-2">{t("What is it about?")}</legend>
                            <div role="radiogroup" className="grid grid-cols-1 gap-2 sm:grid-cols-2 sm:[&>*:last-child:nth-child(odd)]:col-span-2">
                                {categories.map((category) => {
                                    const Icon = ICONS[category.id];
                                    const selected = form.data.category === category.id;

                                    return (
                                        <button
                                            key={category.id}
                                            type="button"
                                            role="radio"
                                            aria-checked={selected}
                                            onClick={() => form.setData("category", category.id)}
                                            className={cn(
                                                "pressable flex h-12 items-center gap-3 rounded-xl px-4 text-left text-callout transition-colors duration-100",
                                                selected ? "bg-accent-soft font-semibold text-accent shadow-[inset_0_0_0_1.5px_var(--accent)]" : "bg-surface-2 text-fg hover:bg-surface-3",
                                            )}
                                        >
                                            <Icon className="size-5 shrink-0" strokeWidth={selected ? 2.2 : 1.8} />
                                            {category.label}
                                        </button>
                                    );
                                })}
                            </div>
                            {form.errors.category && <p className="px-1 text-footnote text-danger">{form.errors.category}</p>}
                        </fieldset>

                        <TextField label={t("Subject")} placeholder={t("In a few words")} maxLength={160} required value={form.data.subject} onChange={(event) => form.setData("subject", event.target.value)} error={form.errors.subject} />
                        <TextArea
                            label={t("Message")}
                            rows={6}
                            maxLength={5000}
                            required
                            placeholder={t(PLACEHOLDERS[form.data.category])}
                            value={form.data.message}
                            onChange={(event) => form.setData("message", event.target.value)}
                            error={form.errors.message}
                        />

                        <Button type="submit" size="lg" fullWidth loading={form.processing} disabled={form.data.subject.trim() === "" || form.data.message.trim().length < 10} icon={<Send className="size-5" />}>
                            {t("Send")}
                        </Button>
                    </form>
                )}

                <section className={cn("flex flex-col gap-3", ticket && "max-lg:hidden")} aria-labelledby="your-requests">
                    <h2 id="your-requests" className="px-1 text-headline text-fg">
                        {t("Your requests")}
                    </h2>
                    {requests.length === 0 ? (
                        <div className="rounded-xl bg-surface shadow-card">
                            <EmptyState icon={<LifeBuoy />} title={t("No requests yet")} description={t("What you send appears here, with our answer.")} />
                        </div>
                    ) : (
                        <ul className="flex flex-col gap-3">
                            {requests.map((request) => {
                                const Icon = ICONS[request.category];
                                const selected = request.id === ticket?.id;
                                const answered = request.open && request.answered;

                                return (
                                    <li key={request.id}>
                                        <Link
                                            href={route("support.show", request.id)}
                                            prefetch
                                            aria-current={selected ? "page" : undefined}
                                            className={cn(
                                                "pressable flex flex-col gap-2 rounded-xl bg-surface p-4 shadow-card transition-colors duration-100 hover:bg-surface-2",
                                                selected && "shadow-[inset_0_0_0_1.5px_var(--accent)]",
                                            )}
                                        >
                                            <span className="flex items-start gap-3">
                                                <Icon className="mt-0.5 size-5 shrink-0 text-fg-3" aria-hidden="true" />
                                                <span className="min-w-0 flex-1">
                                                    <span className="block text-callout font-semibold break-words text-fg">{request.subject}</span>
                                                    <span className="block text-footnote text-fg-3">
                                                        {request.createdOn}
                                                        {request.author && ` · ${t(":name wrote", { name: request.author })}`}
                                                    </span>
                                                </span>
                                                <Badge tone={answered ? "accent" : STATUS_TONE[request.status]}>{answered ? t("We answered") : request.statusLabel}</Badge>
                                            </span>
                                            <span className="line-clamp-2 text-footnote text-fg-2">{request.preview}</span>
                                        </Link>
                                    </li>
                                );
                            })}
                        </ul>
                    )}
                </section>
            </div>
        </Page>
    );
}
