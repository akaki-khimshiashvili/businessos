import { InfiniteScroll } from "@inertiajs/react";
import { Spinner } from "@/Components/ui/Spinner";
import { cn } from "@/lib/cn";
import { useT } from "@/lib/i18n";

type EventType = "joined" | "warm" | "hot" | "not_a_lead" | "client" | "back_to_lead" | "blacklisted" | "unblacklisted";

export interface HistoryEvent {
    id: number;
    type: EventType;
    label: string;
    detail: string | null;
    /** Who on the team did it; null when it happened by itself. */
    by: string | null;
    date: string;
}

const DOTS: Record<EventType, string> = {
    joined: "bg-fg-3",
    warm: "bg-warning",
    hot: "bg-danger",
    not_a_lead: "bg-fg-3",
    client: "bg-success",
    back_to_lead: "bg-fg-3",
    blacklisted: "bg-fg",
    unblacklisted: "bg-fg-3",
};

/** A person's history, newest first: how good a lead they were and why, when they became a client. Older lines load on scroll. */
export function CustomerHistory({ history }: { history: { data: HistoryEvent[] } }) {
    const t = useT();

    if (history.data.length === 0) {
        return null;
    }

    return (
        <section className="flex flex-col gap-2">
            <h2 className="px-4 text-footnote font-semibold text-fg-2">{t("History")}</h2>
            <div data-history-scroll className="max-h-[28rem] overflow-y-auto rounded-xl bg-surface px-4 py-4 shadow-card">
                <InfiniteScroll
                    data="history"
                    onlyNext
                    preserveUrl
                    itemsElement="#customer-history"
                    loading={
                        <div className="flex justify-center pt-4">
                            <Spinner className="size-5 text-fg-3" />
                        </div>
                    }
                >
                    <ol id="customer-history" className="flex flex-col">
                        {history.data.map((event) => (
                            <li key={event.id} className="group relative flex gap-3 pb-4 last:pb-0">
                                <span aria-hidden="true" className="absolute top-4 bottom-0 left-[0.3125rem] w-px bg-separator group-last:hidden" />
                                <span aria-hidden="true" className={cn("relative mt-1.5 size-[0.6875rem] shrink-0 rounded-full ring-4 ring-surface", DOTS[event.type])} />
                                <span className="flex min-w-0 flex-1 flex-col gap-0.5">
                                    <span className="flex flex-wrap items-baseline justify-between gap-x-3">
                                        <span className="text-callout font-semibold text-fg">{event.label}</span>
                                        <span className="text-footnote text-fg-3 tabular-nums">{event.date}</span>
                                    </span>
                                    {event.detail && <span className="text-footnote text-pretty wrap-break-word text-fg-2">{event.detail}</span>}
                                    {event.by && <span className="text-caption text-fg-3">{event.by}</span>}
                                </span>
                            </li>
                        ))}
                    </ol>
                </InfiniteScroll>
            </div>
        </section>
    );
}
