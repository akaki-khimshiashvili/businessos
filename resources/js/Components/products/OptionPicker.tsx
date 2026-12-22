import { Check, ChevronsUpDown, Plus, Search, X } from "lucide-react";
import { useId, useMemo, useState } from "react";
import { Button } from "@/Components/ui/Button";
import { Sheet } from "@/Components/ui/Sheet";
import { cn } from "@/lib/cn";
import { useT } from "@/lib/i18n";
import { colorChoices, isNearMiss, sameOption, showsColors, type OptionChoice, type OptionList } from "@/lib/optionLists";
import { useIsGeorgian } from "@/lib/shop";
import { colorKey, swatchFill } from "@/storefront/colors";

/** The same dot the website draws next to a color's name. */
export function OptionDot({ fill, className = "size-5" }: { fill: string | null | undefined; className?: string }) {
    return fill ? <span aria-hidden="true" className={cn("inline-block shrink-0 rounded-full ring-1 ring-fg/20 ring-inset", className)} style={{ background: fill }} /> : null;
}

interface SheetProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    /** What the option is called in this shop ("Size", "Material"). */
    label: string;
    list: OptionList;
    /** What is chosen now. */
    selected: string[];
    onPick: (value: string) => void;
    /** Several values can be ticked before closing. */
    multiple?: boolean;
    /** Chosen values cannot be unticked here (they are rows of the form with their own stock). */
    locked?: boolean;
    /** Offers "None" (single choice only). */
    onClear?: () => void;
    maxLength: number;
}

/**
 * Every ready value of one product option, to tap instead of type: colors with the dot buyers see, sizes in groups.
 * Only lists that can never be complete (models, flavors) let the owner add a value.
 */
export function OptionSheet({ open, onOpenChange, label, list, selected, onPick, multiple = false, locked = false, onClear, maxLength }: SheetProps) {
    const t = useT();
    const georgian = useIsGeorgian();
    const [query, setQuery] = useState("");
    const colored = showsColors(list);

    const groups = useMemo(() => {
        const plain = (value: string): OptionChoice => ({ value, names: [colorKey(value)] });

        return [
            ...(list.used.length > 0 ? [{ label: t("Used in your shop"), choices: list.used.map(plain) }] : []),
            ...(colored ? [{ label: list.groups.length > 0 || list.used.length > 0 ? t("Colors") : "", choices: colorChoices(georgian) }] : []),
            ...list.groups.map((group) => ({ label: group.label, choices: group.values.map(plain) })),
        ];
    }, [list, colored, georgian, t]);

    const count = groups.reduce((sum, group) => sum + group.choices.length, 0);
    const needle = colorKey(query);
    const all = groups.flatMap((group) => group.choices);
    const matching = needle === "" ? groups : groups.map((group) => ({ ...group, choices: group.choices.filter((choice) => choice.names.some((name) => name.includes(needle))) })).filter((group) => group.choices.length > 0);
    // Nothing contains what they typed: a slip of the finger is likelier than a new word.
    const near = needle !== "" && matching.length === 0 ? all.filter((choice) => choice.names.some((name) => isNearMiss(needle, name))).slice(0, 6) : [];
    const shown = near.length > 0 ? [{ label: t("Did you mean"), choices: near }] : matching;
    const canAdd = list.open && needle !== "" && !all.some((choice) => sameOption(list, choice.value, query));
    const isSelected = (value: string) => selected.some((item) => sameOption(list, item, value));
    const unknown = !multiple && list.kind === "color" ? selected.find((item) => !all.some((choice) => sameOption(list, choice.value, item))) : undefined;

    // A saved name that is a slip away from a real one: the right one goes first.
    const meant = unknown !== undefined && needle === "" ? all.filter((choice) => choice.names.some((name) => isNearMiss(colorKey(unknown), name))).slice(0, 2) : [];
    const sections = meant.length > 0 ? [{ label: t("Did you mean"), choices: meant }, ...shown.map((group) => (group.label === "" ? { ...group, label: t("Colors") } : group))] : shown;

    const close = (next: boolean) => {
        setQuery("");
        onOpenChange(next);
    };

    const pick = (value: string) => {
        onPick(value);

        if (multiple) {
            setQuery("");
        } else {
            close(false);
        }
    };

    return (
        <Sheet open={open} onOpenChange={close} title={label} description={colored ? t("The dot is the color buyers see on your website.") : undefined}>
            <div className="flex flex-col gap-5 pb-2">
                {(list.open || count > 24) && (
                    <div className="sticky top-0 z-10 -mx-1 bg-surface px-1 pb-1">
                        <div className="relative">
                            <Search className="pointer-events-none absolute top-1/2 left-3.5 size-4 -translate-y-1/2 text-fg-3" aria-hidden="true" />
                            <input
                                type="search"
                                value={query}
                                onChange={(event) => setQuery(event.target.value)}
                                onKeyDown={(event) => {
                                    if (event.key !== "Enter") {
                                        return;
                                    }

                                    // The sheet sits inside the product form: Enter picks the only match, it never saves the product.
                                    event.preventDefault();
                                    const matches = shown.flatMap((group) => group.choices);
                                    const exact = matches.find((choice) => choice.names.includes(needle)) ?? (matches.length === 1 && near.length === 0 ? matches[0] : undefined);

                                    if (needle !== "" && exact && !(locked && isSelected(exact.value))) {
                                        pick(exact.value);
                                    }
                                }}
                                placeholder={list.open ? t("Search or write your own") : t("Search in the list")}
                                aria-label={list.open ? t("Search or write your own") : t("Search in the list")}
                                autoComplete="off"
                                maxLength={maxLength}
                                className="h-11 w-full rounded-lg bg-surface-2 pr-3 pl-10 text-body text-fg outline-none placeholder:text-fg-3 focus-visible:shadow-[inset_0_0_0_2px_var(--accent)]"
                            />
                        </div>
                    </div>
                )}

                {unknown !== undefined && needle === "" && (
                    <p className="rounded-lg bg-warning-soft px-3.5 py-3 text-callout text-pretty text-fg">{t("“:name” is not in the list. Pick the closest color, so buyers see the right dot.", { name: unknown })}</p>
                )}

                {sections.map((group, index) => (
                    <section key={`${group.label}-${index}`} className="flex flex-col gap-2">
                        {group.label !== "" && <h3 className="text-footnote font-semibold text-fg-2">{group.label}</h3>}
                        <div className={group.choices[0]?.fill ? "grid grid-cols-2 gap-1.5 max-[359px]:grid-cols-1" : "flex flex-wrap gap-2"}>
                            {group.choices.map((choice) => {
                                const chosen = isSelected(choice.value);

                                return (
                                    <button
                                        key={choice.value}
                                        type="button"
                                        aria-pressed={chosen}
                                        disabled={locked && chosen}
                                        onClick={() => pick(choice.value)}
                                        className={cn(
                                            "pressable text-callout font-medium",
                                            choice.fill ? "flex min-h-11 items-center gap-2.5 rounded-lg px-2.5 py-2 text-left" : "min-h-11 min-w-12 rounded-lg px-3.5 py-2 tabular-nums",
                                            chosen ? "bg-accent-soft text-accent shadow-[inset_0_0_0_1.5px_var(--accent)]" : "bg-surface-2 text-fg hover:bg-surface-3",
                                        )}
                                    >
                                        <OptionDot fill={choice.fill} />
                                        <span className="min-w-0 flex-1 hyphens-auto [overflow-wrap:anywhere]">{choice.value}</span>
                                        {chosen && choice.fill && <Check className="size-4 shrink-0" strokeWidth={2.5} aria-hidden="true" />}
                                    </button>
                                );
                            })}
                        </div>
                    </section>
                ))}

                {needle !== "" && shown.length === 0 && !canAdd && <p className="py-4 text-center text-callout text-fg-3">{t("Nothing found")}</p>}

                {canAdd && (
                    <Button variant="secondary" onClick={() => pick(query.trim().replace(/\s+/g, " "))} icon={<Plus className="size-4" />} className="self-start">
                        {t("Add “:name”", { name: query.trim() })}
                    </Button>
                )}

                {onClear && needle === "" && selected.length > 0 && (
                    <Button
                        variant="ghost"
                        size="sm"
                        className="self-start"
                        onClick={() => {
                            onClear();
                            close(false);
                        }}
                    >
                        {t("Leave empty")}
                    </Button>
                )}

                {multiple && (
                    <div className="sticky bottom-0 -mx-1 bg-surface px-1 pt-2">
                        <Button className="w-full" onClick={() => close(false)}>
                            {t("Done")}
                        </Button>
                    </div>
                )}
            </div>
        </Sheet>
    );
}

interface FieldProps {
    label: string;
    list: OptionList;
    error?: string;
    maxLength: number;
    className?: string;
}

/** A form field that opens the list: looks like a select, shows the chosen value with its color. */
export function OptionField({ label, list, value, onChange, error, maxLength, className }: FieldProps & { value: string; onChange: (value: string) => void }) {
    const t = useT();
    const id = useId();
    const [open, setOpen] = useState(false);

    return (
        <div className={cn("flex min-w-0 flex-col gap-1.5", className)}>
            <span id={`${id}-label`} data-option-label className="px-1 text-footnote font-medium text-fg-2">
                {label}
            </span>
            <button
                type="button"
                onClick={() => setOpen(true)}
                aria-haspopup="dialog"
                aria-labelledby={`${id}-label ${id}-value`}
                aria-describedby={error ? `${id}-error` : undefined}
                className={cn(
                    "group flex min-h-11 w-full items-center gap-2 rounded-lg border bg-surface py-1.5 pr-2.5 pl-3 text-left text-callout text-fg outline-none sm:pl-3.5 sm:text-body",
                    "transition-[border-color,box-shadow] duration-150 ease-out focus-visible:border-accent focus-visible:shadow-[0_0_0_4px_var(--accent-soft)]",
                    error ? "border-danger" : "border-line hover:border-(--scrollbar-thumb)",
                )}
            >
                {showsColors(list) && <OptionDot fill={swatchFill(value)} className="size-4.5" />}
                <span id={`${id}-value`} className={cn("min-w-0 flex-1 leading-snug [overflow-wrap:anywhere]", value === "" && "text-fg-3")}>
                    {value === "" ? t("Choose") : value}
                </span>
                <ChevronsUpDown className="size-4 shrink-0 text-fg-3 group-hover:text-fg-2" aria-hidden="true" />
            </button>
            {error && (
                <p id={`${id}-error`} role="alert" className="px-1 text-footnote text-danger">
                    {error}
                </p>
            )}
            <OptionSheet open={open} onOpenChange={setOpen} label={label} list={list} selected={value === "" ? [] : [value]} onPick={onChange} onClear={() => onChange("")} maxLength={maxLength} />
        </div>
    );
}

/** Several values of one option as removable chips, picked from the same list. */
export function OptionChips({ label, list, values, onChange, error, maxLength }: FieldProps & { values: string[]; onChange: (values: string[]) => void }) {
    const t = useT();
    const [open, setOpen] = useState(false);
    const toggle = (value: string) => onChange(values.some((item) => sameOption(list, item, value)) ? values.filter((item) => !sameOption(list, item, value)) : [...values, value]);

    return (
        <div className="flex flex-col gap-1.5">
            <span className="px-1 text-footnote font-medium text-fg-2">{label}</span>
            <div className="flex flex-wrap items-center gap-1.5">
                {values.map((value) => (
                    <span key={value} className="flex min-h-10 items-center gap-1.5 rounded-lg bg-surface-2 py-1 pr-1 pl-3 text-footnote font-semibold text-fg">
                        {showsColors(list) && <OptionDot fill={swatchFill(value)} className="size-4" />}
                        <span className="text-pretty">{value}</span>
                        <button type="button" onClick={() => toggle(value)} aria-label={t("Remove :name", { name: value })} className="pressable flex size-8 items-center justify-center rounded-md text-fg-3 hover:text-danger">
                            <X className="size-3.5" aria-hidden="true" />
                        </button>
                    </span>
                ))}
                <Button type="button" variant="secondary" size="sm" onClick={() => setOpen(true)} icon={<Plus className="size-4" />} aria-label={t("Add :option", { option: label })}>
                    {t("Choose")}
                </Button>
            </div>
            {error && (
                <p role="alert" className="px-1 text-footnote text-danger">
                    {error}
                </p>
            )}
            <OptionSheet open={open} onOpenChange={setOpen} label={label} list={list} selected={values} onPick={toggle} multiple maxLength={maxLength} />
        </div>
    );
}
