import { Check, ChevronDown } from "lucide-react";
import { useEffect, useId, useMemo, useRef, useState, type KeyboardEvent } from "react";
import { cn } from "@/lib/cn";
import { useT } from "@/lib/i18n";

export interface FontChoice {
    id: string;
    name: string;
    group: "georgian" | "sans" | "display" | "serif" | "script" | "mono";
    /** Has its own Georgian letters (the others draw Georgian in Noto Sans / Serif Georgian). */
    georgian: boolean;
    stack: string;
    stretch: string;
    /** Its stylesheet, loaded when the picker opens (for the samples). */
    url: string | null;
}

const GROUPS: { id: FontChoice["group"]; label: string }[] = [
    { id: "georgian", label: "With their own Georgian letters" },
    { id: "sans", label: "Sans" },
    { id: "display", label: "Bold and condensed" },
    { id: "serif", label: "Serif" },
    { id: "script", label: "Handwritten" },
    { id: "mono", label: "Typewriter" },
];

/** Loads every font's stylesheet once, so the picker shows each in its own face. */
function loadAll(fonts: FontChoice[]): void {
    for (const font of fonts) {
        if (font.url && !document.querySelector(`link[data-font-sample="${font.id}"]`)) {
            const link = document.createElement("link");
            link.rel = "stylesheet";
            link.href = font.url;
            link.dataset.fontSample = font.id;
            document.head.append(link);
        }
    }
}

/**
 * A font picker: a list of every website font, each drawn in its own face with a sample in Georgian and Latin, grouped
 * (the ones with their own Georgian letters first). Arrow keys move, Enter picks, Escape closes.
 */
export function FontPicker({ fonts, value, onChange, label, sample, disabled = false }: { fonts: FontChoice[]; value: string; onChange: (id: string) => void; label: string; sample: string; disabled?: boolean }) {
    const t = useT();
    const [open, setOpen] = useState(false);
    const [active, setActive] = useState(value);
    const root = useRef<HTMLDivElement>(null);
    const list = useRef<HTMLUListElement>(null);
    const id = useId();
    const current = fonts.find((font) => font.id === value) ?? fonts[0];
    const ordered = useMemo(() => GROUPS.flatMap((group) => fonts.filter((font) => font.group === group.id)), [fonts]);

    // The current font's own face shows on the button from the start.
    useEffect(() => loadAll(fonts.filter((font) => font.id === value)), [fonts, value]);

    useEffect(() => {
        if (!open) {
            return;
        }

        loadAll(fonts);
        setActive(value);
        // The chosen one in view, without a jump of the page.
        requestAnimationFrame(() => list.current?.querySelector<HTMLElement>(`[data-id="${CSS.escape(value)}"]`)?.scrollIntoView({ block: "nearest" }));

        const onPointer = (event: PointerEvent) => !root.current?.contains(event.target as Node) && setOpen(false);
        document.addEventListener("pointerdown", onPointer);

        return () => document.removeEventListener("pointerdown", onPointer);
    }, [open, fonts, value]);

    const move = (by: number) => {
        const index = Math.max(0, ordered.findIndex((font) => font.id === active));
        const next = ordered[Math.min(ordered.length - 1, Math.max(0, index + by))];
        setActive(next.id);
        list.current?.querySelector<HTMLElement>(`[data-id="${CSS.escape(next.id)}"]`)?.scrollIntoView({ block: "nearest" });
    };

    const onKeyDown = (event: KeyboardEvent) => {
        if (!open && ["ArrowDown", "ArrowUp", "Enter", " "].includes(event.key)) {
            event.preventDefault();
            setOpen(true);

            return;
        }

        if (!open) {
            return;
        }

        if (event.key === "ArrowDown" || event.key === "ArrowUp") {
            event.preventDefault();
            move(event.key === "ArrowDown" ? 1 : -1);
        } else if (event.key === "Home" || event.key === "End") {
            event.preventDefault();
            move(event.key === "Home" ? -ordered.length : ordered.length);
        } else if (event.key === "Enter" || event.key === " ") {
            event.preventDefault();
            onChange(active);
            setOpen(false);
        } else if (event.key === "Escape" || event.key === "Tab") {
            setOpen(false);
        }
    };

    return (
        <div ref={root} className="relative" onKeyDown={onKeyDown}>
            <button
                type="button"
                disabled={disabled}
                onClick={() => setOpen((shown) => !shown)}
                aria-haspopup="listbox"
                aria-expanded={open}
                aria-controls={`${id}-list`}
                aria-label={`${label}: ${current.name}`}
                className="pressable flex w-full items-center gap-3 rounded-2xl bg-surface-2 px-4 py-3 text-left shadow-[inset_0_0_0_1px_var(--line)] hover:bg-surface-3 disabled:opacity-50"
            >
                <span className="flex min-w-0 flex-1 flex-col gap-0.5">
                    <span className="flex items-center gap-2 text-footnote font-semibold text-fg-2">
                        {current.name}
                        {current.georgian && <GeorgianBadge />}
                    </span>
                    <span className="truncate text-title leading-tight text-fg" style={{ fontFamily: current.stack, fontStretch: current.stretch }}>
                        {sample}
                    </span>
                </span>
                <ChevronDown className={cn("size-5 shrink-0 text-fg-3 transition-transform duration-200", open && "rotate-180")} aria-hidden="true" />
            </button>

            <div
                className={cn(
                    "absolute inset-x-0 top-full z-40 mt-2 origin-top overflow-hidden rounded-2xl bg-surface shadow-raised ring-1 ring-separator transition-[opacity,transform] duration-150 ease-out",
                    open ? "scale-100 opacity-100" : "pointer-events-none scale-[0.98] opacity-0",
                )}
                inert={!open}
            >
                <ul ref={list} id={`${id}-list`} role="listbox" aria-label={label} className="max-h-[26rem] overflow-y-auto overscroll-contain py-2">
                    {GROUPS.map((group) => {
                        const members = fonts.filter((font) => font.group === group.id);

                        if (members.length === 0) {
                            return null;
                        }

                        return (
                            <li key={group.id} role="presentation">
                                <p className="sticky top-0 z-10 bg-surface/95 px-4 pt-3 pb-1.5 text-caption font-semibold tracking-wide text-fg-3 uppercase backdrop-blur">{t(group.label)}</p>
                                <ul role="group" aria-label={t(group.label)}>
                                    {members.map((font) => {
                                        const selected = font.id === value;

                                        return (
                                            <li
                                                key={font.id}
                                                role="option"
                                                aria-selected={selected}
                                                data-id={font.id}
                                                onPointerEnter={() => setActive(font.id)}
                                                onClick={() => {
                                                    onChange(font.id);
                                                    setOpen(false);
                                                }}
                                                className={cn("flex cursor-pointer items-center gap-3 px-4 py-2.5", active === font.id && "bg-surface-2")}
                                            >
                                                <span className="flex min-w-0 flex-1 flex-col gap-0.5">
                                                    <span className="flex items-center gap-2 text-caption font-semibold text-fg-3">
                                                        {font.name}
                                                        {font.georgian && <GeorgianBadge />}
                                                    </span>
                                                    <span className="truncate text-headline leading-snug text-fg" style={{ fontFamily: font.stack, fontStretch: font.stretch }}>
                                                        {sample}
                                                    </span>
                                                </span>
                                                {selected && <Check className="size-4.5 shrink-0 text-accent" strokeWidth={2.5} />}
                                            </li>
                                        );
                                    })}
                                </ul>
                            </li>
                        );
                    })}
                </ul>
            </div>
        </div>
    );
}

function GeorgianBadge() {
    const t = useT();

    return <span className="rounded-full bg-accent-soft px-1.5 py-px text-[0.65rem] font-semibold text-accent">{t("Georgian")}</span>;
}
