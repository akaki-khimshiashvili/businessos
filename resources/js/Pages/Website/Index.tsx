import { confirmDialog } from "@/Components/ui/Dialogs";
import { Link, router, usePoll } from "@inertiajs/react";
import {
    Check,
    CircleAlert,
    Copy,
    ExternalLink,
    Globe,
    Laptop,
    Paintbrush,
    Pencil,
    PowerOff,
    Rocket,
    Smartphone,
    Tags,
} from "lucide-react";
import { useEffect, useState, type ReactNode } from "react";
import { Page } from "@/Components/Page";
import { PageHeader } from "@/Components/PageHeader";
import { SectionTabs } from "@/Components/SectionTabs";
import type { FontChoice } from "@/Components/website/FontPicker";
import { CHANNEL_INFO, SitePreview } from "@/Components/website/StudioControls";
import { Button, buttonClasses, LinkButton } from "@/Components/ui/Button";
import { EmptyState } from "@/Components/ui/EmptyState";
import { SegmentedControl } from "@/Components/ui/SegmentedControl";
import { cn } from "@/lib/cn";
import { useT } from "@/lib/i18n";
import { resolveTemplate, type Look } from "@/storefront/themes";
import type { Channel, TemplateId } from "@/storefront/types";

type Status = "draft" | "publishing" | "live" | "failed" | "offline";

interface WebsiteData {
    subdomain: string;
    url: string | null;
    status: Status;
    isPublic: boolean;
    error: string | null;
    publishedAt: string | null;
    template: TemplateId;
    /** The owner's touches on top of the template (Style); empty: the template as it is. */
    look: Look;
    tagline: string;
    about: string;
    showSoldOut: boolean;
    contacts: Record<Channel, boolean>;
}

interface Props {
    website: WebsiteData | null;
    host?: { key: "netlify" | "local"; address: string };
    templates?: TemplateId[];
    recommendedTemplate?: TemplateId;
    /** Every website font, for the Style card's font picker. */
    fonts?: FontChoice[];
    channels?: Record<Channel, string | null>;
    shelves?: {
        categories: { name: string; count: number }[];
        uncategorized: number;
        products: number;
    };
    /** Unsaved changes left in the editor (when it was closed without saving). */
    draft?: { savedAt: string } | null;
    canManage: boolean;
    /** The shop sells through its Shopify store: the website builder is locked. */
    shopify?: { name: string; url: string };
}

export default function WebsiteIndex(props: Props) {
    const t = useT();

    if (props.shopify) {
        return (
            <Page>
                <PageHeader
                    back={{
                        href: route("more"),
                        label: t("More"),
                        mobileOnly: true,
                    }}
                    title={t("Marketing")}
                />
                <SectionTabs section="marketing" />
                <EmptyState
                    icon={<Globe />}
                    title={t("Your website is your Shopify store")}
                    description={t(
                        "Your products, stock and orders sync with :name, so there is nothing to build here. Disconnect Shopify in Connected accounts to use the website builder again.",
                        { name: props.shopify.name },
                    )}
                    action={
                        <a
                            href={props.shopify.url}
                            target="_blank"
                            rel="noreferrer"
                            className={buttonClasses("primary", "md")}
                        >
                            <ExternalLink className="mr-2 size-4" aria-hidden="true" />
                            {t("Open your Shopify store")}
                        </a>
                    }
                />
            </Page>
        );
    }

    if (props.website === null) {
        return (
            <Page>
                <PageHeader
                    back={{
                        href: route("more"),
                        label: t("More"),
                        mobileOnly: true,
                    }}
                    title={t("Marketing")}
                />
                <SectionTabs section="marketing" />
                <EmptyState
                    icon={<Globe />}
                    title={t("Website")}
                    description={t(
                        "The shop's website is not set up yet. The owner can create it here.",
                    )}
                />
            </Page>
        );
    }

    return (
        <Manage {...(props as Required<Props> & { website: WebsiteData })} />
    );
}

function Manage({
    website,
    host,
    channels,
    shelves,
    draft,
    canManage,
}: Required<Props> & { website: WebsiteData }) {
    const t = useT();
    const [device, setDevice] = useState<"phone" | "computer">("phone");
    const [reloadKey, setReloadKey] = useState(0);
    const template = resolveTemplate(website.template, website.look);

    // While it is going online, the page checks every few seconds how it went, then stops.
    const { start, stop } = usePoll(
        2500,
        { only: ["website"] },
        { autoStart: false },
    );

    useEffect(() => {
        if (website.status === "publishing") {
            start();
        } else {
            stop();
        }
    }, [website.status, start, stop]);

    // Back from the editor tab: show what was saved there.
    useEffect(() => {
        const refresh = () => {
            if (document.visibilityState === "visible") {
                router.reload({
                    only: ["website", "draft"],
                    onSuccess: () => setReloadKey((key) => key + 1),
                });
            }
        };
        document.addEventListener("visibilitychange", refresh);

        return () => document.removeEventListener("visibilitychange", refresh);
    }, []);

    const orderButtons = (["instagram", "messenger", "whatsapp"] as Channel[])
        .filter((channel) => website.contacts[channel] && channels[channel])
        .map((channel) => CHANNEL_INFO[channel].label);

    return (
        <Page className="pb-16">
            <PageHeader
                title={t("Marketing")}
                subtitle={t(
                    "Your own shop website, with your products sorted and ready to order",
                )}
                back={{
                    href: route("more"),
                    label: t("More"),
                    mobileOnly: true,
                }}
            />
            <SectionTabs section="marketing" />

            <div className="flex flex-col gap-6 lg:grid lg:grid-cols-[minmax(0,1fr)_minmax(0,1.1fr)] lg:items-start lg:gap-8">
                <div className="flex flex-col gap-6">
                    <StatusCard
                        website={website}
                        host={host}
                        canManage={canManage}
                    />

                    <Card title={t("Design")}>
                        <dl className="flex flex-col divide-y divide-separator">
                            <SummaryRow label={t("Template")}>
                                {t(template.name)}
                            </SummaryRow>
                            <SummaryRow label={t("Accent color")}>
                                <span className="inline-flex items-center gap-2">
                                    <span
                                        className="size-4 rounded-full shadow-[inset_0_0_0_1px_rgb(0_0_0/0.12)]"
                                        style={{
                                            background: template.light.accent,
                                        }}
                                        aria-hidden="true"
                                    />
                                    {template.light.accent}
                                </span>
                            </SummaryRow>
                            <SummaryRow label={t("Short line under the name")}>
                                {website.tagline || (
                                    <span className="font-normal text-fg-3">
                                        {t("Not written yet")}
                                    </span>
                                )}
                            </SummaryRow>
                            <SummaryRow label={t("Order buttons")}>
                                {orderButtons.length > 0 ? (
                                    orderButtons.join(", ")
                                ) : (
                                    <span className="font-normal text-fg-3">
                                        {t("None yet")}
                                    </span>
                                )}
                            </SummaryRow>
                        </dl>
                        {canManage && (
                            <a
                                href={route("website.studio")}
                                target="_blank"
                                rel="opener"
                                className={buttonClasses(
                                    "primary",
                                    "lg",
                                    true,
                                    "gap-2",
                                )}
                            >
                                <Paintbrush className="size-4.5" />
                                {draft
                                    ? t("Continue editing")
                                    : t("Edit the website")}
                            </a>
                        )}
                        {canManage && (
                            <p className="-mt-1 text-center text-footnote text-pretty text-fg-3">
                                {draft
                                    ? t(
                                          "You have unsaved changes from :time. They open with the editor.",
                                          { time: draft.savedAt },
                                      )
                                    : t(
                                          "Opens in a new tab with the website full screen, step by step.",
                                      )}
                            </p>
                        )}
                    </Card>

                    <Card
                        title={t("Shelves")}
                        aside={
                            <span className="text-footnote text-fg-3 tabular-nums">
                                {t(":count products", {
                                    count: shelves.products,
                                })}
                            </span>
                        }
                    >
                        {shelves.categories.length > 0 ? (
                            <div className="flex flex-wrap gap-2">
                                {shelves.categories.map((category) => (
                                    <span
                                        key={category.name}
                                        className="flex min-h-9 max-w-full items-center gap-1.5 rounded-full bg-surface-2 px-3.5 py-1 text-footnote font-semibold text-fg-2"
                                    >
                                        <span className="break-words">
                                            {category.name}
                                        </span>
                                        <span className="font-normal text-fg-3 tabular-nums">
                                            {category.count}
                                        </span>
                                    </span>
                                ))}
                            </div>
                        ) : (
                            <p className="text-footnote text-pretty text-fg-2">
                                {t(
                                    "No categories yet: the website shows all products together.",
                                )}
                            </p>
                        )}
                        {shelves.uncategorized > 0 &&
                            shelves.categories.length > 0 && (
                                <p className="flex gap-2 rounded-xl bg-warning-soft px-4 py-3 text-footnote text-pretty text-warning">
                                    <CircleAlert className="mt-0.5 size-4 shrink-0" />
                                    <span>
                                        {t(":count without a category", {
                                            count: shelves.uncategorized,
                                        })}
                                        .{" "}
                                        {t(
                                            'On the website they show under "All" only.',
                                        )}{" "}
                                        <Link href={route("products.index", { category: "none" })} className="font-semibold underline underline-offset-2">
                                            {t("Show them")}
                                        </Link>
                                    </span>
                                </p>
                            )}
                        {canManage && (
                            <LinkButton
                                href={route("products.categories.index")}
                                variant="secondary"
                                size="sm"
                                icon={<Tags className="size-4" />}
                                className="self-start"
                            >
                                {shelves.categories.length > 0
                                    ? t("Edit categories")
                                    : t("Make categories")}
                            </LinkButton>
                        )}
                    </Card>
                </div>

                <section className="flex flex-col gap-3 lg:sticky lg:top-6">
                    <div className="flex items-center justify-between gap-3">
                        <h2 className="px-1 text-headline text-fg">
                            {t("Preview")}
                        </h2>
                        <SegmentedControl
                            label={t("Preview")}
                            value={device}
                            onChange={setDevice}
                            options={[
                                {
                                    value: "phone",
                                    label: <Smartphone className="size-4" />,
                                    ariaLabel: t("Phone"),
                                },
                                {
                                    value: "computer",
                                    label: <Laptop className="size-4" />,
                                    ariaLabel: t("Computer"),
                                },
                            ]}
                        />
                    </div>
                    <div className="overflow-hidden rounded-xl bg-surface-2 p-4 shadow-card sm:p-6">
                        <SitePreview
                            patch={null}
                            device={device}
                            reloadKey={reloadKey}
                        />
                    </div>
                </section>
            </div>
        </Page>
    );
}

function SummaryRow({
    label,
    children,
}: {
    label: string;
    children: ReactNode;
}) {
    return (
        <div className="flex items-baseline justify-between gap-4 py-3 first:pt-0 last:pb-0">
            <dt className="shrink-0 text-footnote text-fg-3">{label}</dt>
            <dd className="min-w-0 text-right text-callout font-semibold text-pretty break-words">
                {children}
            </dd>
        </div>
    );
}

const STATUS: Record<Status, { label: string; className: string }> = {
    draft: { label: "Not published yet", className: "bg-surface-2 text-fg-2" },
    publishing: {
        label: "Publishing…",
        className: "bg-accent-soft text-accent",
    },
    live: { label: "Live", className: "bg-success-soft text-success" },
    failed: {
        label: "Last publish failed",
        className: "bg-danger-soft text-danger",
    },
    offline: { label: "Offline", className: "bg-warning-soft text-warning" },
};

function StatusCard({
    website,
    host,
    canManage,
}: {
    website: WebsiteData;
    host: { key: string; address: string };
    canManage: boolean;
}) {
    const t = useT();
    const [copied, setCopied] = useState(false);
    const address = website.url ?? host.address;
    const status = STATUS[website.status];
    const live = website.isPublic && website.status !== "publishing";

    const copy = async () => {
        await navigator.clipboard.writeText(address);
        setCopied(true);
        window.setTimeout(() => setCopied(false), 1800);
    };

    const takeOffline = async () => {
        if (
            await confirmDialog({
                message: t(
                    "Take the website offline? Buyers will see that it is closed for now.",
                ),
                confirmLabel: t("Take offline"),
            })
        ) {
            router.post(route("website.offline"), {}, { preserveScroll: true });
        }
    };

    return (
        <section className="flex flex-col gap-5 rounded-xl bg-surface p-5 shadow-card sm:p-6">
            <div className="flex items-center justify-between gap-3">
                <span
                    className={cn(
                        "flex h-7 items-center gap-1.5 rounded-full px-3 text-footnote font-semibold",
                        status.className,
                    )}
                >
                    {website.status === "live" && (
                        <span
                            className="size-1.5 rounded-full bg-current"
                            aria-hidden="true"
                        />
                    )}
                    {t(status.label)}
                </span>
                {canManage && (
                    <Link
                        href={route("website.address")}
                        className="pressable flex h-9 items-center gap-1.5 rounded-full px-3 text-footnote font-semibold text-fg-2 hover:bg-surface-2 hover:text-fg"
                        prefetch
                    >
                        <Pencil className="size-3.5" />
                        {t("Change")}
                    </Link>
                )}
            </div>

            <div className="min-w-0">
                <p className="text-footnote font-medium text-fg-3">
                    {t("Website address")}
                </p>
                <p className="mt-1 text-headline break-all text-fg">
                    {address.replace(/^https?:\/\//, "")}
                </p>
                {website.publishedAt && live && (
                    <p className="mt-1 text-footnote text-fg-3">
                        {t("Published :time", { time: website.publishedAt })}
                    </p>
                )}
            </div>

            {website.status === "failed" && website.error && (
                <p className="flex gap-2 rounded-xl bg-danger-soft px-4 py-3 text-footnote text-pretty text-danger">
                    <CircleAlert className="mt-0.5 size-4 shrink-0" />
                    {website.error}
                </p>
            )}

            <div className="flex flex-wrap gap-2">
                {live && (
                    <>
                        <Button
                            variant="secondary"
                            size="sm"
                            onClick={copy}
                            icon={
                                copied ? (
                                    <Check className="size-4" />
                                ) : (
                                    <Copy className="size-4" />
                                )
                            }
                        >
                            {copied ? t("Link copied") : t("Copy link")}
                        </Button>
                        <a
                            href={address}
                            target="_blank"
                            rel="noopener"
                            className="pressable inline-flex h-9 items-center gap-1.5 rounded-lg bg-surface-2 px-3.5 text-footnote font-semibold text-fg shadow-[inset_0_0_0_1px_var(--line)] hover:bg-surface-3"
                        >
                            <ExternalLink className="size-4" />
                            {t("Open")}
                        </a>
                    </>
                )}
                {canManage && (
                    <Button
                        size="sm"
                        onClick={() =>
                            router.post(
                                route("website.publish"),
                                {},
                                { preserveScroll: true },
                            )
                        }
                        loading={website.status === "publishing"}
                        icon={<Rocket className="size-4" />}
                        className="ml-auto"
                    >
                        {website.isPublic && website.status !== "offline"
                            ? t("Publish again")
                            : t("Publish website")}
                    </Button>
                )}
            </div>

            {canManage && website.isPublic && website.status !== "offline" && (
                <div className="flex items-center justify-between gap-3 border-t border-separator pt-4">
                    <p className="text-footnote text-pretty text-fg-3">
                        {t(
                            "Products, prices and stock update on the website by themselves.",
                        )}
                    </p>
                    <Button
                        variant="ghost"
                        size="sm"
                        onClick={takeOffline}
                        icon={<PowerOff className="size-4" />}
                        className="text-fg-2"
                    >
                        {t("Take offline")}
                    </Button>
                </div>
            )}
            {!canManage && (
                <p className="text-footnote text-fg-3">
                    {t("Only the owner can change the website.")}
                </p>
            )}
        </section>
    );
}

function Card({
    title,
    aside,
    children,
}: {
    title: string;
    aside?: ReactNode;
    children: ReactNode;
}) {
    return (
        <section className="flex flex-col gap-4 rounded-xl bg-surface p-5 shadow-card sm:p-6">
            <div className="flex items-baseline justify-between gap-3">
                <h2 className="text-headline text-fg">{title}</h2>
                {aside}
            </div>
            {children}
        </section>
    );
}
