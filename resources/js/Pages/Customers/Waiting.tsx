import { Link, router, useRemember } from "@inertiajs/react";
import { BellRing, ChevronDown, Package, PackagePlus } from "lucide-react";
import { Page } from "@/Components/Page";
import { PageHeader } from "@/Components/PageHeader";
import { SectionTabs } from "@/Components/SectionTabs";
import {
    WaitingList,
    type WaitingBuyer,
} from "@/Components/products/ProductExtras";
import { LinkButton } from "@/Components/ui/Button";
import { EmptyState } from "@/Components/ui/EmptyState";
import { SegmentedControl } from "@/Components/ui/SegmentedControl";
import { cn } from "@/lib/cn";
import { useT } from "@/lib/i18n";

type Filter = "all" | "soldout" | "back";

interface Group {
    id: number;
    name: string;
    imageUrl: string | null;
    editUrl: string;
    /** Buyers, counted once however many sizes they asked for. */
    people: number;
    waiting: WaitingBuyer[];
}

interface Props {
    filter: Filter;
    groups: Group[];
    counts: Record<Filter, number>;
}

/**
 * Everyone who asked for a sold-out size, by product: so the owner knows who to reach when it is back, also where the
 * assistant is not allowed to message them.
 */
export default function Waiting({ filter, groups, counts }: Props) {
    const t = useT();
    // Remembered, so coming back from a buyer's chat finds the same products open.
    const [open, setOpen] = useRemember<number[]>([], "waiting-open");

    const show = (next: Filter) =>
        router.get(
            route("customers.waiting"),
            next === "all" ? {} : { show: next },
            { preserveState: true, preserveScroll: true, replace: true },
        );

    const toggle = (id: number) =>
        setOpen(
            open.includes(id)
                ? open.filter((other) => other !== id)
                : [...open, id],
        );

    return (
        <Page>
            <PageHeader title={t("Customers")} />
            <SectionTabs section="customers" />

            <p className="mb-5 max-w-2xl text-callout text-pretty text-fg-2">
                {t(
                    "Buyers who asked for a sold-out size. When it is back, the AI assistant messages the ones Meta allows it to (within a day of their last message, in the daytime). Message or call the rest before they buy elsewhere.",
                )}
            </p>

            <SegmentedControl
                className="mb-5"
                label={t("Show")}
                value={filter}
                onChange={show}
                options={[
                    { value: "all", label: `${t("All")} · ${counts.all}` },
                    {
                        value: "soldout",
                        label: `${t("Still sold out")} · ${counts.soldout}`,
                    },
                    {
                        value: "back",
                        label: `${t("In stock")} · ${counts.back}`,
                    },
                ]}
            />

            {groups.length === 0 ? (
                <EmptyState
                    icon={<BellRing />}
                    title={
                        filter === "back"
                            ? t("Nothing they asked for is back yet")
                            : t("Nobody is waiting")
                    }
                    description={t(
                        "When a buyer asks for a size that is sold out, they are listed here. When it is back, the AI assistant tells them and asks if they want to order it.",
                    )}
                />
            ) : (
                <div className="grid grid-cols-1 items-start gap-3 lg:grid-cols-2">
                    {[0, 1].map((column) => (
                        <div
                            key={column}
                            className="contents lg:flex lg:flex-col lg:gap-3"
                        >
                            {groups.map(
                                (group, index) =>
                                    index % 2 === column && (
                                        <ProductCard
                                            key={group.id}
                                            group={group}
                                            order={index}
                                            isOpen={open.includes(group.id)}
                                            onToggle={() => toggle(group.id)}
                                        />
                                    ),
                            )}
                        </div>
                    ))}
                </div>
            )}
        </Page>
    );
}

const needsTeam = (entry: WaitingBuyer) =>
    entry.status === "send" || entry.status === "call";

/**
 * One product with how many people wait for it; pressing it opens who they are.
 */
function ProductCard({
    group,
    order,
    isOpen,
    onToggle,
}: {
    group: Group;
    /** Position in the list, kept on phones where the two columns become one. */
    order: number;
    isOpen: boolean;
    onToggle: () => void;
}) {
    const t = useT();
    const panelId = `waiting-${group.id}`;
    const variants = [
        ...new Set(group.waiting.map((entry) => entry.variant).filter(Boolean)),
    ];
    const toMessage = group.waiting.filter(needsTeam).length;
    const sentByAssistant = group.waiting.filter(
        (entry) => entry.toldByAssistant,
    ).length;
    // Who the owner has to act on first, then what is taken care of.
    const sections = [
        {
            title: t("The AI cannot text them: message or call them"),
            entries: group.waiting.filter(needsTeam),
        },
        {
            title: t("The AI will text them"),
            entries: group.waiting.filter((entry) => entry.status === "queued"),
        },
        {
            title: t("The AI already sent the message"),
            entries: group.waiting.filter((entry) => entry.toldByAssistant),
        },
        {
            title: t("Told by your team"),
            entries: group.waiting.filter(
                (entry) => entry.status === "told" && !entry.toldByAssistant,
            ),
        },
        {
            title: t("Not interested"),
            entries: group.waiting.filter(
                (entry) => entry.status === "skipped",
            ),
        },
        {
            title: t("Still sold out"),
            entries: group.waiting.filter((entry) => entry.status === "waiting"),
        },
    ].filter((section) => section.entries.length > 0);
    const onlySoldOut = group.waiting.every(
        (entry) => entry.status === "waiting",
    );

    return (
        <section
            style={{ order }}
            className="overflow-hidden rounded-xl bg-surface shadow-card"
        >
            <h2>
                <button
                    type="button"
                    onClick={onToggle}
                    aria-expanded={isOpen}
                    aria-controls={panelId}
                    className="flex w-full items-center gap-3 p-4 text-left transition-colors duration-100 hover:bg-surface-2/60 active:bg-surface-2"
                >
                    <span className="flex size-14 shrink-0 items-center justify-center overflow-hidden rounded-lg bg-surface-2 text-fg-3">
                        {group.imageUrl ? (
                            <img
                                src={group.imageUrl}
                                alt=""
                                className="size-full object-cover"
                                loading="lazy"
                            />
                        ) : (
                            <Package className="size-6" aria-hidden="true" />
                        )}
                    </span>
                    <span className="flex min-w-0 flex-1 flex-col items-start gap-1">
                        <span className="text-headline text-pretty text-fg">
                            {group.name}
                        </span>
                        {variants.length > 0 && (
                            <span className="line-clamp-2 text-footnote text-fg-3">
                                {variants.join(", ")}
                            </span>
                        )}
                        {(toMessage > 0 || sentByAssistant > 0) && (
                            <span className="flex flex-wrap gap-1.5">
                                {toMessage > 0 && (
                                    <span className="rounded-full bg-warning-soft px-2.5 py-0.5 text-caption font-semibold text-warning">
                                        {t("To message: :count", {
                                            count: toMessage,
                                        })}
                                    </span>
                                )}
                                {sentByAssistant > 0 && (
                                    <span className="rounded-full bg-success-soft px-2.5 py-0.5 text-caption font-semibold text-success">
                                        {t("AI sent: :count", {
                                            count: sentByAssistant,
                                        })}
                                    </span>
                                )}
                            </span>
                        )}
                    </span>
                    <span className="flex shrink-0 flex-col items-center">
                        <span className="text-title text-fg tabular-nums">
                            {group.people}
                        </span>
                        <span className="text-caption text-fg-3">
                            {t("waiting")}
                        </span>
                    </span>
                    <ChevronDown
                        className={cn(
                            "size-5 shrink-0 text-fg-3 transition-transform duration-200 ease-out-strong motion-reduce:transition-none",
                            isOpen && "rotate-180",
                        )}
                        aria-hidden="true"
                    />
                </button>
            </h2>
            <div
                id={panelId}
                inert={!isOpen}
                className={cn(
                    "grid transition-[grid-template-rows,opacity] duration-200 ease-out-strong motion-reduce:transition-none",
                    isOpen
                        ? "grid-rows-[1fr] opacity-100"
                        : "grid-rows-[0fr] opacity-0",
                )}
            >
                <div className="min-h-0 overflow-hidden">
                    <div className="flex flex-col gap-3 px-4 pb-4">
                        {onlySoldOut ? (
                            <WaitingList waiting={group.waiting} />
                        ) : (
                            sections.map((section) => (
                                <div
                                    key={section.title}
                                    className="flex flex-col gap-1.5"
                                >
                                    <h3 className="px-1 text-footnote font-semibold text-pretty text-fg-2">
                                        {section.title} ·{" "}
                                        {section.entries.length}
                                    </h3>
                                    <WaitingList waiting={section.entries} />
                                </div>
                            ))
                        )}
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <LinkButton
                                href={`${group.editUrl}#stock`}
                                icon={<PackagePlus className="size-4.5" />}
                            >
                                {t("Add stock")}
                            </LinkButton>
                            <Link
                                href={group.editUrl}
                                className="rounded-lg px-2 py-2 text-footnote font-semibold text-fg-2 hover:text-fg"
                            >
                                {t("Open product")}
                            </Link>
                        </div>
                    </div>
                </div>
            </div>
        </section>
    );
}
