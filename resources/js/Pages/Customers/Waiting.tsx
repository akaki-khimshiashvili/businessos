import { Link, router } from "@inertiajs/react";
import { BellRing, ChevronRight, Package } from "lucide-react";
import { Page } from "@/Components/Page";
import { PageHeader } from "@/Components/PageHeader";
import { SectionTabs } from "@/Components/SectionTabs";
import {
    WaitingList,
    type WaitingBuyer,
} from "@/Components/products/ProductExtras";
import { EmptyState } from "@/Components/ui/EmptyState";
import { SegmentedControl } from "@/Components/ui/SegmentedControl";
import { useT } from "@/lib/i18n";

type Filter = "all" | "soldout" | "back";

interface Group {
    id: number;
    name: string;
    imageUrl: string | null;
    editUrl: string;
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

    const show = (next: Filter) =>
        router.get(
            route("customers.waiting"),
            next === "all" ? {} : { show: next },
            { preserveState: true, preserveScroll: true, replace: true },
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
                        label: `${t("Back, to tell")} · ${counts.back}`,
                    },
                ]}
            />

            {groups.length === 0 ? (
                <EmptyState
                    icon={<BellRing />}
                    title={
                        filter === "back"
                            ? t("Nobody left to tell")
                            : t("Nobody is waiting")
                    }
                    description={t(
                        "When a buyer asks for a size that is sold out, they are listed here. When it is back, the AI assistant tells them and asks if they want to order it.",
                    )}
                />
            ) : (
                <div className="flex flex-col gap-4">
                    {groups.map((group) => (
                        <section
                            key={group.id}
                            className="flex flex-col gap-3 rounded-xl bg-surface p-4 shadow-card sm:p-5"
                        >
                            <Link
                                href={group.editUrl}
                                className="flex items-center gap-3 rounded-xl"
                            >
                                <span className="flex size-11 shrink-0 items-center justify-center overflow-hidden rounded-lg bg-surface-2 text-fg-3">
                                    {group.imageUrl ? (
                                        <img
                                            src={group.imageUrl}
                                            alt=""
                                            className="size-full object-cover"
                                            loading="lazy"
                                        />
                                    ) : (
                                        <Package
                                            className="size-5"
                                            aria-hidden="true"
                                        />
                                    )}
                                </span>
                                <span className="flex min-w-0 flex-1 flex-col">
                                    <span className="truncate text-headline text-fg">
                                        {group.name}
                                    </span>
                                    <span className="text-footnote text-fg-3">
                                        {group.waiting.length === 1
                                            ? t("1 buyer")
                                            : t(":count buyers", {
                                                  count: group.waiting.length,
                                              })}
                                    </span>
                                </span>
                                <ChevronRight
                                    className="size-4 shrink-0 text-fg-3"
                                    aria-hidden="true"
                                />
                            </Link>
                            <WaitingList waiting={group.waiting} />
                        </section>
                    ))}
                </div>
            )}
        </Page>
    );
}
