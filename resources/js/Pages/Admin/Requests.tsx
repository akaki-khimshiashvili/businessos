import { Head, Link, router } from "@inertiajs/react";
import { Bug, ChevronRight, CreditCard, Inbox, LifeBuoy, Lightbulb, MessageCircle, MessageSquareReply, type LucideIcon } from "lucide-react";
import { Pager, Panel, Pill, plural, type Paginated } from "@/Components/admin/shared";
import { SearchField } from "@/Components/SearchField";
import { cn } from "@/lib/cn";

export type RequestCategory = "help" | "bug" | "feature" | "billing" | "other";
export type RequestStatus = "new" | "in_progress" | "done" | "declined";

export interface RequestRow {
    id: number;
    category: RequestCategory;
    categoryLabel: string;
    subject: string;
    preview: string;
    status: RequestStatus;
    shop: { id: number; name: string } | null;
    author: { name: string; email: string } | null;
    replied: boolean;
    createdAt: string;
    ago: string;
}

interface Props {
    requests: Paginated<RequestRow>;
    filters: { category: RequestCategory | null; status: string; sort: "newest" | "oldest" | "updated"; q: string | null };
    categories: { id: RequestCategory; label: string; open: number }[];
    counts: { new: number; open: number };
}

export const CATEGORY_ICONS: Record<RequestCategory, LucideIcon> = { help: LifeBuoy, bug: Bug, feature: Lightbulb, billing: CreditCard, other: MessageCircle };

export const STATUS_META: Record<RequestStatus, { label: string; tone: "danger" | "accent" | "success" | "neutral" }> = {
    new: { label: "New", tone: "danger" },
    in_progress: { label: "In progress", tone: "accent" },
    done: { label: "Done", tone: "success" },
    declined: { label: "Declined", tone: "neutral" },
};

const STATUSES = [
    { value: "open", label: "Open" },
    { value: "new", label: "New" },
    { value: "in_progress", label: "In progress" },
    { value: "done", label: "Done" },
    { value: "declined", label: "Declined" },
    { value: "all", label: "All" },
];

/**
 * Requests from shops, sorted into categories (help, problems, ideas, billing, other). Open ones first by default;
 * the counts on the category tabs are what is still open in each.
 */
export default function AdminRequests({ requests, filters, categories, counts }: Props) {
    const visit = (next: Partial<Props["filters"]>) => router.get(route("admin.requests"), { ...filters, ...next }, { preserveState: true, preserveScroll: true, replace: true });

    return (
        <div className="flex flex-col gap-5">
            <Head title="Requests · Console" />
            <header className="flex flex-col gap-1">
                <h1 className="text-large-title text-fg">Requests</h1>
                <p className="text-callout text-fg-2">
                    Help, problems and ideas sent by shops. {counts.new > 0 ? <span className="font-semibold text-danger">{plural(counts.new, "new request")}</span> : "No new requests"} · {counts.open} open.
                </p>
            </header>

            {/* Category tabs: what each kind of message needs is different (answer, fix, consider). */}
            <nav className="no-scrollbar -mx-1 flex gap-1.5 overflow-x-auto px-1" aria-label="Category">
                <CategoryTab active={filters.category === null} onClick={() => visit({ category: null })} icon={Inbox} label="All" count={counts.open} />
                {categories.map((category) => (
                    <CategoryTab key={category.id} active={filters.category === category.id} onClick={() => visit({ category: category.id })} icon={CATEGORY_ICONS[category.id]} label={category.label} count={category.open} />
                ))}
            </nav>

            <div className="flex flex-col gap-3 rounded-lg border border-separator bg-surface p-3 lg:flex-row lg:items-center">
                <div role="radiogroup" aria-label="State" className="flex h-9 shrink-0 overflow-x-auto rounded-lg bg-surface-2 p-0.5">
                    {STATUSES.map((status) => (
                        <button
                            key={status.value}
                            type="button"
                            role="radio"
                            aria-checked={filters.status === status.value}
                            onClick={() => visit({ status: status.value })}
                            className={cn(
                                "rounded-md px-2.5 text-footnote font-medium whitespace-nowrap transition-colors duration-100",
                                filters.status === status.value ? "bg-surface font-semibold text-fg shadow-[0_1px_2px_rgb(0_0_0/0.08)]" : "text-fg-2 hover:text-fg",
                            )}
                        >
                            {status.label}
                        </button>
                    ))}
                </div>
                <select aria-label="Sort" value={filters.sort} onChange={(event) => visit({ sort: event.target.value as Props["filters"]["sort"] })} className="h-9 rounded-lg border border-separator bg-surface px-2.5 text-footnote text-fg">
                    <option value="newest">Newest first</option>
                    <option value="oldest">Oldest first</option>
                    <option value="updated">Recently updated</option>
                </select>
                <SearchField value={filters.q ?? ""} onSearch={(q) => visit({ q: q || null })} placeholder="Subject, message or shop" className="lg:ml-auto lg:w-72" />
            </div>

            <Panel title={plural(requests.total, "request")}>
                {requests.data.length === 0 ? (
                    <p className="text-callout text-fg-3">No requests here.</p>
                ) : (
                    <ul className="-mx-4 divide-y divide-separator border-y border-separator sm:-mx-5">
                        {requests.data.map((request) => (
                            <RequestItem key={request.id} request={request} />
                        ))}
                    </ul>
                )}
                <Pager page={requests} />
            </Panel>
        </div>
    );
}

function CategoryTab({ active, onClick, icon: Icon, label, count }: { active: boolean; onClick: () => void; icon: LucideIcon; label: string; count: number }) {
    return (
        <button
            type="button"
            aria-pressed={active}
            onClick={onClick}
            className={cn(
                "flex h-9 shrink-0 items-center gap-2 rounded-lg px-3 text-footnote font-semibold transition-colors duration-100",
                active ? "bg-fg text-canvas" : "border border-separator bg-surface text-fg-2 hover:text-fg",
            )}
        >
            <Icon className="size-4" />
            {label}
            {count > 0 && <span className={cn("rounded px-1.5 text-caption tabular-nums", active ? "bg-canvas/20" : "bg-surface-2 text-fg")}>{count}</span>}
        </button>
    );
}

function RequestItem({ request }: { request: RequestRow }) {
    const Icon = CATEGORY_ICONS[request.category];
    const status = STATUS_META[request.status];

    return (
        <li>
            <Link href={route("admin.requests.show", request.id)} className="group flex items-start gap-3 px-4 py-3 transition-colors duration-100 hover:bg-surface-2/60 sm:px-5">
                <Icon className="mt-0.5 size-4.5 shrink-0 text-fg-3" aria-label={request.categoryLabel} />
                <div className="min-w-0 flex-1">
                    <p className={cn("truncate text-callout text-fg", request.status === "new" ? "font-semibold" : "font-medium")}>{request.subject}</p>
                    <p className="line-clamp-1 text-footnote text-fg-2">{request.preview}</p>
                    <p className="text-caption text-fg-3">
                        {request.shop?.name ?? "Deleted shop"} · {request.author?.email ?? "unknown"} · {request.ago}
                    </p>
                </div>
                <div className="flex shrink-0 flex-col items-end gap-1">
                    <Pill tone={status.tone}>{status.label}</Pill>
                    {request.replied && (
                        <span className="flex items-center gap-1 text-caption text-fg-3">
                            <MessageSquareReply className="size-3.5" /> Answered
                        </span>
                    )}
                </div>
                <ChevronRight className="mt-0.5 size-4 shrink-0 text-fg-3 transition-transform duration-150 group-hover:translate-x-0.5" />
            </Link>
        </li>
    );
}
