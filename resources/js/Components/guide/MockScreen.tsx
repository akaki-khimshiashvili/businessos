import { Check, ChevronRight, CircleCheck } from "lucide-react";
import type { ReactNode } from "react";
import { cn } from "@/lib/cn";

/** Whose screen it is: the colors of the primary button and the header dot. */
export type MockBrand = "instagram" | "facebook" | "businessos";

/** One line on a drawn screen. "highlight" marks what to press. */
export type MockRow =
    | { kind: "row"; label: string; detail?: string; highlight?: boolean }
    | { kind: "toggle"; label: string; detail?: string; on: boolean; highlight?: boolean }
    | { kind: "check"; label: string; detail?: string; checked: boolean; highlight?: boolean }
    | { kind: "button"; label: string; secondary?: boolean; highlight?: boolean }
    | { kind: "section"; label: string }
    | { kind: "profile"; name: string; detail?: string }
    | { kind: "success"; label: string; detail?: string };

const PRIMARY: Record<MockBrand, string> = {
    instagram: "bg-[#0095f6] text-white",
    facebook: "bg-[#1877f2] text-white",
    businessos: "bg-accent text-accent-fg",
};

const DOT: Record<MockBrand, string> = {
    instagram: "bg-[linear-gradient(135deg,#f9a03f,#e0457b_55%,#8a3ab9)]",
    facebook: "bg-[#1877f2]",
    businessos: "bg-accent",
};

/**
 * A simplified phone screen for the setup guide: the screen's title and its lines, with the one to press outlined and
 * pulsing. Drawn, not a screenshot, so it follows the app's theme and language and never goes out of date with a
 * small redesign at Meta.
 */
export function MockScreen({ brand, title, rows, className }: { brand: MockBrand; title: string; rows: MockRow[]; className?: string }) {
    return (
        <figure
            aria-hidden="true"
            className={cn("w-[min(100%,16.5rem)] shrink-0 rounded-[2.25rem] bg-fg/8 p-[7px] shadow-card", className)}
        >
            <div className="flex min-h-[22rem] flex-col overflow-hidden rounded-[1.85rem] bg-canvas">
                <div className="flex justify-center pt-2">
                    <span className="h-[18px] w-20 rounded-full bg-fg/85" />
                </div>
                <div className="flex items-center gap-2 border-b border-separator px-4 pt-3 pb-2.5">
                    <span className={cn("size-2.5 shrink-0 rounded-full", DOT[brand])} />
                    <span className="truncate text-[0.8125rem] font-semibold text-fg">{title}</span>
                </div>
                <div className="flex flex-1 flex-col gap-2 p-3">
                    {rows.map((row, index) => (
                        <Line key={index} row={row} brand={brand} />
                    ))}
                </div>
            </div>
        </figure>
    );
}

/** The thing to press: an accent outline and a small pulsing dot (still under reduced motion). */
function Tap({ on, children, className }: { on?: boolean; children: ReactNode; className?: string }) {
    return (
        <div className={cn("relative rounded-lg", on && "ring-2 ring-accent ring-offset-2 ring-offset-canvas", className)}>
            {children}
            {on && (
                <span className="absolute -top-1.5 -right-1.5 flex size-3.5">
                    <span className="absolute inset-0 animate-ping rounded-full bg-accent/60 motion-reduce:animate-none" />
                    <span className="relative size-3.5 rounded-full border-2 border-canvas bg-accent" />
                </span>
            )}
        </div>
    );
}

function Line({ row, brand }: { row: MockRow; brand: MockBrand }) {
    const text = "text-[0.75rem] leading-snug";

    switch (row.kind) {
        case "section":
            return <p className={cn(text, "px-1 pt-1 font-semibold text-fg-3")}>{row.label}</p>;

        case "profile":
            return (
                <div className="flex flex-col items-center gap-1.5 py-3">
                    <span className="flex size-14 items-center justify-center rounded-full bg-[linear-gradient(135deg,#7088b0,#4a5a78)] text-headline text-white">
                        {row.name.slice(0, 1).toUpperCase()}
                    </span>
                    <span className={cn(text, "font-semibold text-fg")}>{row.name}</span>
                    {row.detail && <span className={cn(text, "text-fg-3")}>{row.detail}</span>}
                </div>
            );

        case "success":
            return (
                <div className="flex flex-col items-center gap-1.5 py-4 text-center">
                    <CircleCheck className="size-10 text-success" />
                    <span className={cn(text, "font-semibold text-fg")}>{row.label}</span>
                    {row.detail && <span className={cn(text, "text-fg-3")}>{row.detail}</span>}
                </div>
            );

        case "button":
            return (
                <Tap on={row.highlight} className="mt-1">
                    <div className={cn(text, "flex h-9 items-center justify-center rounded-lg px-3 font-semibold", row.secondary ? "bg-surface-2 text-fg" : PRIMARY[brand])}>
                        <span className="truncate">{row.label}</span>
                    </div>
                </Tap>
            );

        case "toggle":
            return (
                <Tap on={row.highlight}>
                    <div className="flex items-center gap-2 rounded-lg bg-surface px-3 py-2.5">
                        <span className="flex min-w-0 flex-1 flex-col">
                            <span className={cn(text, "text-fg")}>{row.label}</span>
                            {row.detail && <span className={cn(text, "text-fg-3")}>{row.detail}</span>}
                        </span>
                        <span className={cn("flex h-5 w-8 shrink-0 items-center rounded-full p-0.5", row.on ? "justify-end bg-success" : "justify-start bg-surface-3")}>
                            <span className="size-4 rounded-full bg-white shadow-sm" />
                        </span>
                    </div>
                </Tap>
            );

        case "check":
            return (
                <Tap on={row.highlight}>
                    <div className="flex items-center gap-2.5 rounded-lg bg-surface px-3 py-2.5">
                        <span className="flex size-7 shrink-0 items-center justify-center rounded-full bg-surface-2 text-[0.7rem] font-semibold text-fg-2">
                            {row.label.slice(0, 1).toUpperCase()}
                        </span>
                        <span className="flex min-w-0 flex-1 flex-col">
                            <span className={cn(text, "truncate text-fg")}>{row.label}</span>
                            {row.detail && <span className={cn(text, "truncate text-fg-3")}>{row.detail}</span>}
                        </span>
                        <span className={cn("flex size-4.5 shrink-0 items-center justify-center rounded-[5px] border", row.checked ? "border-transparent " + PRIMARY[brand] : "border-fg-3")}>
                            {row.checked && <Check className="size-3" strokeWidth={3} />}
                        </span>
                    </div>
                </Tap>
            );

        default:
            return (
                <Tap on={row.highlight}>
                    <div className="flex items-center gap-2 rounded-lg bg-surface px-3 py-2.5">
                        <span className="flex min-w-0 flex-1 flex-col">
                            <span className={cn(text, "truncate text-fg")}>{row.label}</span>
                            {row.detail && <span className={cn(text, "truncate text-fg-3")}>{row.detail}</span>}
                        </span>
                        <ChevronRight className="size-3.5 shrink-0 text-fg-3" />
                    </div>
                </Tap>
            );
    }
}
