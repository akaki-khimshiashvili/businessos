import { useForm } from "@inertiajs/react";
import { Panel, Pill } from "@/Components/admin/shared";
import { Button } from "@/Components/ui/Button";
import { TextArea } from "@/Components/ui/TextArea";

export interface Proposal {
    open: boolean;
    decision: "approved" | "declined" | null;
    decidedBy: string | null;
    /** "proposed" is null when the clinic left the language empty: its patients get the standard message. */
    languages: { locale: string; now: string; proposed: string | null; question: string }[];
}

const LANGUAGES: Record<string, string> = { ka: "Georgian", en: "English", ru: "Russian" };

/**
 * A clinic wants its first message to patients to say something else: what they read now, what they would read, and the
 * decision. Nothing changes for patients before "Approve".
 */
export function FirstMessageProposal({ requestId, proposal }: { requestId: number; proposal: Proposal }) {
    const form = useForm<{ approve: boolean; reply: string }>({ approve: true, reply: "" });

    const decide = (approve: boolean) => {
        form.transform((data) => ({ ...data, approve }));
        form.post(route("admin.requests.decide", requestId), { preserveScroll: true });
    };

    return (
        <Panel title="First message to patients">
            <ul className="flex flex-col gap-5">
                {proposal.languages.map((language) => (
                    <li key={language.locale} className="flex flex-col gap-2">
                        <span className="text-footnote font-semibold text-fg">{LANGUAGES[language.locale] ?? language.locale}</span>
                        <div className="grid grid-cols-1 gap-3 md:grid-cols-2">
                            {proposal.open && <Version label="Patients read now" text={language.now} />}
                            {language.proposed !== null ? (
                                <Version label="The clinic wants" text={language.proposed} question={language.question} highlighted />
                            ) : (
                                <Version label="The clinic wants" text="Left empty: the standard message." />
                            )}
                        </div>
                    </li>
                ))}
            </ul>

            {proposal.open ? (
                <>
                    <TextArea
                        label="Message to the clinic (needed when you decline)"
                        rows={3}
                        maxLength={5000}
                        value={form.data.reply}
                        onChange={(event) => form.setData("reply", event.target.value)}
                        error={form.errors.reply}
                        placeholder="Write in the clinic's language (usually Georgian)."
                    />
                    <div className="flex flex-wrap gap-2">
                        <Button loading={form.processing} onClick={() => decide(true)}>
                            Approve
                        </Button>
                        <Button variant="secondary" disabled={form.processing || form.data.reply.trim() === ""} onClick={() => decide(false)}>
                            Decline
                        </Button>
                    </div>
                </>
            ) : (
                <p className="flex flex-wrap items-center gap-2 text-footnote text-fg-2">
                    <Pill tone={proposal.decision === "approved" ? "success" : "neutral"}>{proposal.decision === "approved" ? "Approved" : proposal.decision === "declined" ? "Declined" : "Closed without a decision"}</Pill>
                    {proposal.decidedBy}
                </p>
            )}
        </Panel>
    );
}

function Version({ label, text, question, highlighted = false }: { label: string; text: string; question?: string; highlighted?: boolean }) {
    return (
        <div className="flex flex-col gap-1">
            <span className="px-1 text-caption text-fg-3">{label}</span>
            <div className={`flex flex-col gap-2 rounded-xl px-4 py-2.5 text-callout ${highlighted ? "bg-accent-soft" : "bg-surface-2"}`}>
                <p className="wrap-anywhere whitespace-pre-line text-fg">{text}</p>
                {question && <p className="text-footnote wrap-anywhere text-fg-2">{question}</p>}
            </div>
        </div>
    );
}
