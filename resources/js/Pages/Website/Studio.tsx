import { Head, router, useForm, usePage, usePoll } from "@inertiajs/react";
import {
    Check,
    ExternalLink,
    History,
    Laptop,
    RotateCcw,
    Smartphone,
    X,
} from "lucide-react";
import { useEffect, useRef, useState, type ReactNode } from "react";
import {
    ChannelToggle,
    ColorControls,
    LayoutControls,
    NavigationControls,
    SitePreview,
    TemplateOption,
    TypeControls,
} from "@/Components/website/StudioControls";
import type { FontChoice } from "@/Components/website/FontPicker";
import {
    HeroPhotoControls,
    type EditorHeroPhoto,
    type HeroProduct,
} from "@/Components/website/HeroPhotoControls";
import { Button } from "@/Components/ui/Button";
import { SegmentedControl } from "@/Components/ui/SegmentedControl";
import { TextArea } from "@/Components/ui/TextArea";
import { TextField } from "@/Components/ui/TextField";
import { LogoControls, type EditorLogo } from "@/Components/website/LogoControls";
import { Toggle } from "@/Components/ui/Toggle";
import { cn } from "@/lib/cn";
import { xsrfToken } from "@/lib/realtime";
import { useT } from "@/lib/i18n";
import { resolveTemplate, TEMPLATES, type Look } from "@/storefront/themes";
import type { Channel, PreviewPatch, TemplateId } from "@/storefront/types";

type Status = "draft" | "publishing" | "live" | "failed" | "offline";

interface Props {
    website: {
        subdomain: string;
        url: string | null;
        status: Status;
        isPublic: boolean;
        error: string | null;
        publishedAt: string | null;
        template: TemplateId;
        look: Look;
        heroPhotos: EditorHeroPhoto[];
        logo: EditorLogo | null;
        logoUpload: boolean;
        tagline: string;
        about: string;
        showSoldOut: boolean;
        contacts: Record<Channel, boolean>;
    };
    host: { key: "netlify" | "local"; address: string };
    templates: TemplateId[];
    recommendedTemplate: TemplateId;
    fonts: FontChoice[];
    channels: Record<Channel, string | null>;
    /** Products with a photo, for the Photos step. */
    heroProducts: HeroProduct[];
    /** Changes made here before and left without saving. */
    draft: (FormData & { savedAt: string }) | null;
}

type FormData = {
    template: TemplateId;
    look: Look;
    hero_photos: EditorHeroPhoto[];
    logo: EditorLogo | null;
    tagline: string;
    about: string;
    show_sold_out: boolean;
    contacts: Record<Channel, boolean>;
};

type StepId =
    "template" | "colors" | "type" | "layout" | "photos" | "menu" | "words" | "order" | "publish";

/** The steps, in order: each one a single decision about the website, with a sentence on what it changes. */
const STEPS: { id: StepId; title: string; lead: string }[] = [
    {
        id: "template",
        title: "Starting look",
        lead: "Pick the template closest to your shop. Every later step changes it further.",
    },
    {
        id: "colors",
        title: "Colors",
        lead: "One accent color for buttons and highlights, and whether the site is light or dark.",
    },
    {
        id: "type",
        title: "Fonts",
        lead: "The face of your shop's name and titles, and of everything else.",
    },
    {
        id: "layout",
        title: "Layout",
        lead: "How the home page opens and how products are shown.",
    },
    {
        id: "photos",
        title: "Photos",
        lead: "Choose the photos at the top of the home page and frame each one to fit.",
    },
    {
        id: "menu",
        title: "Menu and button",
        lead: "How buyers find their way around, and the button that sends them shopping.",
    },
    {
        id: "words",
        title: "Words",
        lead: "The line under your shop's name and a few words about you.",
    },
    {
        id: "order",
        title: "Order buttons",
        lead: "Where buyers land when they press “Order”.",
    },
    {
        id: "publish",
        title: "Publish",
        lead: "Save your changes and put the website online.",
    },
];

/** How long after the last change the draft is sent. */
const DRAFT_DELAY = 1200;

/** Keeps the editor's unsaved changes on the server (keepalive: it still arrives while the tab closes). */
function sendDraft(data: FormData | null, keepalive = false): Promise<Response> {
    return fetch(route(data ? "website.draft.save" : "website.draft.discard"), {
        method: data ? "POST" : "DELETE",
        keepalive,
        credentials: "same-origin",
        headers: {
            "Content-Type": "application/json",
            Accept: "application/json",
            "X-Requested-With": "XMLHttpRequest",
            "X-XSRF-TOKEN": xsrfToken(),
        },
        body: data ? JSON.stringify(data) : undefined,
    });
}

/**
 * The website editor, in its own tab: the website fills the screen and updates as the owner works through the steps.
 * The website changes only on "Save"; until then every change is kept as a draft a moment after it is made (and as
 * the tab closes), so leaving by accident loses nothing and the editor picks up there next time.
 */
export default function WebsiteStudio({
    website,
    host,
    templates,
    recommendedTemplate,
    fonts,
    channels,
    heroProducts,
    draft,
}: Props) {
    const t = useT();
    const shopName = usePage().props.shop?.name ?? "";
    const [step, setStep] = useState(0);
    // The menu shows open in the preview after the owner picks where it slides in from, until they move on.
    const [menuOpen, setMenuOpen] = useState(false);
    const [device, setDevice] = useState<"computer" | "phone">(() =>
        window.matchMedia("(min-width: 1024px)").matches ? "computer" : "phone",
    );
    const form = useForm<FormData>({
        template: website.template,
        look: website.look ?? {},
        hero_photos: website.heroPhotos ?? [],
        logo: website.logo,
        tagline: website.tagline,
        about: website.about,
        show_sold_out: website.showSoldOut,
        contacts: website.contacts,
    });
    const current = STEPS[step];

    useEffect(() => setMenuOpen(false), [step]);
    const address = website.url ?? host.address;
    const publishing = website.status === "publishing";

    // While it goes online, check every few seconds how it went.
    const { start, stop } = usePoll(
        2500,
        { only: ["website"] },
        { autoStart: false },
    );

    useEffect(() => {
        if (publishing) {
            start();
        } else {
            stop();
        }
    }, [publishing, start, stop]);

    // What the server holds: the draft last sent (null: none), so nothing is sent twice.
    const sent = useRef<string | null>(null);

    // A draft from last time: the editor opens with it (the saved website stays the form's starting point).
    const [restored, setRestored] = useState<string | null>(null);

    useEffect(() => {
        if (draft) {
            const { savedAt, ...data } = draft;
            const restoredData = {
                ...data,
                look: data.look ?? {},
                hero_photos: data.hero_photos ?? [],
            };
            form.setData(restoredData);
            // Already on the server: not sent again until something changes.
            sent.current = JSON.stringify(restoredData);
            setRestored(savedAt);
        }
        // Once, on opening.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    const [draftState, setDraftState] = useState<"idle" | "saving" | "saved">(
        "idle",
    );
    const dataJson = JSON.stringify(form.data);
    const latest = useRef({ data: form.data, json: dataJson, dirty: form.isDirty });
    latest.current = { data: form.data, json: dataJson, dirty: form.isDirty };

    const syncDraft = (keepalive = false) => {
        const { data, json, dirty } = latest.current;

        if (dirty && sent.current !== json) {
            sent.current = json;
            setDraftState("saving");
            sendDraft(data, keepalive)
                .then((response) => setDraftState(response.ok ? "saved" : "idle"))
                .catch(() => {
                    sent.current = null;
                    setDraftState("idle");
                });
        } else if (!dirty && sent.current !== null) {
            // Every change undone by hand: nothing left to keep.
            sent.current = null;
            setDraftState("idle");
            sendDraft(null, keepalive).catch(() => undefined);
        }
    };

    // A moment after each change.
    useEffect(() => {
        if (form.processing) {
            return;
        }

        const timer = window.setTimeout(() => syncDraft(), DRAFT_DELAY);

        return () => window.clearTimeout(timer);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [dataJson, form.isDirty, form.processing]);

    // Right away when the tab is hidden or closed (switching apps on a phone, closing the tab, the browser quitting).
    useEffect(() => {
        const flush = () => {
            if (document.visibilityState === "hidden") {
                syncDraft(true);
            }
        };
        const onPageHide = () => syncDraft(true);
        document.addEventListener("visibilitychange", flush);
        window.addEventListener("pagehide", onPageHide);

        return () => {
            document.removeEventListener("visibilitychange", flush);
            window.removeEventListener("pagehide", onPageHide);
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    // Closing the tab asks first only while the latest changes have not reached the draft yet.
    useEffect(() => {
        if (!form.isDirty || draftState === "saved") {
            return;
        }

        const warn = (event: BeforeUnloadEvent) => {
            syncDraft(true);
            event.preventDefault();
        };
        window.addEventListener("beforeunload", warn);

        return () => window.removeEventListener("beforeunload", warn);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [form.isDirty, draftState]);

    // A change after the draft was sent makes it out of date again.
    useEffect(() => {
        if (sent.current !== dataJson && draftState === "saved") {
            setDraftState("idle");
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [dataJson]);

    const discardDraft = () => {
        sent.current = null;
        setDraftState("idle");
        setRestored(null);
        form.reset();
        sendDraft(null).catch(() => undefined);
    };

    const save = (then?: () => void) =>
        form.put(route("website.update"), {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => {
                form.setDefaults();
                // Saving clears the draft on the server too.
                sent.current = null;
                setDraftState("idle");
                setRestored(null);
                then?.();
            },
        });

    const publish = () => {
        const post = () =>
            router.post(
                route("website.publish"),
                {},
                { preserveScroll: true, preserveState: true },
            );

        if (form.isDirty) {
            save(post);
        } else {
            post();
        }
    };

    const close = () => {
        // Opened from the website page: closing the tab returns there. Opened directly: go to the website page.
        if (window.opener) {
            window.close();
        } else {
            router.visit(route("website.index"));
        }
    };

    const patch: PreviewPatch = {
        template: form.data.template,
        look: form.data.look,
        heroPhotos: form.data.hero_photos.map((photo) => ({
            ...photo,
            srcset: null,
        })),
        logo: form.data.logo,
        tagline: form.data.tagline,
        about: form.data.about,
        showSoldOut: form.data.show_sold_out,
        contacts: form.data.contacts,
    };
    const setLook = (look: Look) => form.setData("look", look);

    return (
        <div className="fixed inset-0 flex flex-col bg-canvas text-fg">
            <Head title={t("Edit the website")} />

            <header className="flex h-14 shrink-0 items-center gap-2 border-b border-separator bg-surface px-2 sm:gap-3 sm:px-4">
                <button
                    type="button"
                    onClick={close}
                    className="pressable flex size-10 shrink-0 items-center justify-center rounded-full text-fg-2 hover:bg-surface-2 hover:text-fg"
                    aria-label={t("Close the editor")}
                    title={t("Close the editor")}
                >
                    <X className="size-5" />
                </button>
                <div className="min-w-0 flex-1">
                    <p className="truncate text-callout font-semibold">
                        {t("Edit the website")}
                    </p>
                    <p className="truncate text-caption text-fg-3">
                        {address.replace(/^https?:\/\//, "")}
                    </p>
                </div>

                <SegmentedControl
                    label={t("Preview")}
                    value={device}
                    onChange={setDevice}
                    className="hidden sm:flex"
                    options={[
                        {
                            value: "computer",
                            label: <Laptop className="size-4" />,
                            ariaLabel: t("Computer"),
                        },
                        {
                            value: "phone",
                            label: <Smartphone className="size-4" />,
                            ariaLabel: t("Phone"),
                        },
                    ]}
                />

                {website.isPublic && !publishing && (
                    <a
                        href={address}
                        target="_blank"
                        rel="noopener"
                        className="pressable hidden h-10 items-center gap-1.5 rounded-lg px-3 text-footnote font-semibold text-fg-2 hover:bg-surface-2 hover:text-fg md:inline-flex"
                    >
                        <ExternalLink className="size-4" />
                        {t("Open the website")}
                    </a>
                )}

                {form.isDirty && (
                    <span
                        className="hidden text-caption text-fg-3 lg:block"
                        aria-live="polite"
                    >
                        {draftState === "saved"
                            ? t("Draft kept")
                            : draftState === "saving"
                              ? t("Keeping a draft…")
                              : t("Not saved")}
                    </span>
                )}

                <Button
                    size="sm"
                    variant={form.isDirty ? "primary" : "secondary"}
                    disabled={!form.isDirty}
                    loading={form.processing}
                    icon={
                        form.isDirty ? undefined : <Check className="size-4" />
                    }
                    onClick={() => save()}
                >
                    {form.isDirty ? t("Save") : t("Saved")}
                </Button>
            </header>

            <div className="flex min-h-0 flex-1 flex-col lg:flex-row">
                <aside className="order-2 flex min-h-0 flex-1 flex-col border-separator bg-surface lg:order-1 lg:w-[26rem] lg:flex-none lg:border-r">
                    <StepBar step={step} onStep={setStep} />

                    {restored && form.isDirty && (
                        <div className="flex shrink-0 items-start gap-3 border-b border-separator bg-accent-soft px-5 py-3 sm:px-6">
                            <History className="mt-0.5 size-4 shrink-0 text-accent" />
                            <p className="min-w-0 flex-1 text-footnote text-pretty text-fg">
                                {t(
                                    "Your unsaved changes from :time are back. Save them, or start again from the saved website.",
                                    { time: restored },
                                )}
                            </p>
                            <button
                                type="button"
                                onClick={discardDraft}
                                className="pressable -my-1 shrink-0 rounded-lg px-2 py-1 text-footnote font-semibold text-accent hover:bg-accent/10"
                            >
                                {t("Discard")}
                            </button>
                        </div>
                    )}

                    <div className="scroll-area min-h-0 flex-1 overflow-y-auto px-5 pt-5 pb-8 sm:px-6">
                        <div
                            key={current.id}
                            className="enter-fade flex flex-col gap-5"
                        >
                            <div className="flex flex-col gap-1.5">
                                <p className="text-footnote text-fg-3 tabular-nums">
                                    {t("Step :step of :total", {
                                        step: step + 1,
                                        total: STEPS.length,
                                    })}
                                </p>
                                <h1 className="text-title text-balance">
                                    {t(current.title)}
                                </h1>
                                <p className="text-callout text-pretty text-fg-2">
                                    {t(current.lead)}
                                </p>
                            </div>

                            {current.id === "template" && (
                                <TemplateStep
                                    templates={templates}
                                    recommended={recommendedTemplate}
                                    value={form.data.template}
                                    onChange={(id) =>
                                        form.setData("template", id)
                                    }
                                />
                            )}
                            {current.id === "colors" && (
                                <ResettableLook
                                    look={form.data.look}
                                    keys={["accent", "theme"]}
                                    onChange={setLook}
                                >
                                    <ColorControls
                                        template={form.data.template}
                                        look={form.data.look}
                                        disabled={false}
                                        onChange={setLook}
                                    />
                                </ResettableLook>
                            )}
                            {current.id === "type" && (
                                <ResettableLook
                                    look={form.data.look}
                                    keys={[
                                        "titleFont",
                                        "titleWeight",
                                        "titleCase",
                                        "titleSpacing",
                                        "bodyFont",
                                        "textSize",
                                    ]}
                                    onChange={setLook}
                                >
                                    <TypeControls
                                        template={form.data.template}
                                        look={form.data.look}
                                        fonts={fonts}
                                        disabled={false}
                                        onChange={setLook}
                                    />
                                </ResettableLook>
                            )}
                            {current.id === "layout" && (
                                <ResettableLook
                                    look={form.data.look}
                                    keys={[
                                        "hero",
                                        "corners",
                                        "photo",
                                        "cards",
                                        "columns",
                                    ]}
                                    onChange={setLook}
                                >
                                    <LayoutControls
                                        template={form.data.template}
                                        look={form.data.look}
                                        disabled={false}
                                        onChange={setLook}
                                    />
                                </ResettableLook>
                            )}
                            {current.id === "photos" && (
                                <HeroPhotoControls
                                    hero={
                                        resolveTemplate(
                                            form.data.template,
                                            form.data.look,
                                        ).hero
                                    }
                                    photos={form.data.hero_photos}
                                    products={heroProducts}
                                    onChange={(photos) =>
                                        form.setData("hero_photos", photos)
                                    }
                                    onGoToLayout={() =>
                                        setStep(
                                            STEPS.findIndex(
                                                (item) => item.id === "layout",
                                            ),
                                        )
                                    }
                                />
                            )}
                            {current.id === "menu" && (
                                <ResettableLook
                                    look={form.data.look}
                                    keys={[
                                        "nav",
                                        "menu",
                                        "ctaLabel",
                                        "ctaStyle",
                                        "ctaTarget",
                                        "ctaSecond",
                                    ]}
                                    onChange={setLook}
                                >
                                    <NavigationControls
                                        template={form.data.template}
                                        look={form.data.look}
                                        disabled={false}
                                        onChange={setLook}
                                        onShowMenu={() => setMenuOpen(true)}
                                    />
                                    <Button
                                        variant="secondary"
                                        onClick={() => setMenuOpen((open) => !open)}
                                    >
                                        {menuOpen
                                            ? t("Hide the menu")
                                            : t("Show the menu")}
                                    </Button>
                                </ResettableLook>
                            )}
                            {current.id === "words" && (
                                <div className="flex flex-col gap-4">
                                    {website.logoUpload && (
                                        <LogoControls
                                            logo={form.data.logo}
                                            name={shopName}
                                            onChange={(logo) =>
                                                form.setData("logo", logo)
                                            }
                                        />
                                    )}
                                    <TextField
                                        label={t("Short line under the name")}
                                        value={form.data.tagline}
                                        onChange={(event) =>
                                            form.setData(
                                                "tagline",
                                                event.target.value,
                                            )
                                        }
                                        placeholder={t(
                                            "e.g. Dresses and more, delivered across Georgia",
                                        )}
                                        maxLength={120}
                                        error={form.errors.tagline}
                                    />
                                    <TextArea
                                        label={t("About the shop")}
                                        value={form.data.about}
                                        onChange={(event) =>
                                            form.setData(
                                                "about",
                                                event.target.value,
                                            )
                                        }
                                        rows={5}
                                        maxLength={600}
                                        error={form.errors.about}
                                    />
                                    <p className="-mt-2 px-1 text-footnote text-fg-3">
                                        {t(
                                            "A few words buyers read at the bottom of the page.",
                                        )}
                                    </p>
                                    <Toggle
                                        checked={form.data.show_sold_out}
                                        onChange={(checked) =>
                                            form.setData(
                                                "show_sold_out",
                                                checked,
                                            )
                                        }
                                        label={t("Show sold-out items")}
                                        description={t(
                                            'Shown greyed out with "Sold out", so buyers can still ask about them.',
                                        )}
                                    />
                                </div>
                            )}
                            {current.id === "order" && (
                                <div className="flex flex-col gap-4">
                                    <p className="text-footnote text-pretty text-fg-2">
                                        {t(
                                            "Buyers press one, the item's link is copied, and the chat with you opens. They paste it, and you know which item they want.",
                                        )}
                                    </p>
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
                                            checked={
                                                form.data.contacts[channel]
                                            }
                                            disabled={false}
                                            onChange={(checked) =>
                                                form.setData("contacts", {
                                                    ...form.data.contacts,
                                                    [channel]: checked,
                                                })
                                            }
                                        />
                                    ))}
                                </div>
                            )}
                            {current.id === "publish" && (
                                <PublishStep
                                    website={website}
                                    address={address}
                                    dirty={form.isDirty}
                                    busy={form.processing || publishing}
                                    onPublish={publish}
                                    template={form.data.template}
                                />
                            )}
                        </div>
                    </div>

                    <footer className="flex shrink-0 items-center gap-2 border-t border-separator px-4 py-3 pb-[max(0.75rem,var(--safe-bottom))] sm:px-6">
                        <Button
                            variant="ghost"
                            disabled={step === 0}
                            onClick={() => setStep(step - 1)}
                        >
                            {t("Back")}
                        </Button>
                        <span className="flex-1" />
                        {step < STEPS.length - 1 && (
                            <Button onClick={() => setStep(step + 1)}>
                                {t("Next: :step", {
                                    step: t(STEPS[step + 1].title),
                                })}
                            </Button>
                        )}
                    </footer>
                </aside>

                <main className="order-1 flex h-[42dvh] shrink-0 flex-col bg-surface-2 p-3 sm:p-5 lg:order-2 lg:h-auto lg:min-w-0 lg:flex-1 lg:p-8">
                    <SitePreview
                        patch={patch}
                        device={device}
                        menuOpen={menuOpen}
                        fill
                    />
                </main>
            </div>
        </div>
    );
}

/** The steps as a row of segments: the current one filled, the rest tappable to jump there. */
function StepBar({
    step,
    onStep,
}: {
    step: number;
    onStep: (step: number) => void;
}) {
    const t = useT();

    return (
        <nav
            aria-label={t("Steps")}
            className="shrink-0 border-b border-separator px-5 pt-4 pb-3 sm:px-6"
        >
            <ol className="flex gap-1.5">
                {STEPS.map((item, index) => (
                    <li key={item.id} className="min-w-0 flex-1">
                        <button
                            type="button"
                            onClick={() => onStep(index)}
                            aria-current={index === step ? "step" : undefined}
                            aria-label={`${index + 1}. ${t(item.title)}`}
                            title={t(item.title)}
                            className="group flex w-full flex-col gap-2 py-1 outline-offset-4"
                        >
                            <span
                                className={cn(
                                    "h-1 w-full rounded-full transition-colors duration-200",
                                    index <= step
                                        ? "bg-accent"
                                        : "bg-surface-3 group-hover:bg-fg/20",
                                )}
                            />
                        </button>
                    </li>
                ))}
            </ol>
        </nav>
    );
}

function TemplateStep({
    templates,
    recommended,
    value,
    onChange,
}: {
    templates: TemplateId[];
    recommended: TemplateId;
    value: TemplateId;
    onChange: (id: TemplateId) => void;
}) {
    const t = useT();

    return (
        <div className="flex flex-col gap-4">
            <div className="grid grid-cols-2 gap-3">
                {templates.map((id) => (
                    <TemplateOption
                        key={id}
                        id={id}
                        selected={value === id}
                        recommended={id === recommended}
                        disabled={false}
                        onSelect={() => onChange(id)}
                    />
                ))}
            </div>
            <div className="rounded-xl bg-surface-2 px-4 py-3">
                <p className="text-callout font-semibold">
                    {t(TEMPLATES[value].name)}
                </p>
                <p className="mt-0.5 text-footnote text-pretty text-fg-2">
                    {t(TEMPLATES[value].blurb)}
                </p>
                {value === recommended && (
                    <p className="mt-1.5 text-footnote font-semibold text-accent">
                        {t("Made for your shop")}
                    </p>
                )}
            </div>
        </div>
    );
}

/** A step's controls, with a way back to the template's own choices for just this step. */
function ResettableLook({
    look,
    keys,
    onChange,
    children,
}: {
    look: Look;
    keys: (keyof Look)[];
    onChange: (look: Look) => void;
    children: ReactNode;
}) {
    const t = useT();
    const changed = keys.some(
        (key) => look[key] !== null && look[key] !== undefined,
    );

    return (
        <div className="flex flex-col gap-5">
            {children}
            {changed && (
                <button
                    type="button"
                    onClick={() =>
                        onChange(
                            Object.fromEntries(
                                Object.entries(look).filter(
                                    ([key]) =>
                                        !keys.includes(key as keyof Look),
                                ),
                            ) as Look,
                        )
                    }
                    className="pressable flex h-10 items-center gap-1.5 self-start rounded-lg px-3 text-footnote font-semibold text-fg-2 hover:bg-surface-2 hover:text-fg"
                >
                    <RotateCcw className="size-4" />
                    {t("Back to the template")}
                </button>
            )}
        </div>
    );
}

const STATUS_TEXT: Record<Status, string> = {
    draft: "Not published yet",
    publishing: "Publishing…",
    live: "Live",
    failed: "Last publish failed",
    offline: "Offline",
};

function PublishStep({
    website,
    address,
    dirty,
    busy,
    template,
    onPublish,
}: {
    website: Props["website"];
    address: string;
    dirty: boolean;
    busy: boolean;
    template: TemplateId;
    onPublish: () => void;
}) {
    const t = useT();
    const live = website.isPublic && website.status !== "publishing";

    return (
        <div className="flex flex-col gap-5">
            <dl className="flex flex-col divide-y divide-separator rounded-xl bg-surface-2">
                <Fact label={t("Address")}>
                    <span className="break-all">
                        {address.replace(/^https?:\/\//, "")}
                    </span>
                </Fact>
                <Fact label={t("Template")}>{t(TEMPLATES[template].name)}</Fact>
                <Fact label={t("Status")}>
                    {t(STATUS_TEXT[website.status])}
                    {website.publishedAt && live && (
                        <span className="block text-footnote font-normal text-fg-3">
                            {t("Published :time", {
                                time: website.publishedAt,
                            })}
                        </span>
                    )}
                </Fact>
            </dl>

            {website.status === "failed" && website.error && (
                <p className="rounded-xl bg-danger-soft px-4 py-3 text-footnote text-pretty text-danger">
                    {website.error}
                </p>
            )}

            <Button size="lg" fullWidth loading={busy} onClick={onPublish}>
                {dirty
                    ? t("Save and publish")
                    : website.isPublic && website.status !== "offline"
                      ? t("Publish again")
                      : t("Publish website")}
            </Button>
            <p className="text-footnote text-pretty text-fg-3">
                {t(
                    "Products, prices and stock update on the website by themselves.",
                )}
            </p>

            {live && (
                <a
                    href={address}
                    target="_blank"
                    rel="noopener"
                    className="pressable flex h-11 items-center justify-center gap-2 rounded-xl bg-surface-2 text-footnote font-semibold hover:bg-surface-3"
                >
                    <ExternalLink className="size-4" />
                    {t("Open the website")}
                </a>
            )}
        </div>
    );
}

function Fact({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div className="flex items-baseline justify-between gap-4 px-4 py-3">
            <dt className="shrink-0 text-footnote text-fg-3">{label}</dt>
            <dd className="min-w-0 text-right text-callout font-semibold">
                {children}
            </dd>
        </div>
    );
}
