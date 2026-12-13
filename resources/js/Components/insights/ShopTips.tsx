import { Link } from "@inertiajs/react";
import { ChevronRight } from "lucide-react";
import { LinkButton } from "@/Components/ui/Button";
import { cn } from "@/lib/cn";
import { useT } from "@/lib/i18n";
import { ProductThumb } from "@/Pages/Products/Index";

export interface ProductTip {
    type: "asked" | "returns" | "unsold" | "best";
    id: number;
    name: string;
    imageUrl: string | null;
    asked: number | null;
    bought: number | null;
    sold: number | null;
    returned: number | null;
    days: number | null;
}

export interface Tips {
    products: ProductTip[];
    waiting: {
        count: number;
        people: {
            chatId: number;
            name: string | null;
            product: string | null;
            day: string;
        }[];
    };
    slipping: number;
    loyal: number;
}

/** What to do about the shop's products and buyers: a few things, each with the number behind it and one button. */
export function ShopTips({ tips }: { tips: Tips }) {
    const t = useT();
    const hasPeople =
        tips.waiting.count > 0 || tips.slipping > 0 || tips.loyal > 0;

    if (tips.products.length === 0 && !hasPeople) {
        return (
            <div className="rounded-xl bg-surface px-5 py-10 text-center shadow-card">
                <p className="text-headline text-fg">{t("No tips yet")}</p>
                <p className="mx-auto mt-1.5 max-w-sm text-callout text-pretty text-fg-2">
                    {t(
                        "They appear here once buyers write to you and orders come in.",
                    )}
                </p>
            </div>
        );
    }

    return (
        <div
            className={cn(
                "grid items-start gap-8",
                tips.products.length > 0 && hasPeople
                    ? "lg:grid-cols-[minmax(0,7fr)_minmax(0,5fr)]"
                    : "max-w-2xl",
            )}
        >
            {tips.products.length > 0 && (
                <section aria-labelledby="product-tips">
                    <h2
                        id="product-tips"
                        className="mb-3 text-title text-balance text-fg"
                    >
                        {t("Your products")}
                    </h2>
                    <ul className="divide-y divide-separator overflow-hidden rounded-xl bg-surface shadow-card">
                        {tips.products.map((tip) => (
                            <ProductCard key={tip.id} tip={tip} />
                        ))}
                    </ul>
                </section>
            )}

            {hasPeople && <People tips={tips} />}
        </div>
    );
}

/** One product: what to do, what shows it, and the button that does it. */
function ProductCard({ tip }: { tip: ProductTip }) {
    const t = useT();
    const copy = {
        asked: {
            title: t("People ask, few buy"),
            advice: t("Post it with the price and sizes in the text."),
            action: t("Make a post"),
            href: route("posts.create", { product: tip.id }),
        },
        unsold: {
            title: t("Not selling"),
            advice: t("Give it a discount and tell your followers."),
            action: t("Add a discount"),
            href: route("sales.create", { product: tip.id }),
        },
        returns: {
            title: t("Often sent back"),
            advice: t("Check the photo, sizes and description."),
            action: t("Edit the product"),
            href: route("products.edit", tip.id),
        },
        best: {
            title: t("Your best seller"),
            advice: t("Show it again: it is what people buy."),
            action: t("Make a post"),
            href: route("posts.create", { product: tip.id }),
        },
    }[tip.type];

    return (
        <li className="flex gap-4 p-4 sm:p-5">
            <ProductThumb
                url={tip.imageUrl}
                name={tip.name}
                className="size-24 shrink-0 self-start rounded-lg sm:size-32"
            />
            <div className="flex min-w-0 flex-1 flex-col items-start gap-2">
                <div>
                    <h3 className="text-headline text-pretty text-fg">
                        {copy.title}
                    </h3>
                    <p className="text-footnote text-pretty text-fg-2">
                        {tip.name}
                    </p>
                </div>
                <Proof tip={tip} />
                <p className="text-footnote text-pretty text-fg-2">
                    {copy.advice}
                </p>
                <LinkButton href={copy.href} size="sm" variant="secondary">
                    {copy.action}
                </LinkButton>
            </div>
        </li>
    );
}

/** The number behind a tip; where two numbers are compared, two bars on the same scale. */
function Proof({ tip }: { tip: ProductTip }) {
    const t = useT();

    if (tip.type === "asked" || tip.type === "returns") {
        const asked = tip.type === "asked";
        const whole = (asked ? tip.asked : tip.sold) ?? 0;
        const part = (asked ? tip.bought : tip.returned) ?? 0;
        const rows = [
            { label: asked ? t("Asked") : t("Sent out"), value: whole },
            { label: asked ? t("Bought") : t("Came back"), value: part },
        ];

        return (
            <dl className="grid w-full grid-cols-[auto_minmax(0,1fr)_auto] items-center gap-x-2.5 gap-y-1 text-caption text-fg-2">
                {rows.map((row, index) => (
                    <div key={row.label} className="contents">
                        <dt>{row.label}</dt>
                        <div aria-hidden="true" className="h-2">
                            <div
                                className={
                                    index === 0
                                        ? "h-full rounded-full bg-fg/20"
                                        : "h-full rounded-full bg-accent"
                                }
                                style={{
                                    width: `${whole > 0 && row.value > 0 ? Math.max(2, (row.value / whole) * 100) : 0}%`,
                                }}
                            />
                        </div>
                        <dd className="text-right font-semibold text-fg tabular-nums">
                            {row.value}
                        </dd>
                    </div>
                ))}
            </dl>
        );
    }

    return (
        <p className="text-callout font-semibold text-fg">
            {tip.type === "best"
                ? t(":count sold in 30 days", { count: tip.sold ?? 0 })
                : tip.days === null
                  ? t("Never sold yet")
                  : t("No order for :count days", { count: tip.days })}
        </p>
    );
}

/** The buyers worth writing to: those waiting now by name, then the two groups. */
function People({ tips }: { tips: Tips }) {
    const t = useT();
    const { waiting } = tips;
    const groups = [
        {
            segment: "slipping",
            count: tips.slipping,
            title: t("Stopped buying"),
            advice: t("Write to them about something new."),
        },
        {
            segment: "loyal",
            count: tips.loyal,
            title: t("Loyal buyers"),
            advice: t("Tell them first about new items."),
        },
    ].filter((group) => group.count > 0);

    return (
        <section aria-labelledby="customer-tips">
            <h2
                id="customer-tips"
                className="mb-3 text-title text-balance text-fg"
            >
                {t("Your customers")}
            </h2>
            <div className="divide-y divide-separator overflow-hidden rounded-xl bg-surface shadow-card">
                {waiting.count > 0 && (
                    <div className="py-4 sm:py-5">
                        <div className="px-4 sm:px-5">
                            <h3 className="text-headline text-pretty text-fg">
                                {t("Asked this week, no order: :count", {
                                    count: waiting.count,
                                })}
                            </h3>
                            <p className="text-footnote text-pretty text-fg-2">
                                {t("Write to them first: they already want it.")}
                            </p>
                        </div>
                        <ul className="mt-2">
                            {waiting.people.map((person) => (
                                <li key={person.chatId}>
                                    <Link
                                        href={route(
                                            "inbox.show",
                                            person.chatId,
                                        )}
                                        className="pressable flex min-h-14 items-center gap-3 px-4 py-2 transition-colors duration-150 hover:bg-fg/4.5 sm:px-5"
                                    >
                                        <span
                                            aria-hidden="true"
                                            className="flex size-9 shrink-0 items-center justify-center rounded-full bg-surface-2 text-footnote font-semibold text-fg-2 uppercase"
                                        >
                                            {[...(person.name ?? "?")][0]}
                                        </span>
                                        <span className="min-w-0 flex-1">
                                            <span className="block text-callout font-semibold text-pretty text-fg">
                                                {person.name ?? t("Buyer")}
                                            </span>
                                            <span className="block text-footnote text-pretty text-fg-3">
                                                {[person.product, person.day]
                                                    .filter(Boolean)
                                                    .join(" · ")}
                                            </span>
                                        </span>
                                        <ChevronRight
                                            className="size-4 shrink-0 text-fg-3"
                                            aria-hidden="true"
                                        />
                                    </Link>
                                </li>
                            ))}
                        </ul>
                    </div>
                )}
                {groups.map((group) => (
                    <Link
                        key={group.segment}
                        href={route("customers.index", {
                            segment: group.segment,
                        })}
                        className="pressable flex min-h-16 items-center gap-4 px-4 py-3 transition-colors duration-150 hover:bg-fg/4.5 sm:px-5"
                    >
                        <span className="w-9 shrink-0 text-center text-title text-fg tabular-nums">
                            {group.count}
                        </span>
                        <span className="min-w-0 flex-1">
                            <span className="block text-callout font-semibold text-pretty text-fg">
                                {group.title}
                            </span>
                            <span className="block text-footnote text-pretty text-fg-3">
                                {group.advice}
                            </span>
                        </span>
                        <ChevronRight
                            className="size-4 shrink-0 text-fg-3"
                            aria-hidden="true"
                        />
                    </Link>
                ))}
            </div>
        </section>
    );
}
