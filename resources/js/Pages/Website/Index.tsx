import { Link, router, useForm, usePoll } from "@inertiajs/react";
import {
    Check,
    CircleAlert,
    Copy,
    ExternalLink,
    Globe,
    Laptop,
    Pencil,
    Pipette,
    PowerOff,
    Rocket,
    RotateCcw,
    Smartphone,
    Sparkles,
    Tags,
} from "lucide-react";
import { useEffect, useRef, useState, type ReactNode } from "react";
import { PageHeader } from "@/Components/PageHeader";
import { SectionTabs } from "@/Components/SectionTabs";
import { FontPicker, type FontChoice } from "@/Components/website/FontPicker";
import { Button, LinkButton } from "@/Components/ui/Button";
import { EmptyState } from "@/Components/ui/EmptyState";
import { SegmentedControl } from "@/Components/ui/SegmentedControl";
import { TextArea } from "@/Components/ui/TextArea";
import { TextField } from "@/Components/ui/TextField";
import { Toggle } from "@/Components/ui/Toggle";
import { cn } from "@/lib/cn";
import { useT } from "@/lib/i18n";
import { resolveTemplate, TEMPLATES, type Look } from "@/storefront/themes";
import type { Channel, PreviewPatch, TemplateId } from "@/storefront/types";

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
    canManage: boolean;
}

type FormData = {
    template: TemplateId;
    look: Look;
    tagline: string;
    about: string;
    show_sold_out: boolean;
    contacts: Record<Channel, boolean>;
};

export default function WebsiteIndex(props: Props) {
    const t = useT();

    if (props.website === null) {
        return (
            <div className="mx-auto w-full max-w-6xl">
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
            </div>
        );
    }

    return (
        <Manage {...(props as Required<Props> & { website: WebsiteData })} />
    );
}

function Manage({
    website,
    host,
    templates,
    recommendedTemplate,
    fonts,
    channels,
    shelves,
    canManage,
}: Required<Props> & { website: WebsiteData }) {
    const t = useT();
    const form = useForm<FormData>({
        template: website.template,
        look: website.look ?? {},
        tagline: website.tagline,
        about: website.about,
        show_sold_out: website.showSoldOut,
        contacts: website.contacts,
    });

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

    const save = () =>
        form.put(route("website.update"), {
            preserveScroll: true,
            onSuccess: () => form.setDefaults(),
        });

    const patch: PreviewPatch = {
        template: form.data.template,
        look: form.data.look,
        tagline: form.data.tagline,
        about: form.data.about,
        showSoldOut: form.data.show_sold_out,
        contacts: form.data.contacts,
    };

    return (
        <div className="mx-auto w-full max-w-6xl pb-28">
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

                    <div className="lg:hidden">
                        <Preview patch={patch} />
                    </div>

                    <Card title={t("Look")}>
                        <div className="grid grid-cols-2 gap-3 sm:grid-cols-4 lg:grid-cols-2 xl:grid-cols-4">
                            {templates.map((id) => (
                                <TemplateOption
                                    key={id}
                                    id={id}
                                    selected={form.data.template === id}
                                    recommended={id === recommendedTemplate}
                                    disabled={!canManage}
                                    onSelect={() =>
                                        form.setData("template", id)
                                    }
                                />
                            ))}
                        </div>
                        <p className="text-footnote text-pretty text-fg-3">
                            <span className="font-semibold text-fg-2">
                                {t(TEMPLATES[form.data.template].name)}
                            </span>
                            {form.data.template === recommendedTemplate && (
                                <span className="text-accent">
                                    {" "}
                                    <Sparkles className="inline size-3.5 align-[-0.15em]" />{" "}
                                    {t("Made for your shop")}
                                </span>
                            )}
                            {" · "}
                            {t(TEMPLATES[form.data.template].blurb)}
                        </p>
                    </Card>

                    <StyleCard
                        template={form.data.template}
                        look={form.data.look}
                        fonts={fonts}
                        disabled={!canManage}
                        onChange={(look) => form.setData("look", look)}
                    />

                    <Card title={t("Words on the website")}>
                        <TextField
                            label={t("Short line under the name")}
                            value={form.data.tagline}
                            onChange={(event) =>
                                form.setData("tagline", event.target.value)
                            }
                            placeholder={t(
                                "e.g. Dresses and more, delivered across Georgia",
                            )}
                            maxLength={120}
                            error={form.errors.tagline}
                            disabled={!canManage}
                        />
                        <TextArea
                            label={t("About the shop")}
                            value={form.data.about}
                            onChange={(event) =>
                                form.setData("about", event.target.value)
                            }
                            rows={4}
                            maxLength={600}
                            error={form.errors.about}
                            disabled={!canManage}
                        />
                        <p className="-mt-2 px-1 text-footnote text-fg-3">
                            {t(
                                "A few words buyers read at the bottom of the page.",
                            )}
                        </p>
                        <Toggle
                            checked={form.data.show_sold_out}
                            onChange={(checked) =>
                                canManage &&
                                form.setData("show_sold_out", checked)
                            }
                            label={t("Show sold-out items")}
                            description={t(
                                'Shown greyed out with "Sold out", so buyers can still ask about them.',
                            )}
                        />
                    </Card>

                    <Card title={t("Order buttons")}>
                        <p className="-mt-1 text-footnote text-pretty text-fg-2">
                            {t(
                                "Buyers press one, the item's link is copied, and the chat with you opens. They paste it, and you know which item they want.",
                            )}
                        </p>
                        <div className="flex flex-col gap-4">
                            {(
                                [
                                    "instagram",
                                    "messenger",
                                    "whatsapp",
                                ] as Channel[]
                            ).map((channel) => (
                                <ChannelToggle
                                    key={channel}
                                    channel={channel}
                                    account={channels[channel]}
                                    checked={form.data.contacts[channel]}
                                    disabled={!canManage}
                                    onChange={(checked) =>
                                        form.setData("contacts", {
                                            ...form.data.contacts,
                                            [channel]: checked,
                                        })
                                    }
                                />
                            ))}
                        </div>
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
                                <p className="flex gap-2 rounded-2xl bg-warning-soft px-4 py-3 text-footnote text-pretty text-warning">
                                    <CircleAlert className="mt-0.5 size-4 shrink-0" />
                                    <span>
                                        {t(":count without a category", {
                                            count: shelves.uncategorized,
                                        })}
                                        .{" "}
                                        {t(
                                            'On the website they show under "All" only.',
                                        )}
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

                <div className="hidden lg:sticky lg:top-6 lg:block">
                    <Preview patch={patch} />
                </div>
            </div>

            {/* Unsaved changes: one bar to save them, above the tab bar on phones. */}
            {canManage && (
                <div
                    className={cn(
                        "fixed inset-x-0 bottom-[calc(var(--tabbar-height)+var(--safe-bottom)+0.75rem)] z-40 flex justify-center px-4 transition-[transform,opacity] duration-200 ease-out lg:bottom-6",
                        form.isDirty
                            ? "translate-y-0 opacity-100"
                            : "pointer-events-none translate-y-4 opacity-0",
                    )}
                    inert={!form.isDirty}
                >
                    <div className="flex w-full max-w-md items-center justify-between gap-3 rounded-2xl bg-surface p-2.5 pl-5 shadow-raised">
                        <span className="text-footnote text-fg-2">
                            {t("Unsaved changes are shown in the preview.")}
                        </span>
                        <Button onClick={save} loading={form.processing}>
                            {t("Save changes")}
                        </Button>
                    </div>
                </div>
            )}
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

    const takeOffline = () => {
        if (
            window.confirm(
                t(
                    "Take the website offline? Buyers will see that it is closed for now.",
                ),
            )
        ) {
            router.post(route("website.offline"), {}, { preserveScroll: true });
        }
    };

    return (
        <section className="flex flex-col gap-5 rounded-3xl bg-surface p-5 shadow-card sm:p-6">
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
                <p className="flex gap-2 rounded-2xl bg-danger-soft px-4 py-3 text-footnote text-pretty text-danger">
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
                            className="pressable inline-flex h-9 items-center gap-1.5 rounded-[10px] bg-surface-2 px-3.5 text-footnote font-semibold text-fg shadow-[inset_0_0_0_1px_var(--line)] hover:bg-surface-3"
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

/**
 * The website as buyers see it, with the unsaved changes sent in as they are made. "Computer" draws it at desktop
 * width and scales it down to fit.
 */
function Preview({ patch }: { patch: PreviewPatch }) {
    const t = useT();
    const [device, setDevice] = useState<"phone" | "computer">("phone");
    const frame = useRef<HTMLIFrameElement>(null);
    const box = useRef<HTMLDivElement>(null);
    const [scale, setScale] = useState(0.5);
    const latest = useRef(patch);
    latest.current = patch;

    const send = () =>
        frame.current?.contentWindow?.postMessage(
            { type: "businessos:preview", patch: latest.current },
            window.location.origin,
        );

    useEffect(send, [patch]);

    useEffect(() => {
        const onMessage = (event: MessageEvent) =>
            event.origin === window.location.origin &&
            event.data?.type === "businessos:ready" &&
            send();
        window.addEventListener("message", onMessage);

        return () => window.removeEventListener("message", onMessage);
    }, []);

    useEffect(() => {
        if (!box.current) {
            return;
        }

        const observer = new ResizeObserver(([entry]) =>
            setScale(Math.min(1, entry.contentRect.width / 1280)),
        );
        observer.observe(box.current);

        return () => observer.disconnect();
    }, []);

    return (
        <section className="flex flex-col gap-3">
            <div className="flex items-center justify-between gap-3">
                <h2 className="px-1 text-headline text-fg">{t("Preview")}</h2>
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
            <div
                ref={box}
                className="overflow-hidden rounded-3xl bg-surface-2 shadow-card"
            >
                {device === "phone" ? (
                    <div className="flex justify-center p-4 sm:p-6">
                        <iframe
                            ref={frame}
                            src={route("website.preview", undefined, false)}
                            title={t("Preview")}
                            className="h-168 max-h-[75dvh] w-97.5 max-w-full rounded-4xl border-[6px] border-fg/90 bg-white shadow-raised"
                        />
                    </div>
                ) : (
                    <div style={{ height: 820 * scale }}>
                        <iframe
                            ref={frame}
                            src={route("website.preview", undefined, false)}
                            title={t("Preview")}
                            style={{
                                width: 1280,
                                height: 820,
                                transform: `scale(${scale})`,
                                transformOrigin: "top left",
                            }}
                            className="bg-white"
                        />
                    </div>
                )}
            </div>
        </section>
    );
}

/** A small drawing of each template: its background, title face, accent and photo shape. */
function TemplateOption({
    id,
    selected,
    recommended,
    disabled,
    onSelect,
}: {
    id: TemplateId;
    selected: boolean;
    recommended: boolean;
    disabled: boolean;
    onSelect: () => void;
}) {
    const t = useT();
    const template = TEMPLATES[id];
    const palette = template.light;

    return (
        <button
            type="button"
            onClick={onSelect}
            disabled={disabled}
            aria-pressed={selected}
            className={cn(
                "pressable flex flex-col gap-2 rounded-2xl p-1.5 text-left transition-shadow duration-150",
                selected
                    ? "shadow-[0_0_0_2px_var(--accent)]"
                    : "shadow-[0_0_0_1px_var(--line)] hover:shadow-[0_0_0_1px_var(--separator)]",
            )}
        >
            <span
                className="relative flex aspect-4/3 w-full flex-col gap-1.5 overflow-hidden rounded-xl p-2.5"
                style={{ background: palette.bg, color: palette.ink }}
                aria-hidden="true"
            >
                <span
                    className="shrink-0 truncate text-[0.95rem] leading-tight"
                    style={{
                        fontFamily:
                            template.display === "serif"
                                ? '"Noto Serif Georgian Variable", Georgia, serif'
                                : "inherit",
                        fontWeight: template.displayWeight,
                    }}
                >
                    Aa ბუ
                </span>
                <span
                    className="h-1 w-6 shrink-0 rounded-full"
                    style={{ background: palette.accent }}
                />
                {/* The photo tiles fill what is left; corners show the template's shape. */}
                <span className="grid min-h-0 flex-1 grid-cols-3 gap-1">
                    {[0, 1, 2].map((index) => (
                        <span
                            key={index}
                            style={{
                                background: palette.tint,
                                borderRadius:
                                    template.radius === "0px"
                                        ? 0
                                        : Math.min(
                                              6,
                                              Number.parseInt(
                                                  template.radius,
                                                  10,
                                              ) / 3,
                                          ),
                            }}
                        />
                    ))}
                </span>
                {recommended && (
                    <span className="absolute top-1.5 right-1.5 flex size-5 items-center justify-center rounded-full bg-accent text-accent-fg">
                        <Sparkles className="size-3" />
                    </span>
                )}
            </span>
            <span className="px-1 pb-1 text-footnote font-semibold text-fg">
                {t(template.name)}
            </span>
        </button>
    );
}

/** Accents to pick in one tap (any other color works too). */
const ACCENTS = [
    "#1d1b19",
    "#c2577a",
    "#b4235a",
    "#dc2626",
    "#c0582b",
    "#9b7431",
    "#1f6f5c",
    "#5d7356",
    "#0f766e",
    "#2463eb",
    "#4f46e5",
    "#7c3aed",
];

/**
 * The owner's own touches on top of the template: accent color, title face and weight, corners, photo shape, cards, the
 * top of the home page, products per row and light / dark. Each starts at the template's choice (shown selected); a
 * change shows in the preview at once and is kept with "Save changes".
 */
function StyleCard({
    template,
    look,
    fonts,
    disabled,
    onChange,
}: {
    template: TemplateId;
    look: Look;
    fonts: FontChoice[];
    disabled: boolean;
    onChange: (look: Look) => void;
}) {
    const t = useT();
    const base = TEMPLATES[template];
    const current = resolveTemplate(template, look);
    const set = <K extends keyof Look>(key: K, value: Look[K]) =>
        onChange({ ...look, [key]: value });
    const changed = Object.values(look).some(
        (value) => value !== null && value !== undefined,
    );
    const corners: NonNullable<Look["corners"]> =
        look.corners ??
        (base.buttonRadius === "999px"
            ? "round"
            : Number.parseInt(base.radius, 10) === 0
              ? "sharp"
              : "soft");

    return (
        <Card
            title={t("Style")}
            aside={
                changed && !disabled ? (
                    <button
                        type="button"
                        onClick={() => onChange({})}
                        className="pressable flex h-8 items-center gap-1.5 rounded-full px-3 text-footnote font-semibold text-fg-2 hover:bg-surface-2 hover:text-fg"
                    >
                        <RotateCcw className="size-3.5" />
                        {t("Back to the template")}
                    </button>
                ) : undefined
            }
        >
            <p className="-mt-1 text-footnote text-pretty text-fg-2">
                {t(
                    "Make the template your own. Anything you leave follows the template.",
                )}
            </p>

            <StyleRow
                label={t("Accent color")}
                hint={t(
                    "Buttons, prices on sale and highlights. Text on it stays readable by itself.",
                )}
            >
                <div className="flex flex-wrap items-center gap-2">
                    <Swatch
                        color={base.light.accent}
                        selected={!look.accent}
                        disabled={disabled}
                        label={t("The template's color")}
                        onClick={() => set("accent", null)}
                    >
                        <Sparkles className="size-3.5" />
                    </Swatch>
                    {ACCENTS.filter((color) => color !== base.light.accent).map(
                        (color) => (
                            <Swatch
                                key={color}
                                color={color}
                                selected={look.accent === color}
                                disabled={disabled}
                                label={color}
                                onClick={() => set("accent", color)}
                            />
                        ),
                    )}
                    <label
                        className={cn(
                            "pressable relative flex size-9 cursor-pointer items-center justify-center rounded-full text-fg-2 shadow-[inset_0_0_0_1px_var(--line)] hover:text-fg",
                            look.accent &&
                                !ACCENTS.includes(look.accent) &&
                                "shadow-[0_0_0_2px_var(--surface),0_0_0_4px_var(--accent)]",
                            disabled && "pointer-events-none opacity-50",
                        )}
                        style={
                            look.accent && !ACCENTS.includes(look.accent)
                                ? { background: look.accent }
                                : {
                                      background:
                                          "conic-gradient(#f43f5e, #f59e0b, #84cc16, #06b6d4, #6366f1, #d946ef, #f43f5e)",
                                  }
                        }
                        title={t("Any color")}
                    >
                        <Pipette className="size-4 text-white drop-shadow" />
                        <span className="sr-only">{t("Any color")}</span>
                        <input
                            type="color"
                            value={look.accent ?? base.light.accent}
                            onChange={(event) =>
                                set("accent", event.target.value)
                            }
                            disabled={disabled}
                            className="absolute inset-0 cursor-pointer opacity-0"
                        />
                    </label>
                </div>
            </StyleRow>

            <StyleRow
                label={t("Title font")}
                hint={t("Every one has Georgian letters.")}
            >
                <FontPicker
                    fonts={fonts}
                    value={current.display}
                    onChange={(value) => set("titleFont", value)}
                    label={t("Title font")}
                    sample={FONT_SAMPLE}
                    disabled={disabled}
                />
                <Choices
                    value={String(current.displayWeight)}
                    disabled={disabled}
                    onChange={(value) =>
                        set("titleWeight", Number(value) as Look["titleWeight"])
                    }
                    options={[
                        {
                            value: "400",
                            label: (
                                <span style={{ fontWeight: 400 }}>
                                    {t("Light")}
                                </span>
                            ),
                        },
                        {
                            value: "500",
                            label: (
                                <span style={{ fontWeight: 500 }}>
                                    {t("Regular")}
                                </span>
                            ),
                        },
                        {
                            value: "600",
                            label: (
                                <span style={{ fontWeight: 600 }}>
                                    {t("Medium")}
                                </span>
                            ),
                        },
                        {
                            value: "700",
                            label: (
                                <span style={{ fontWeight: 700 }}>
                                    {t("Bold")}
                                </span>
                            ),
                        },
                        {
                            value: "800",
                            label: (
                                <span style={{ fontWeight: 800 }}>
                                    {t("Heavy")}
                                </span>
                            ),
                        },
                    ]}
                />
            </StyleRow>

            <StyleRow label={t("Title style")}>
                <Choices
                    value={current.displayCase ?? "normal"}
                    disabled={disabled}
                    onChange={(value) => set("titleCase", value)}
                    options={[
                        { value: "normal", label: t("As written") },
                        {
                            value: "upper",
                            label: (
                                <span className="uppercase">
                                    {t("Capitals")} · ბუ
                                </span>
                            ),
                        },
                    ]}
                />
                <Choices
                    value={current.displayTracking ?? "normal"}
                    disabled={disabled}
                    onChange={(value) => set("titleSpacing", value)}
                    options={[
                        {
                            value: "tight",
                            label: (
                                <span style={{ letterSpacing: "-0.04em" }}>
                                    {t("Tight")}
                                </span>
                            ),
                        },
                        { value: "normal", label: t("Normal") },
                        {
                            value: "wide",
                            label: (
                                <span style={{ letterSpacing: "0.08em" }}>
                                    {t("Wide")}
                                </span>
                            ),
                        },
                    ]}
                />
            </StyleRow>

            <StyleRow label={t("Body text")}>
                <FontPicker
                    fonts={fonts.filter((choice) => choice.group !== "display")}
                    value={current.bodyFont ?? "sans"}
                    onChange={(value) => set("bodyFont", value)}
                    label={t("Body text")}
                    sample={BODY_SAMPLE}
                    disabled={disabled}
                />
                <Choices
                    value={current.textSize ?? "normal"}
                    disabled={disabled}
                    onChange={(value) => set("textSize", value)}
                    options={[
                        {
                            value: "small",
                            label: (
                                <span className="text-caption">
                                    {t("Smaller")}
                                </span>
                            ),
                        },
                        { value: "normal", label: t("Normal") },
                        {
                            value: "large",
                            label: (
                                <span className="text-callout">
                                    {t("Larger")}
                                </span>
                            ),
                        },
                    ]}
                />
            </StyleRow>

            <StyleRow label={t("Corners")}>
                <Choices
                    value={corners}
                    disabled={disabled}
                    onChange={(value) => set("corners", value)}
                    options={[
                        {
                            value: "sharp",
                            label: <Shape radius="0px">{t("Sharp")}</Shape>,
                        },
                        {
                            value: "soft",
                            label: <Shape radius="5px">{t("Soft")}</Shape>,
                        },
                        {
                            value: "round",
                            label: <Shape radius="999px">{t("Round")}</Shape>,
                        },
                    ]}
                />
            </StyleRow>

            <StyleRow label={t("Photo shape")}>
                <Choices
                    value={current.ratio}
                    disabled={disabled}
                    onChange={(value) => set("photo", value)}
                    options={[
                        {
                            value: "3 / 4",
                            label: <Shape ratio="3 / 4">{t("Tall")}</Shape>,
                        },
                        {
                            value: "4 / 5",
                            label: <Shape ratio="4 / 5">{t("Portrait")}</Shape>,
                        },
                        {
                            value: "1 / 1",
                            label: <Shape ratio="1 / 1">{t("Square")}</Shape>,
                        },
                    ]}
                />
            </StyleRow>

            <StyleRow label={t("Product cards")}>
                <Choices
                    value={current.card}
                    disabled={disabled}
                    onChange={(value) => set("cards", value)}
                    options={[
                        { value: "bare", label: t("Plain") },
                        { value: "raised", label: t("On a card") },
                    ]}
                />
            </StyleRow>

            <StyleRow
                label={t("Top of the home page")}
                hint={t(
                    "Photo layouts use your product photos; with too few photos they show a big title instead.",
                )}
            >
                <Choices
                    value={current.hero}
                    disabled={disabled}
                    onChange={(value) => set("hero", value)}
                    options={[
                        { value: "editorial", label: t("Magazine") },
                        { value: "kinetic", label: t("Bold strip") },
                        { value: "spotlight", label: t("Spotlight") },
                        { value: "mosaic", label: t("Photo mosaic") },
                        { value: "showcase", label: t("Showcase") },
                        { value: "statement", label: t("Big title") },
                        { value: "banner", label: t("Color banner") },
                        { value: "centered", label: t("Centered") },
                    ]}
                />
            </StyleRow>

            <StyleRow label={t("Products per row on a computer")}>
                <Choices
                    value={String(current.columns)}
                    disabled={disabled}
                    onChange={(value) => set("columns", Number(value) as 3 | 4)}
                    options={[
                        { value: "3", label: "3" },
                        { value: "4", label: "4" },
                    ]}
                />
            </StyleRow>

            <StyleRow label={t("Light or dark")}>
                <Choices
                    value={look.theme ?? "auto"}
                    disabled={disabled}
                    onChange={(value) =>
                        set("theme", value === "auto" ? null : value)
                    }
                    options={[
                        { value: "auto", label: t("Like the buyer's phone") },
                        { value: "light", label: t("Always light") },
                        { value: "dark", label: t("Always dark") },
                    ]}
                />
            </StyleRow>
        </Card>
    );
}

function StyleRow({
    label,
    hint,
    children,
}: {
    label: string;
    hint?: string;
    children: ReactNode;
}) {
    return (
        <div className="flex flex-col gap-2.5 border-t border-separator pt-4 first-of-type:border-t-0 first-of-type:pt-0">
            <div className="flex flex-col gap-0.5">
                <span className="text-callout font-semibold text-fg">
                    {label}
                </span>
                {hint && (
                    <span className="text-footnote text-pretty text-fg-3">
                        {hint}
                    </span>
                )}
            </div>
            {children}
        </div>
    );
}

/** Options as pills that wrap onto more lines (long Georgian labels never get squeezed). */
function Choices<T extends string>({
    value,
    options,
    onChange,
    disabled,
}: {
    value: string;
    options: { value: T; label: ReactNode }[];
    onChange: (value: T) => void;
    disabled: boolean;
}) {
    return (
        <div className="flex flex-wrap gap-2" role="group">
            {options.map((option) => {
                const selected = option.value === value;

                return (
                    <button
                        key={option.value}
                        type="button"
                        aria-pressed={selected}
                        disabled={disabled}
                        onClick={() => onChange(option.value)}
                        className={cn(
                            "pressable flex min-h-10 max-w-full items-center justify-center rounded-xl px-3.5 py-1.5 text-footnote font-semibold transition-colors duration-150 disabled:opacity-50",
                            selected
                                ? "bg-accent text-accent-fg"
                                : "bg-surface-2 text-fg-2 hover:text-fg",
                        )}
                    >
                        {option.label}
                    </button>
                );
            })}
        </div>
    );
}

/** What each font shows in the picker: Georgian and Latin together, as a title and as running text. */
const FONT_SAMPLE = "ახალი კოლექცია · New Collection";
const BODY_SAMPLE = "მიწოდება მთელ საქართველოში. Free delivery.";

/** A small drawing of a corner or photo shape next to its name. */
function Shape({
    radius = "3px",
    ratio = "1 / 1",
    children,
}: {
    radius?: string;
    ratio?: string;
    children: ReactNode;
}) {
    return (
        <span className="flex items-center gap-2">
            <span
                className="block h-4 border-[1.5px] border-current opacity-80"
                style={{ borderRadius: radius, aspectRatio: ratio }}
                aria-hidden="true"
            />
            {children}
        </span>
    );
}

function Swatch({
    color,
    selected,
    disabled,
    label,
    onClick,
    children,
}: {
    color: string;
    selected: boolean;
    disabled: boolean;
    label: string;
    onClick: () => void;
    children?: ReactNode;
}) {
    return (
        <button
            type="button"
            onClick={onClick}
            disabled={disabled}
            aria-pressed={selected}
            aria-label={label}
            title={label}
            className={cn(
                "pressable flex size-9 items-center justify-center rounded-full text-white shadow-[inset_0_0_0_1px_rgb(0_0_0/0.12)] disabled:opacity-50",
                selected &&
                    "shadow-[0_0_0_2px_var(--surface),0_0_0_4px_var(--accent)]",
            )}
            style={{ background: color }}
        >
            {selected ? (
                <Check className="size-4 drop-shadow" strokeWidth={3} />
            ) : (
                children
            )}
        </button>
    );
}

const CHANNEL_INFO: Record<
    Channel,
    { label: string; missing: string; href: string }
> = {
    instagram: {
        label: "Instagram",
        missing: "Connect Instagram first",
        href: "settings.channels",
    },
    messenger: {
        label: "Messenger",
        missing: "Connect Facebook first",
        href: "settings.channels",
    },
    whatsapp: {
        label: "WhatsApp",
        missing: "Add the shop's phone first",
        href: "settings.shop",
    },
};

function ChannelToggle({
    channel,
    account,
    checked,
    disabled,
    onChange,
}: {
    channel: Channel;
    account: string | null;
    checked: boolean;
    disabled: boolean;
    onChange: (checked: boolean) => void;
}) {
    const t = useT();
    const info = CHANNEL_INFO[channel];

    if (account === null) {
        return (
            <div className="flex items-center justify-between gap-3">
                <span className="flex flex-col">
                    <span className="text-callout text-fg-2">
                        {t(info.label)}
                    </span>
                    <span className="text-footnote text-fg-3">
                        {t(info.missing)}
                    </span>
                </span>
                {!disabled && (
                    <LinkButton
                        href={route(info.href)}
                        variant="secondary"
                        size="sm"
                    >
                        {t("Open")}
                    </LinkButton>
                )}
            </div>
        );
    }

    return (
        <Toggle
            checked={checked}
            onChange={(value) => !disabled && onChange(value)}
            label={t(info.label)}
            description={account}
        />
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
        <section className="flex flex-col gap-4 rounded-3xl bg-surface p-5 shadow-card sm:p-6">
            <div className="flex items-baseline justify-between gap-3">
                <h2 className="text-headline text-fg">{title}</h2>
                {aside}
            </div>
            {children}
        </section>
    );
}
