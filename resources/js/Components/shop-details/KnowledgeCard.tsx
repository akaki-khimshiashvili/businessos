import { Plus } from "lucide-react";
import { useT } from "@/lib/i18n";

/** Something a buyer may ask about, and whether the shop has told the assistant. */
export interface Topic {
    /** The field it is filled in at; its element has the id "topic-{id}". */
    id: string;
    label: string;
    known: boolean;
}

/** Brings a field into view and puts the cursor in it. */
export function showField(id: string) {
    const target = document.getElementById(id);

    if (!target) {
        return;
    }

    const calm = window.matchMedia("(prefers-reduced-motion: reduce)").matches;
    target.scrollIntoView({ behavior: calm ? "auto" : "smooth", block: "center" });
    const field = target.matches("input, textarea") ? target : target.querySelector<HTMLElement>("input, textarea");
    field?.focus({ preventScroll: true });
}

/** How much of what buyers ask the assistant can already answer, with a way to each missing fact. */
export function KnowledgeCard({ topics, onPick }: { topics: Topic[]; onPick: (id: string) => void }) {
    const t = useT();
    const known = topics.filter((topic) => topic.known).length;
    const missing = topics.filter((topic) => !topic.known);
    const title = t("Your assistant knows :known of :total", { known, total: topics.length });

    return (
        <section className="flex flex-col gap-3 rounded-xl bg-surface p-5 shadow-card sm:p-6">
            <div>
                <h2 className="text-headline text-fg tabular-nums">{title}</h2>
                <p className="mt-0.5 text-footnote text-pretty text-fg-2">
                    {missing.length > 0
                        ? t("What it does not know, it hands to your team. Tap a topic to fill it in.")
                        : t("Every topic is filled in. Keep it up to date as things change.")}
                </p>
            </div>
            <div role="progressbar" aria-label={title} aria-valuemin={0} aria-valuemax={topics.length} aria-valuenow={known} className="h-2 overflow-hidden rounded-full bg-surface-2">
                <div className="h-full rounded-full bg-accent transition-[width] duration-300 ease-out" style={{ width: `${(known / topics.length) * 100}%` }} />
            </div>
            {missing.length > 0 && (
                <ul className="flex flex-wrap gap-2">
                    {missing.map((topic) => (
                        <li key={topic.id}>
                            <button
                                type="button"
                                onClick={() => onPick(topic.id)}
                                className="pressable flex h-9 items-center gap-1 rounded-full bg-surface-2 pr-3.5 pl-2.5 text-footnote font-semibold text-fg-2 hover:text-fg"
                            >
                                <Plus className="size-3.5 shrink-0 text-accent" aria-hidden="true" />
                                {topic.label}
                            </button>
                        </li>
                    ))}
                </ul>
            )}
        </section>
    );
}
