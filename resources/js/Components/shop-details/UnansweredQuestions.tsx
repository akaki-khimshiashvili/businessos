import { Link, router, useForm } from "@inertiajs/react";
import { useState, type FormEvent } from "react";
import { Card } from "@/Components/shop-details/Card";
import { Button } from "@/Components/ui/Button";
import { TextArea } from "@/Components/ui/TextArea";
import { TextField } from "@/Components/ui/TextField";
import { useT } from "@/lib/i18n";

export interface UnansweredQuestion {
    id: number;
    /** The buyer's own words. */
    question: string;
    /** Null once the chat is deleted. */
    chatId: number | null;
    date: string;
}

type FaqItem = { question: string; answer: string };

/** Shown before "Show all": enough to work through without pushing the shop's details far down. */
const SHOWN_AT_FIRST = 3;

/** Buyers' questions the assistant could not answer. An answer joins the common questions; `onAnswered` gets the new list. */
export function UnansweredQuestions({ questions, onAnswered }: { questions: UnansweredQuestion[]; onAnswered: (faqItems: FaqItem[]) => void }) {
    const t = useT();
    const [all, setAll] = useState(false);

    return (
        <Card id="unanswered" title={t("Questions the assistant could not answer")} description={t("Write the answer once: it joins your common questions and the assistant uses it from then on.")}>
            <ul className="flex flex-col gap-3">
                {(all ? questions : questions.slice(0, SHOWN_AT_FIRST)).map((question) => (
                    <QuestionItem key={question.id} question={question} onAnswered={onAnswered} />
                ))}
            </ul>
            {!all && questions.length > SHOWN_AT_FIRST && (
                <button type="button" onClick={() => setAll(true)} className="pressable flex h-10 w-fit items-center rounded-lg px-2 text-callout font-medium text-accent hover:bg-surface-2">
                    {t("Show all (:count)", { count: questions.length })}
                </button>
            )}
        </Card>
    );
}

function QuestionItem({ question, onAnswered }: { question: UnansweredQuestion; onAnswered: (faqItems: FaqItem[]) => void }) {
    const t = useT();
    // Its own form: saving an answer leaves what is being typed elsewhere on the page alone.
    const form = useForm({ question: question.question.slice(0, 200), answer: "" });
    const [dismissing, setDismissing] = useState(false);

    const save = (event: FormEvent) => {
        event.preventDefault();
        form.post(route("settings.shop.questions.answer", question.id), {
            preserveState: true,
            preserveScroll: true,
            onSuccess: (page) => onAnswered((page.props as unknown as { details: { faqItems: FaqItem[] } }).details.faqItems),
        });
    };

    const dismiss = () => {
        router.delete(route("settings.shop.questions.destroy", question.id), {
            preserveState: true,
            preserveScroll: true,
            onStart: () => setDismissing(true),
            onFinish: () => setDismissing(false),
        });
    };

    return (
        <li>
            <form onSubmit={save} className="glass-well flex flex-col gap-3 rounded-xl p-3 sm:p-4" noValidate>
                <div className="flex flex-col gap-1 px-1">
                    <p className="text-callout break-words whitespace-pre-line text-fg">“{question.question}”</p>
                    <p className="flex flex-wrap items-center gap-x-3 text-caption text-fg-3">
                        <span>{question.date}</span>
                        {question.chatId !== null && (
                            <Link href={route("inbox.show", question.chatId)} className="hit-area font-semibold text-accent hover:underline">
                                {t("Open the chat")}
                            </Link>
                        )}
                    </p>
                </div>
                <TextField label={t("Question")} value={form.data.question} maxLength={200} onChange={(e) => form.setData("question", e.target.value)} error={form.errors.question} />
                <TextArea label={t("Answer")} rows={2} value={form.data.answer} maxLength={1000} onChange={(e) => form.setData("answer", e.target.value)} error={form.errors.answer} />
                <div className="flex flex-wrap items-center gap-2.5">
                    <Button type="submit" size="sm" loading={form.processing} disabled={form.data.question.trim() === "" || form.data.answer.trim() === ""}>
                        {t("Save answer")}
                    </Button>
                    <Button variant="ghost" size="sm" onClick={dismiss} loading={dismissing}>
                        {t("Dismiss")}
                    </Button>
                </div>
            </form>
        </li>
    );
}
