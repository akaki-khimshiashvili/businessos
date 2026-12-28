import { Link, router, useForm, useHttp } from "@inertiajs/react";
import { CircleAlert, HandHeart, HelpCircle, MessageCircleReply, Plus, Send, Trash2, X } from "lucide-react";
import { useEffect, useId, useRef, useState, type ClipboardEvent, type FormEvent, type KeyboardEvent, type ReactNode } from "react";
import { Page } from "@/Components/Page";
import { PageHeader } from "@/Components/PageHeader";
import { Button } from "@/Components/ui/Button";
import { confirmDialog } from "@/Components/ui/Dialogs";
import { EmptyState } from "@/Components/ui/EmptyState";
import { Sheet } from "@/Components/ui/Sheet";
import { TextArea } from "@/Components/ui/TextArea";
import { TextField } from "@/Components/ui/TextField";
import { Toggle } from "@/Components/ui/Toggle";
import { cn } from "@/lib/cn";
import { useT } from "@/lib/i18n";

/** The server's limits. */
const MAX_TEMPLATES = 30;
const MAX_WORDS = 30;
const MAX_WORD_LENGTH = 40;
const MAX_BODY = 700;

interface Settings {
    on: boolean;
    greeting: string;
    public: string;
    ai: boolean;
}

interface Template {
    id: number;
    title: string;
    /** Comments recognised without any words from the owner. */
    examples: string[];
    recognised: boolean;
    keywords: string[];
    body: string;
    isEnabled: boolean;
}

/** A placeholder such as {price}: `other` is its second spelling, `example` is null when the shop lacks the value. */
interface Detail {
    name: string;
    other: string;
    example: string | null;
}

interface TryResult {
    kind: "template" | "which_item" | "ai" | "team";
    text: string | null;
    titles: string[];
}

interface Props {
    settings: Settings;
    /** Whether the AI assistant answers direct messages. */
    aiReplies: boolean;
    hasConnections: boolean;
    templates: Template[];
    hasMoreReady: boolean;
    details: Detail[];
}

/**
 * Fills the placeholders with this shop's examples. One that has no value stays in braces and is reported.
 */
function fill(text: string, details: Detail[]): { text: string; missing: string[] } {
    const missing: string[] = [];
    const filled = text.replace(/\{\s*([^{}\s]{1,30})\s*\}/gu, (match: string, typed: string) => {
        const name = typed.toLowerCase();
        const detail = details.find((item) => item.name.toLowerCase() === name || item.other.toLowerCase() === name);

        if (!detail) {
            return match;
        }

        if (detail.example === null) {
            missing.push(detail.name);

            return match;
        }

        return detail.example;
    });

    return { text: filled.trim(), missing: [...new Set(missing)] };
}

/**
 * What an online shop sends, as a direct message, to someone who comments under its post.
 */
export default function CommentReplies({ settings, aiReplies, hasConnections, templates, hasMoreReady, details }: Props) {
    const t = useT();
    const [editing, setEditing] = useState<{ template: Template | null } | null>(null);
    const [addingReady, setAddingReady] = useState(false);
    const isFull = templates.length >= MAX_TEMPLATES;

    const addReady = () =>
        router.post(route("settings.ai.comments.ready"), {}, { preserveScroll: true, onStart: () => setAddingReady(true), onFinish: () => setAddingReady(false) });

    const actions = (
        <div className="flex flex-col gap-2 sm:flex-row">
            <Button variant="secondary" onClick={() => setEditing({ template: null })} disabled={isFull} icon={<Plus className="size-4.5" />}>
                {t("Add a template")}
            </Button>
            {hasMoreReady && (
                <Button variant="ghost" onClick={addReady} loading={addingReady} disabled={isFull}>
                    {t("Add ready templates")}
                </Button>
            )}
        </div>
    );

    return (
        <Page narrow>
            <PageHeader
                back={{ href: route("settings.ai"), label: t("AI assistant") }}
                title={t("Comment replies")}
                subtitle={t("Answer comments under your posts with a direct message.")}
            />

            <div className="flex flex-col gap-6">
                <MainSwitch on={settings.on} hasConnections={hasConnections} />

                <section className="flex flex-col gap-2.5" aria-labelledby="comment-templates">
                    <h2 id="comment-templates" className="px-1 text-footnote font-medium text-fg-3">
                        {t("Your templates")}
                    </h2>
                    {templates.length === 0 ? (
                        <div className="rounded-xl bg-surface shadow-card">
                            <EmptyState
                                className="py-10"
                                icon={<MessageCircleReply />}
                                title={t("No templates yet")}
                                description={t("A template is the message a buyer gets when they ask something, such as the price.")}
                                action={actions}
                            />
                        </div>
                    ) : (
                        <>
                            <ul className="overflow-hidden rounded-xl bg-surface shadow-card [&>*+*]:border-t [&>*+*]:border-line">
                                {templates.map((template) => (
                                    <TemplateRow key={template.id} template={template} details={details} onEdit={() => setEditing({ template })} />
                                ))}
                            </ul>
                            {actions}
                        </>
                    )}
                </section>

                <Wording settings={settings} details={details} />

                <AiFallback on={settings.ai} aiReplies={aiReplies} />

                <TryComment templates={templates} />
            </div>

            <Sheet open={editing !== null} onOpenChange={(open) => !open && setEditing(null)} title={editing?.template ? t("Edit template") : t("New template")} wide>
                {editing && <TemplateForm template={editing.template} greeting={settings.greeting} details={details} onDone={() => setEditing(null)} />}
            </Sheet>
        </Page>
    );
}

/**
 * A switch that flips at once and saves in the background; a failed save puts it back.
 */
function useOptimisticSwitch(value: boolean, url: () => string, data: (next: boolean) => Record<string, string | boolean | string[]>) {
    const [isOn, setIsOn] = useState(value);
    const [saving, setSaving] = useState(false);

    useEffect(() => {
        setIsOn(value);
    }, [value]);

    const toggle = (next: boolean) => {
        if (saving) {
            return;
        }

        const previous = isOn;
        setIsOn(next);
        setSaving(true);
        router.put(url(), data(next), {
            preserveScroll: true,
            preserveState: true,
            onError: () => setIsOn(previous),
            onHttpException: () => setIsOn(previous),
            onNetworkError: () => setIsOn(previous),
            onFinish: () => setSaving(false),
        });
    };

    return { isOn, saving, toggle };
}

function MainSwitch({ on, hasConnections }: { on: boolean; hasConnections: boolean }) {
    const t = useT();
    const { isOn, saving, toggle } = useOptimisticSwitch(on, () => route("settings.ai.comments.update"), (next) => ({ on: next }));

    return (
        <section className="flex flex-col gap-4 rounded-xl bg-surface p-5 shadow-card sm:p-6">
            <fieldset disabled={saving} aria-busy={saving} className="contents">
                <Toggle
                    checked={isOn}
                    onChange={toggle}
                    label={<span className="text-headline">{t("Answer comments in direct messages")}</span>}
                    description={
                        hasConnections
                            ? t("Someone who asks under your post gets a direct message within seconds.")
                            : t("Connect Instagram or Facebook first: the comments arrive from there.")
                    }
                />
            </fieldset>
            <ul className="flex flex-col gap-2.5 border-t border-line pt-4">
                <Fact icon={<HandHeart />}>{t("Praise, tagged friends and complaints are left to your team.")}</Fact>
                <Fact icon={<HelpCircle />}>{t("When it is not clear which item they mean, it asks. It never guesses a price.")}</Fact>
            </ul>
        </section>
    );
}

function Fact({ icon, children }: { icon: ReactNode; children: ReactNode }) {
    return (
        <li className="flex items-start gap-3 text-footnote text-pretty text-fg-2">
            <span className="mt-0.5 shrink-0 text-fg-3 [&>svg]:size-4.5" aria-hidden="true">
                {icon}
            </span>
            <span className="min-w-0">{children}</span>
        </li>
    );
}

/** Details of the shop itself: without them the message is never sent, whatever the product. */
const SHOP_DETAILS = ["delivery", "payment"];

function TemplateRow({ template, details, onEdit }: { template: Template; details: Detail[]; onEdit: () => void }) {
    const t = useT();
    const preview = fill(template.body, details);
    const missing = details.find((detail) => preview.missing.includes(detail.name) && (SHOP_DETAILS.includes(detail.name) || SHOP_DETAILS.includes(detail.other)));
    const { isOn, saving, toggle } = useOptimisticSwitch(
        template.isEnabled,
        () => route("settings.ai.comments.templates.update", template.id),
        (next) => ({ title: template.title, keywords: template.keywords, body: template.body, is_enabled: next }),
    );

    return (
        <li className="flex items-center gap-2 pr-4">
            <button
                type="button"
                onClick={onEdit}
                className="flex min-h-13 min-w-0 flex-1 flex-col gap-0.5 py-3 pr-2 pl-5 text-left transition-colors duration-150 hover:bg-surface-2/70 active:bg-surface-2"
            >
                <span className={cn("text-callout font-semibold break-words", isOn ? "text-fg" : "text-fg-3")}>{template.title}</span>
                <span className="line-clamp-2 text-footnote break-words text-fg-3">{preview.text}</span>
                {missing && (
                    <span className="flex items-start gap-1.5 pt-0.5 text-footnote text-pretty text-warning">
                        <CircleAlert className="mt-0.5 size-4 shrink-0" aria-hidden="true" />
                        {t("Your shop has not filled in “:name” yet, so this message will not be sent while it is missing.", { name: missing.name })}
                    </span>
                )}
            </button>
            <fieldset disabled={saving} aria-busy={saving} className="contents">
                <Toggle
                    compact
                    className="min-h-11 shrink-0 gap-0"
                    checked={isOn}
                    onChange={toggle}
                    label={<span className="sr-only">{t("Use “:name”", { name: template.title })}</span>}
                />
            </fieldset>
        </li>
    );
}

/** The direct message as the buyer will see it. */
function Bubble({ children }: { children: ReactNode }) {
    return <p className="max-w-[90%] self-start rounded-2xl rounded-bl-md bg-surface-2 px-4 py-2.5 text-callout break-words whitespace-pre-line text-fg">{children}</p>;
}

function TemplateForm({ template, greeting, details, onDone }: { template: Template | null; greeting: string; details: Detail[]; onDone: () => void }) {
    const t = useT();
    const bodyId = useId();
    const bodyTouched = useRef(false);
    const [word, setWord] = useState("");
    const [deleting, setDeleting] = useState(false);
    const form = useForm({
        title: template?.title ?? "",
        keywords: template?.keywords ?? [],
        body: template?.body ?? "",
        is_enabled: template?.isEnabled ?? true,
    });
    const errors = form.errors as Record<string, string | undefined>;
    const wordErrors = [...new Set(Object.entries(errors).flatMap(([key, message]) => (key.startsWith("keywords") && message ? [message] : [])))];
    const recognised = template?.recognised ?? false;
    const preview = fill([greeting, form.data.body].filter((part) => part.trim() !== "").join("\n"), details);

    const withWords = (current: string[], typed: string) => {
        const next = [...current];

        for (const part of typed.split(/[,\n]/)) {
            const clean = part.trim().toLowerCase().slice(0, MAX_WORD_LENGTH);

            if (clean !== "" && !next.includes(clean) && next.length < MAX_WORDS) {
                next.push(clean);
            }
        }

        return next;
    };

    const addWords = (typed: string) => {
        form.setData((data) => ({ ...data, keywords: withWords(data.keywords, typed) }));
        setWord("");
    };

    const onWordKey = (event: KeyboardEvent<HTMLInputElement>) => {
        if (event.nativeEvent.isComposing || (event.key !== "Enter" && event.key !== ",")) {
            return;
        }

        event.preventDefault();
        addWords(word);
    };

    const onWordPaste = (event: ClipboardEvent<HTMLInputElement>) => {
        const pasted = event.clipboardData.getData("text");

        if (/[,\n]/.test(pasted)) {
            event.preventDefault();
            addWords(word + pasted);
        }
    };

    /** Puts {name} where the cursor is; at the end when the message was never touched. */
    const insert = (name: string) => {
        const field = document.getElementById(bodyId) as HTMLTextAreaElement | null;
        const length = form.data.body.length;
        const start = bodyTouched.current ? (field?.selectionStart ?? length) : length;
        const end = bodyTouched.current ? (field?.selectionEnd ?? length) : length;
        const token = `{${name}}`;
        const body = form.data.body.slice(0, start) + token + form.data.body.slice(end);

        if (body.length > MAX_BODY) {
            return;
        }

        form.setData("body", body);
        bodyTouched.current = true;
        requestAnimationFrame(() => {
            field?.focus();
            field?.setSelectionRange(start + token.length, start + token.length);
        });
    };

    const save = (event: FormEvent) => {
        event.preventDefault();

        // A word typed but not yet added still counts.
        form.transform((data) => ({ ...data, keywords: withWords(data.keywords, word) }));

        const options = { preserveScroll: true, onSuccess: onDone };

        if (template === null) {
            form.post(route("settings.ai.comments.templates.store"), options);
        } else {
            form.put(route("settings.ai.comments.templates.update", template.id), options);
        }
    };

    const remove = async () => {
        if (template && (await confirmDialog({ message: t("Delete “:name”?", { name: template.title }), confirmLabel: t("Delete") }))) {
            router.delete(route("settings.ai.comments.templates.destroy", template.id), {
                preserveScroll: true,
                onStart: () => setDeleting(true),
                onFinish: () => setDeleting(false),
                onSuccess: onDone,
            });
        }
    };

    return (
        <form onSubmit={save} className="flex flex-col gap-5" noValidate>
            <TextField
                label={t("Title")}
                value={form.data.title}
                onChange={(event) => form.setData("title", event.target.value)}
                error={errors.title}
                hint={t("Only you see it.")}
                maxLength={60}
            />

            <div className="flex flex-col gap-2">
                <TextArea
                    id={bodyId}
                    label={t("Message")}
                    rows={4}
                    value={form.data.body}
                    onChange={(event) => form.setData("body", event.target.value)}
                    onFocus={() => (bodyTouched.current = true)}
                    error={errors.body}
                    maxLength={MAX_BODY}
                />
                <p className="px-1 text-footnote text-fg-3">{t("Tap to add. It is filled in from your shop when the message is sent.")}</p>
                <div className="flex flex-wrap gap-2">
                    {details.map((detail) => (
                        <button
                            key={detail.name}
                            type="button"
                            // Keeps the cursor, and the phone keyboard, in the message.
                            onMouseDown={(event) => event.preventDefault()}
                            onClick={() => insert(detail.name)}
                            className="pressable inline-flex min-h-9 items-center gap-1 rounded-full bg-surface-2 px-3 text-footnote font-medium text-fg-2 hover:text-fg"
                        >
                            <Plus className="size-3.5" aria-hidden="true" />
                            {detail.name}
                        </button>
                    ))}
                </div>
            </div>

            <div className="flex flex-col gap-2" aria-live="polite">
                <p className="px-1 text-footnote font-medium text-fg-2">{t("What the buyer gets")}</p>
                {preview.text !== "" ? <Bubble>{preview.text}</Bubble> : <p className="px-1 text-footnote text-fg-3">{t("Write the message to see it here.")}</p>}
                {preview.missing.map((name) => (
                    <p key={name} className="flex items-start gap-2 px-1 text-footnote text-pretty text-fg-2">
                        <CircleAlert className="mt-0.5 size-4 shrink-0 text-danger" aria-hidden="true" />
                        <span className="min-w-0">{t("Your shop has not filled in “:name” yet, so this message will not be sent while it is missing.", { name })}</span>
                    </p>
                ))}
            </div>

            <div className="flex flex-col gap-2">
                {recognised && template && template.examples.length > 0 && (
                    <p className="rounded-lg bg-surface-2/60 px-4 py-3 text-footnote break-words text-fg-2">
                        {t("Already understood: :examples", { examples: template.examples.join(", ") })}
                    </p>
                )}
                <TextField
                    label={recognised ? t("Words in comments (optional)") : t("Words in comments")}
                    value={word}
                    onChange={(event) => setWord(event.target.value)}
                    onKeyDown={onWordKey}
                    onPaste={onWordPaste}
                    error={wordErrors.join(" ") || undefined}
                    hint={t("A comment with one of these words gets this message. Press Enter or a comma to add.")}
                    maxLength={MAX_WORD_LENGTH}
                    enterKeyHint="enter"
                    autoCapitalize="none"
                />
                {form.data.keywords.length > 0 && (
                    <ul className="flex flex-wrap gap-2">
                        {form.data.keywords.map((keyword) => (
                            <li key={keyword} className="max-w-full">
                                <button
                                    type="button"
                                    onClick={() => form.setData("keywords", form.data.keywords.filter((item) => item !== keyword))}
                                    aria-label={t("Remove :name", { name: keyword })}
                                    className="pressable inline-flex min-h-9 max-w-full items-center gap-1.5 rounded-full bg-accent-soft px-3 text-footnote font-medium text-fg"
                                >
                                    <span className="truncate">{keyword}</span>
                                    <X className="size-3.5 shrink-0" aria-hidden="true" />
                                </button>
                            </li>
                        ))}
                    </ul>
                )}
            </div>

            {errors.is_enabled && (
                <p role="alert" className="px-1 text-footnote text-danger">
                    {errors.is_enabled}
                </p>
            )}

            <div className="flex flex-col gap-2">
                <Button type="submit" loading={form.processing} fullWidth>
                    {t("Save")}
                </Button>
                {template && (
                    <Button variant="danger-soft" onClick={remove} loading={deleting} fullWidth icon={<Trash2 className="size-4.5" />}>
                        {t("Delete")}
                    </Button>
                )}
            </div>
        </form>
    );
}

/** The greeting before every message, and the note written under the comment. */
function Wording({ settings, details }: { settings: Settings; details: Detail[] }) {
    const t = useT();
    const form = useForm({ greeting: settings.greeting, public: settings.public });
    const name = details[0]?.name ?? "name";

    const save = (event: FormEvent) => {
        event.preventDefault();
        form.put(route("settings.ai.comments.update"), { preserveScroll: true });
    };

    return (
        <section className="flex flex-col gap-2.5" aria-labelledby="comment-wording">
            <h2 id="comment-wording" className="px-1 text-footnote font-medium text-fg-3">
                {t("Around every message")}
            </h2>
            <form onSubmit={save} className="flex flex-col gap-4 rounded-xl bg-surface p-5 shadow-card" noValidate>
                <TextField
                    label={t("Greeting")}
                    value={form.data.greeting}
                    onChange={(event) => form.setData("greeting", event.target.value)}
                    error={form.errors.greeting}
                    hint={t("{:name} is replaced with the buyer’s name. Other details cannot be used here.", { name })}
                    maxLength={200}
                />
                <TextField
                    label={t("Public note under the comment")}
                    value={form.data.public}
                    onChange={(event) => form.setData("public", event.target.value)}
                    error={form.errors.public}
                    hint={t("Leave it empty to write nothing under the comment.")}
                    maxLength={200}
                />
                <Button type="submit" variant="secondary" loading={form.processing} disabled={!form.isDirty} className="sm:self-end">
                    {t("Save")}
                </Button>
            </form>
        </section>
    );
}

function AiFallback({ on, aiReplies }: { on: boolean; aiReplies: boolean }) {
    const t = useT();
    const { isOn, saving, toggle } = useOptimisticSwitch(on, () => route("settings.ai.comments.update"), (next) => ({ ai: next }));

    return (
        <section className="flex flex-col gap-3 rounded-xl bg-surface px-5 py-3.5 shadow-card">
            <fieldset disabled={saving} aria-busy={saving} className="contents">
                <Toggle
                    checked={isOn}
                    onChange={toggle}
                    label={t("Let the AI answer when no template fits")}
                    description={t("These answers count toward your monthly AI replies.")}
                />
            </fieldset>
            {!aiReplies && (
                <p className="border-t border-line pt-3 text-footnote text-pretty text-fg-2">
                    {t("This works only while the AI assistant is on.")}{" "}
                    <Link href={route("settings.ai")} className="hit-area font-semibold text-accent">
                        {t("Open AI assistant")}
                    </Link>
                </p>
            )}
        </section>
    );
}

/** Shows what a comment would get, without sending anything. */
function TryComment({ templates }: { templates: Template[] }) {
    const t = useT();
    const request = useHttp<{ comment: string }, TryResult>({ comment: "" });
    const [result, setResult] = useState<TryResult | null>(null);
    const [failed, setFailed] = useState(false);
    const samples = [...new Set(templates.filter((template) => template.isEnabled).flatMap((template) => template.examples.slice(0, 1)))].slice(0, 5);

    // An answer shown before a template changed would mislead.
    useEffect(() => {
        setResult(null);
    }, [templates]);

    const send = async (comment: string) => {
        if (comment.trim() === "" || request.processing) {
            return;
        }

        setFailed(false);
        setResult(null);
        request.transform(() => ({ comment }));

        try {
            setResult(await request.post(route("settings.ai.comments.try")));
        } catch {
            setFailed(true);
        }
    };

    const submit = (event: FormEvent) => {
        event.preventDefault();
        void send(request.data.comment);
    };

    return (
        <section className="flex flex-col gap-2.5" aria-labelledby="comment-try">
            <h2 id="comment-try" className="px-1 text-footnote font-medium text-fg-3">
                {t("Try a comment")}
            </h2>
            <div className="flex flex-col gap-4 rounded-xl bg-surface p-5 shadow-card">
                <form onSubmit={submit} className="flex items-start gap-2" noValidate>
                    <TextField
                        className="min-w-0 flex-1"
                        label={t("Comment")}
                        hideLabel
                        placeholder={t("Write a comment as a buyer")}
                        value={request.data.comment}
                        onChange={(event) => request.setData("comment", event.target.value)}
                        error={request.errors.comment}
                        maxLength={500}
                        enterKeyHint="send"
                    />
                    <Button type="submit" loading={request.processing} disabled={request.data.comment.trim() === ""} aria-label={t("Try")} className="px-3.5">
                        <Send className="size-4.5" aria-hidden="true" />
                    </Button>
                </form>

                {samples.length > 0 && (
                    <div className="flex flex-wrap gap-2">
                        {samples.map((sample) => (
                            <button
                                key={sample}
                                type="button"
                                onClick={() => {
                                    request.setData("comment", sample);
                                    void send(sample);
                                }}
                                className="pressable min-h-9 max-w-full rounded-full bg-surface-2 px-3 text-footnote font-medium break-words text-fg-2 hover:text-fg"
                            >
                                {sample}
                            </button>
                        ))}
                    </div>
                )}

                <div role="status" className="flex flex-col gap-2 empty:hidden">
                    {result &&
                        (result.kind === "ai" ? (
                            <p className="text-callout text-fg-2">{t("The AI assistant would write this answer.")}</p>
                        ) : result.kind === "team" || result.text === null ? (
                            <p className="text-callout text-fg-2">{t("No automatic answer: your team would see this comment.")}</p>
                        ) : (
                            <>
                                <Bubble>{result.text}</Bubble>
                                {result.titles.length > 0 && <p className="px-1 text-footnote break-words text-fg-3">{t("Template used: :names", { names: result.titles.join(", ") })}</p>}
                            </>
                        ))}
                    {failed && !request.errors.comment && <p className="text-footnote text-danger">{t("Could not check the comment. Try again in a moment.")}</p>}
                </div>
            </div>
        </section>
    );
}
