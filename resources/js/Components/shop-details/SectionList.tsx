import { ChevronRight, type LucideIcon } from "lucide-react";
import { cn } from "@/lib/cn";
import { useT } from "@/lib/i18n";

export interface SectionItem<Id extends string> {
    id: Id;
    label: string;
    icon: LucideIcon;
    /** What is set there now ("6 ₾ · 3 places"), so most visits need no opening at all. */
    summary: string;
    /** Things waiting for an answer. */
    count?: number;
    edited: boolean;
}

/** The sections of a settings page: a full list on phones, a side column next to the open section on wide screens. */
export function SectionList<Id extends string>({ items, active, onOpen }: { items: SectionItem<Id>[]; active: Id; onOpen: (id: Id) => void }) {
    const t = useT();

    return (
        <nav aria-label={t("Sections")}>
            <ul className="overflow-hidden rounded-xl bg-surface shadow-card max-lg:divide-y max-lg:divide-line lg:flex lg:flex-col lg:gap-0.5 lg:p-1.5">
                {items.map((item) => (
                    <li key={item.id}>
                        <a
                            href={`#${item.id}`}
                            aria-current={item.id === active ? "true" : undefined}
                            onClick={(event) => {
                                if (event.metaKey || event.ctrlKey || event.shiftKey) {
                                    return;
                                }

                                event.preventDefault();
                                onOpen(item.id);
                            }}
                            className={cn(
                                "group flex min-h-15 items-center gap-3 px-4 py-2.5 transition-colors duration-150 hover:bg-surface-2/70 active:bg-surface-2 lg:min-h-0 lg:rounded-lg lg:px-3",
                                item.id === active && "lg:bg-surface-2",
                            )}
                        >
                            <item.icon
                                className={cn("size-5 shrink-0 text-fg-3 transition-colors duration-150 group-hover:text-fg", item.id === active && "lg:text-fg")}
                                strokeWidth={1.8}
                                aria-hidden="true"
                            />
                            <span className="flex min-w-0 flex-1 flex-col">
                                <span className="text-callout font-medium text-pretty text-fg lg:text-footnote lg:font-semibold">{item.label}</span>
                                <span className="text-footnote text-pretty text-fg-3 lg:text-caption">{item.summary}</span>
                            </span>
                            {item.edited && <span className="size-2 shrink-0 rounded-full bg-accent" role="img" aria-label={t("Unsaved changes")} />}
                            {Boolean(item.count) && (
                                <span className="flex h-6 min-w-6 shrink-0 items-center justify-center rounded-full bg-accent-soft px-1.5 text-caption font-semibold text-accent tabular-nums">{item.count}</span>
                            )}
                            <ChevronRight className="nudge size-4 shrink-0 text-fg-3 lg:hidden" aria-hidden="true" />
                        </a>
                    </li>
                ))}
            </ul>
        </nav>
    );
}
