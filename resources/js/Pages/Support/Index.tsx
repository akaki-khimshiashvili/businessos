import { Head, useForm } from "@inertiajs/react";
import { Bug, CreditCard, LifeBuoy, Lightbulb, MessageCircle, Send, type LucideIcon } from "lucide-react";
import type { FormEvent } from "react";
import { Page } from "@/Components/Page";
import { PageHeader } from "@/Components/PageHeader";
import { Badge } from "@/Components/ui/Badge";
import { Button } from "@/Components/ui/Button";
import { EmptyState } from "@/Components/ui/EmptyState";
import { TextArea } from "@/Components/ui/TextArea";
import { TextField } from "@/Components/ui/TextField";
import { cn } from "@/lib/cn";
import { useT } from "@/lib/i18n";

type Category = "help" | "bug" | "feature" | "billing" | "other";
type Status = "new" | "in_progress" | "done" | "declined";

interface SupportItem {
    id: number;
    category: Category;
    subject: string;
    message: string;
    status: Status;
    statusLabel: string;
    reply: string | null;
    repliedOn: string | null;
    author: string | null;
    createdOn: string;
}

interface Props {
    categories: { id: Category; label: string }[];
    requests: SupportItem[];
}

const ICONS: Record<Category, LucideIcon> = { help: LifeBuoy, bug: Bug, feature: Lightbulb, billing: CreditCard, other: MessageCircle };

const STATUS_TONE: Record<Status, "neutral" | "accent" | "success" | "warning"> = { new: "neutral", in_progress: "accent", done: "success", declined: "warning" };

/** What to write, depending on the kind of message: a good first message saves a round of questions. */
const PLACEHOLDERS: Record<Category, string> = {
    help: "Describe what you need help with.",
    bug: "What happened, and what did you expect? Which page were you on?",
    feature: "What would you like BusinessOS to do, and how would it help your shop?",
    billing: "Describe what you need help with.",
    other: "Describe what you need help with.",
};

/**
 * "Help and ideas": ask for help, report a problem or suggest a feature, then see BusinessOS's answers in one place.
 */
export default function SupportIndex({ categories, requests }: Props) {
    const t = useT();
    const form = useForm<{ category: Category; subject: string; message: string; page_url: string }>({
        category: "help",
        subject: "",
        message: "",
        page_url: typeof document !== "undefined" ? document.referrer : "",
    });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post(route("support.store"), { preserveScroll: true, onSuccess: () => form.reset("subject", "message") });
    };

    return (
        <Page>
            <Head title={t("Help and ideas")} />
            <PageHeader back={{ href: route("more"), label: t("More") }} title={t("Help and ideas")} subtitle={t("Tell us what you need. We read every message and answer here.")} />

            <div className="grid grid-cols-1 gap-8 lg:grid-cols-[minmax(0,1.1fr)_minmax(0,1fr)] lg:items-start">
                <form onSubmit={submit} className="flex flex-col gap-5 rounded-xl bg-surface p-5 shadow-card sm:p-6">
                    <fieldset className="flex flex-col gap-2.5">
                        <legend className="mb-2.5 px-1 text-footnote font-medium text-fg-2">{t("What is it about?")}</legend>
                        <div role="radiogroup" className="grid grid-cols-1 gap-2 sm:grid-cols-2">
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

                <section className="flex flex-col gap-3" aria-labelledby="your-requests">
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

                                return (
                                    <li key={request.id} className="flex flex-col gap-3 rounded-xl bg-surface p-5 shadow-card">
                                        <div className="flex items-start gap-3">
                                            <Icon className="mt-0.5 size-5 shrink-0 text-fg-3" aria-hidden="true" />
                                            <div className="min-w-0 flex-1">
                                                <p className="text-callout font-semibold break-words text-fg">{request.subject}</p>
                                                <p className="text-footnote text-fg-3">
                                                    {request.createdOn}
                                                    {request.author && ` · ${t(":name wrote", { name: request.author })}`}
                                                </p>
                                            </div>
                                            <Badge tone={STATUS_TONE[request.status]}>{request.statusLabel}</Badge>
                                        </div>
                                        <p className="line-clamp-4 text-footnote whitespace-pre-wrap text-fg-2">{request.message}</p>
                                        {request.reply && (
                                            <div className="flex flex-col gap-1 rounded-xl bg-accent-soft px-4 py-3">
                                                <p className="text-footnote font-semibold text-accent">
                                                    {t("Answer from BusinessOS")}
                                                    {request.repliedOn && <span className="font-normal text-fg-3"> · {request.repliedOn}</span>}
                                                </p>
                                                <p className="text-callout whitespace-pre-wrap text-fg">{request.reply}</p>
                                            </div>
                                        )}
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
