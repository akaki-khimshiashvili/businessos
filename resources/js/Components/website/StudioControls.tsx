import { Check, Pipette, Sparkles } from "lucide-react";
import { useEffect, useRef, useState, type ReactNode } from "react";
import { FontPicker, type FontChoice } from "@/Components/website/FontPicker";
import { LinkButton } from "@/Components/ui/Button";
import { TextField } from "@/Components/ui/TextField";
import { Toggle } from "@/Components/ui/Toggle";
import { cn } from "@/lib/cn";
import { useT } from "@/lib/i18n";
import { resolveTemplate, TEMPLATES, type Look } from "@/storefront/themes";
import type { Channel, PreviewPatch, TemplateId } from "@/storefront/types";

/*
 * The pieces of the website editor (Website → Edit the website, opened in its own tab) and the overview page: the
 * template picker, the style controls split by step (colors, type, layout), the order buttons, and the live preview.
 * Every control starts at the template's own choice; a change shows in the preview at once.
 */

/** A small drawing of each template: its background, title face, accent and photo shape. */
export function TemplateOption({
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
export const ACCENTS = [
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

/** Step: the accent color and light or dark. */
export function ColorControls({
    template,
    look,
    disabled,
    onChange,
}: {
    template: TemplateId;
    look: Look;
    disabled: boolean;
    onChange: (look: Look) => void;
}) {
    const t = useT();
    const base = TEMPLATES[template];
    const set = <K extends keyof Look>(key: K, value: Look[K]) =>
        onChange({ ...look, [key]: value });

    return (
        <div className="flex flex-col gap-5">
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
        </div>
    );
}

/** Step: the title face, its weight, case and spacing, and the body text. */
export function TypeControls({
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
    const current = resolveTemplate(template, look);
    const set = <K extends keyof Look>(key: K, value: Look[K]) =>
        onChange({ ...look, [key]: value });

    return (
        <div className="flex flex-col gap-5">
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
        </div>
    );
}

/** Step: the top of the home page, corners, photo shape, cards and products per row. */
export function LayoutControls({
    template,
    look,
    disabled,
    onChange,
}: {
    template: TemplateId;
    look: Look;
    disabled: boolean;
    onChange: (look: Look) => void;
}) {
    const t = useT();
    const base = TEMPLATES[template];
    const current = resolveTemplate(template, look);
    const set = <K extends keyof Look>(key: K, value: Look[K]) =>
        onChange({ ...look, [key]: value });
    const corners: NonNullable<Look["corners"]> =
        look.corners ??
        (base.buttonRadius === "999px"
            ? "round"
            : Number.parseInt(base.radius, 10) === 0
              ? "sharp"
              : "soft");

    return (
        <div className="flex flex-col gap-5">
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
        </div>
    );
}

/** The longest the main button's words may be (ShopWebsite::CTA_LABEL_MAX). */
export const CTA_LABEL_MAX = 24;

/**
 * The menu and the main button: how the top bar is laid out, where the menu slides in from, and the hero button's
 * words, look and destination.
 */
export function NavigationControls({
    template,
    look,
    disabled,
    onChange,
    onShowMenu,
}: {
    template: TemplateId;
    look: Look;
    disabled: boolean;
    onChange: (look: Look) => void;
    /** Show the menu in the preview (after the owner picks its side). */
    onShowMenu: () => void;
}) {
    const t = useT();
    const current = resolveTemplate(template, look);
    const set = <K extends keyof Look>(key: K, value: Look[K]) =>
        onChange({ ...look, [key]: value });

    return (
        <div className="flex flex-col gap-5">
            <StyleRow
                label={t("Top bar on a computer")}
                hint={
                    current.nav === "mega"
                        ? t("“Products” opens a panel with every category, like big fashion stores.")
                        : t("Your shop's name in the middle, and a menu button on every screen.")
                }
            >
                <Choices
                    value={current.nav ?? "mega"}
                    disabled={disabled}
                    onChange={(value) => set("nav", value)}
                    options={[
                        { value: "mega", label: <BarSketch kind="mega">{t("Products panel")}</BarSketch> },
                        { value: "centered", label: <BarSketch kind="centered">{t("Centered name")}</BarSketch> },
                    ]}
                />
            </StyleRow>

            <StyleRow
                label={t("Menu opens from")}
                hint={
                    current.nav === "centered"
                        ? t("On every screen.")
                        : t("On phones and tablets, from the menu button.")
                }
            >
                <Choices
                    value={current.menu ?? "left"}
                    disabled={disabled}
                    onChange={(value) => {
                        set("menu", value);
                        onShowMenu();
                    }}
                    options={[
                        { value: "left", label: <SideSketch side="left">{t("Left")}</SideSketch> },
                        { value: "right", label: <SideSketch side="right">{t("Right")}</SideSketch> },
                        { value: "top", label: <SideSketch side="top">{t("Top")}</SideSketch> },
                    ]}
                />
            </StyleRow>

            <StyleRow
                label={t("Main button")}
                hint={t("The button at the top of the home page. Leave it empty for “Shop now”.")}
            >
                <TextField
                    label={t("Button text")}
                    value={look.ctaLabel ?? ""}
                    disabled={disabled}
                    maxLength={CTA_LABEL_MAX}
                    placeholder={t("Shop now")}
                    onChange={(event) =>
                        set("ctaLabel", event.target.value === "" ? null : event.target.value)
                    }
                />
                <p className="-mt-1 px-1 text-right text-caption text-fg-3 tabular-nums">
                    {(look.ctaLabel ?? "").length} / {CTA_LABEL_MAX}
                </p>
            </StyleRow>

            <StyleRow label={t("Button leads to")}>
                <Choices
                    value={current.ctaTarget ?? "shop"}
                    disabled={disabled}
                    onChange={(value) => set("ctaTarget", value)}
                    options={[
                        { value: "shop", label: t("All products") },
                        { value: "new", label: t("New in") },
                        { value: "sale", label: t("On sale") },
                    ]}
                />
            </StyleRow>

            <StyleRow label={t("Button look")}>
                <Choices
                    value={current.ctaStyle ?? "solid"}
                    disabled={disabled}
                    onChange={(value) => set("ctaStyle", value)}
                    options={[
                        { value: "solid", label: <ButtonSketch kind="solid">{t("Filled")}</ButtonSketch> },
                        { value: "outline", label: <ButtonSketch kind="outline">{t("Outlined")}</ButtonSketch> },
                        { value: "underline", label: <ButtonSketch kind="underline">{t("Underlined")}</ButtonSketch> },
                    ]}
                />
            </StyleRow>

            <StyleRow
                label={t("Second button")}
                hint={t("Shown only while something is on sale.")}
            >
                <Choices
                    value={current.ctaSecond ?? "sale"}
                    disabled={disabled}
                    onChange={(value) => set("ctaSecond", value)}
                    options={[
                        { value: "sale", label: t("“On sale”") },
                        { value: "none", label: t("None") },
                    ]}
                />
            </StyleRow>
        </div>
    );
}

/** A tiny drawing of a top bar: where the name and the links sit. */
function BarSketch({ kind, children }: { kind: "mega" | "centered"; children: ReactNode }) {
    return (
        <span className="flex items-center gap-2">
            <span className="flex h-4 w-7 items-center gap-[2px] rounded-[3px] border-[1.5px] border-current px-[2px] opacity-80" aria-hidden="true">
                {kind === "centered" ? (
                    <span className="mx-auto h-[2px] w-2.5 rounded-full bg-current" />
                ) : (
                    <>
                        <span className="h-[2px] w-2 rounded-full bg-current" />
                        <span className="h-[2px] w-1 rounded-full bg-current opacity-60" />
                    </>
                )}
            </span>
            {children}
        </span>
    );
}

/** A tiny drawing of a screen with the menu panel on one side. */
function SideSketch({ side, children }: { side: "left" | "right" | "top"; children: ReactNode }) {
    return (
        <span className="flex items-center gap-2">
            <span className="relative block h-4 w-5 overflow-hidden rounded-[3px] border-[1.5px] border-current opacity-80" aria-hidden="true">
                <span
                    className={cn(
                        "absolute bg-current",
                        side === "left" && "inset-y-0 left-0 w-2",
                        side === "right" && "inset-y-0 right-0 w-2",
                        side === "top" && "inset-x-0 top-0 h-1.5",
                    )}
                />
            </span>
            {children}
        </span>
    );
}

/** A tiny drawing of a button in each look. */
function ButtonSketch({ kind, children }: { kind: "solid" | "outline" | "underline"; children: ReactNode }) {
    return (
        <span className="flex items-center gap-2">
            <span
                className={cn(
                    "block h-2.5 w-5 opacity-80",
                    kind === "solid" && "rounded-[3px] bg-current",
                    kind === "outline" && "rounded-[3px] border-[1.5px] border-current",
                    kind === "underline" && "h-[2px] self-end rounded-full bg-current mb-0.5",
                )}
                aria-hidden="true"
            />
            {children}
        </span>
    );
}

export function StyleRow({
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
export function Choices<T extends string>({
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
export const FONT_SAMPLE = "ახალი კოლექცია · New Collection";
export const BODY_SAMPLE = "მიწოდება მთელ საქართველოში. Free delivery.";

/** A small drawing of a corner or photo shape next to its name. */
export function Shape({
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

export function Swatch({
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

export const CHANNEL_INFO: Record<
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

export function ChannelToggle({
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

/** The size the computer preview is drawn at, then scaled down to fit. */
const DESKTOP = { width: 1280, height: 800 };

/**
 * The website as buyers see it, with the unsaved changes sent in as they are made (patch null: the saved website).
 * "Computer" draws it at desktop size and scales it to fit; "Phone" draws it in a phone-sized frame.
 */
export function SitePreview({
    patch,
    device,
    reloadKey = 0,
    fill = false,
    menuOpen = false,
}: {
    patch: PreviewPatch | null;
    /** Show the website's menu open (while the owner picks where it slides in from). */
    menuOpen?: boolean;
    device: "phone" | "computer";
    /** Bump to load the page again (after the saved website changed). */
    reloadKey?: number;
    /** Fill the space it is given (the editor) instead of sitting in a card. */
    fill?: boolean;
}) {
    const t = useT();
    const frame = useRef<HTMLIFrameElement>(null);
    const box = useRef<HTMLDivElement>(null);
    const [size, setSize] = useState({ width: 0, height: 0 });
    const latest = useRef(patch);
    latest.current = patch;

    const send = () => {
        if (latest.current) {
            frame.current?.contentWindow?.postMessage(
                { type: "businessos:preview", patch: latest.current },
                window.location.origin,
            );
        }
    };

    useEffect(send, [patch]);

    const menuRef = useRef(menuOpen);
    menuRef.current = menuOpen;
    const sendMenu = () =>
        frame.current?.contentWindow?.postMessage(
            { type: "businessos:menu", open: menuRef.current },
            window.location.origin,
        );

    useEffect(sendMenu, [menuOpen]);

    useEffect(() => {
        const onMessage = (event: MessageEvent) =>
            event.origin === window.location.origin &&
            event.data?.type === "businessos:ready" &&
            (send(), menuRef.current && sendMenu());
        window.addEventListener("message", onMessage);

        return () => window.removeEventListener("message", onMessage);
    }, []);

    useEffect(() => {
        if (!box.current) {
            return;
        }

        const observer = new ResizeObserver(([entry]) =>
            setSize({
                width: entry.contentRect.width,
                height: entry.contentRect.height,
            }),
        );
        observer.observe(box.current);

        return () => observer.disconnect();
    }, []);

    // In the editor the computer view fits the space both ways; in a card it fits the width.
    const scale =
        size.width === 0
            ? 0.5
            : Math.min(
                  1,
                  size.width / DESKTOP.width,
                  fill ? size.height / DESKTOP.height : Infinity,
              );
    const src = route("website.preview", undefined, false);

    return (
        <div
            ref={box}
            className={cn(
                "relative flex min-h-0 items-center justify-center",
                fill ? "size-full" : "",
            )}
        >
            {device === "phone" ? (
                <iframe
                    key={`phone-${reloadKey}`}
                    ref={frame}
                    src={src}
                    title={t("Preview")}
                    className={cn(
                        "w-97.5 max-w-full rounded-[2.25rem] border-[6px] border-fg/90 bg-white shadow-raised",
                        fill ? "h-[min(52rem,100%)]" : "h-168 max-h-[75dvh]",
                    )}
                />
            ) : (
                <div
                    className="overflow-hidden rounded-xl shadow-raised"
                    style={{
                        width: DESKTOP.width * scale,
                        height: (fill ? DESKTOP.height : 820) * scale,
                    }}
                >
                    <iframe
                        key={`computer-${reloadKey}`}
                        ref={frame}
                        src={src}
                        title={t("Preview")}
                        style={{
                            width: DESKTOP.width,
                            height: fill ? DESKTOP.height : 820,
                            transform: `scale(${scale})`,
                            transformOrigin: "top left",
                        }}
                        className="bg-white"
                    />
                </div>
            )}
        </div>
    );
}
