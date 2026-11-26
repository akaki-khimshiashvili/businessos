import { Head, Link, useForm } from "@inertiajs/react";
import { ChevronLeft } from "lucide-react";
import type { FormEvent } from "react";
import { Panel, Pill } from "@/Components/admin/shared";
import { Button } from "@/Components/ui/Button";
import { TextArea } from "@/Components/ui/TextArea";
import { cn } from "@/lib/cn";
import { CATEGORY_ICONS, STATUS_META, type RequestRow, type RequestStatus } from "./Requests";

interface Props {
    request: RequestRow & {
        message: string;
        pageUrl: string | null;
        device: string | null;
        reply: string | null;
        repliedBy: string | null;
        repliedAt: string | null;
        internalNote: string | null;
    };
    history: RequestRow[];
    statuses: { id: RequestStatus; label: string }[];
}

/**
 * One request: what the shop wrote and where they were, an answer the shop will see (they are notified), the state,
 * and a private note for the team.
 */
export default function AdminRequestShow({ request, history, statuses }: Props) {
    const Icon = CATEGORY_ICONS[request.category];
    const form = useForm({ status: request.status, reply: request.reply ?? "", internal_note: request.internalNote ?? "" });
    const replyChanged = form.data.reply.trim() !== "" && form.data.reply.trim() !== (request.reply ?? "").trim();

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.put(route("admin.requests.update", request.id), { preserveScroll: true });
    };

    return (
        <div className="flex flex-col gap-5">
            <Head title={`${request.subject} · Console`} />
            <header className="flex flex-col gap-2">
                <Link href={route("admin.requests")} className="flex w-fit items-center gap-1 text-callout font-medium text-accent hover:opacity-80">
                    <ChevronLeft className="size-4.5" /> Requests
                </Link>
                <div className="flex flex-wrap items-center gap-2.5">
                    <Icon className="size-5 text-fg-3" />
                    <h1 className="text-title break-words text-fg">{request.subject}</h1>
                    <Pill tone={STATUS_META[request.status].tone}>{STATUS_META[request.status].label}</Pill>
                </div>
                <p className="text-footnote text-fg-2">
                    {request.categoryLabel} ·{" "}
                    {request.shop ? (
                        <Link href={route("admin.shops.show", request.shop.id)} className="font-semibold text-accent hover:opacity-80">
                            {request.shop.name}
                        </Link>
                    ) : (
                        "Deleted shop"
                    )}{" "}
                    · {request.author ? `${request.author.name} (${request.author.email})` : "unknown sender"} · {request.createdAt}
                </p>
            </header>

            <div className="grid grid-cols-1 gap-4 lg:grid-cols-[minmax(0,1fr)_20rem] lg:items-start">
                <div className="flex flex-col gap-4">
                    <Panel title="Message">
                        <p className="text-callout whitespace-pre-wrap text-fg">{request.message}</p>
                        {(request.pageUrl || request.device) && (
                            <dl className="flex flex-col gap-1 border-t border-separator pt-3 text-caption">
                                {request.pageUrl && (
                                    <div className="flex gap-2">
                                        <dt className="w-16 shrink-0 text-fg-3">Came from</dt>
                                        <dd className="font-mono break-all text-fg-2">{request.pageUrl}</dd>
                                    </div>
                                )}
                                {request.device && (
                                    <div className="flex gap-2">
                                        <dt className="w-16 shrink-0 text-fg-3">Device</dt>
                                        <dd className="break-all text-fg-2">{request.device}</dd>
                                    </div>
                                )}
                            </dl>
                        )}
                    </Panel>

                    <form onSubmit={submit}>
                        <Panel title="Answer">
                            <TextArea
                                label="Reply to the shop (they see this in their app and get notified)"
                                rows={6}
                                maxLength={5000}
                                value={form.data.reply}
                                onChange={(event) => form.setData("reply", event.target.value)}
                                error={form.errors.reply}
                                placeholder="Write in the shop's language (usually Georgian)."
                            />
                            {request.repliedAt && <p className="-mt-2 text-caption text-fg-3">Last answered {request.repliedAt} by {request.repliedBy}</p>}

                            <div className="flex flex-col gap-1.5">
                                <span className="px-1 text-footnote font-medium text-fg-2">State</span>
                                <div role="radiogroup" aria-label="State" className="flex flex-wrap gap-1.5">
                                    {statuses.map((status) => (
                                        <button
                                            key={status.id}
                                            type="button"
                                            role="radio"
                                            aria-checked={form.data.status === status.id}
                                            onClick={() => form.setData("status", status.id)}
                                            className={cn(
                                                "h-8 rounded-lg px-3 text-footnote font-semibold transition-colors duration-100",
                                                form.data.status === status.id ? "bg-fg text-canvas" : "border border-separator text-fg-2 hover:text-fg",
                                            )}
                                        >
                                            {STATUS_META[status.id].label}
                                            <span className="ml-1 font-normal opacity-70">({status.label})</span>
                                        </button>
                                    ))}
                                </div>
                                <p className="px-1 text-caption text-fg-3">In brackets: what the shop sees.</p>
                            </div>

                            <TextArea
                                label="Internal note (only the team sees this)"
                                rows={3}
                                maxLength={5000}
                                value={form.data.internal_note}
                                onChange={(event) => form.setData("internal_note", event.target.value)}
                                error={form.errors.internal_note}
                            />

                            <Button type="submit" loading={form.processing} disabled={!form.isDirty}>
                                {replyChanged ? "Send answer and save" : "Save"}
                            </Button>
                        </Panel>
                    </form>
                </div>

                <Panel title="Earlier from this shop">
                    {history.length === 0 ? (
                        <p className="text-footnote text-fg-3">This is their first request.</p>
                    ) : (
                        <ul className="flex flex-col gap-2.5">
                            {history.map((item) => (
                                <li key={item.id}>
                                    <Link href={route("admin.requests.show", item.id)} className="flex flex-col gap-0.5 hover:opacity-80">
                                        <span className="truncate text-footnote font-semibold text-fg">{item.subject}</span>
                                        <span className="flex items-center gap-2 text-caption text-fg-3">
                                            <Pill tone={STATUS_META[item.status].tone}>{STATUS_META[item.status].label}</Pill>
                                            {item.ago}
                                        </span>
                                    </Link>
                                </li>
                            ))}
                        </ul>
                    )}
                </Panel>
            </div>
        </div>
    );
}
