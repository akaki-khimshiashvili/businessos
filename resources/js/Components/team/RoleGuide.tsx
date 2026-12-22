import { Check, ChevronDown, Lock, Plus } from "lucide-react";
import { useState } from "react";
import { cn } from "@/lib/cn";
import { useT } from "@/lib/i18n";

export type GuideRole = "operator" | "doctor";

interface Guide {
    summary: string;
    can: string[];
    cannot: string[];
    extras: string;
}

/**
 * What each clinic role does, in a few short lines. Every line is a translation key; the owner reads this before inviting
 * someone, and the invited person before joining.
 */
const GUIDES: Record<GuideRole, Guide> = {
    operator: {
        summary: "Runs the front desk: sees every calendar and chat, and handles the visits.",
        can: [
            "See every doctor’s calendar and every visit, with patients’ names and phones",
            "Book, move (also to a later day) and cancel visits",
            "Mark visits as arrived, done or missed",
            "Set what a visit cost",
            "Read and answer patients’ chats",
            "Add time off for any doctor",
            "Change doctors’ profiles, services, prices and working hours",
        ],
        cannot: [
            "Add or remove services in the clinic’s list",
            "Change the AI assistant or what it knows",
            "Change clinic details, connected accounts, the team or the plan",
        ],
        extras: "You can switch on: deleting chats, and the clinic’s finances.",
    },
    doctor: {
        summary: "Works in their own calendar and sees only their own patients.",
        can: [
            "See their own visits, with patients’ names, phones and notes",
            "Mark visits, write notes, book, move and cancel their own visits",
            "Hand a visit to a colleague and see when colleagues are free",
            "Set their own working hours, services and time off",
            "See the income from their own visits",
        ],
        cannot: [
            "See colleagues’ patients or visits",
            "See colleagues’ income or the clinic’s expenses and profit",
            "Open chats, the AI assistant, the team or clinic settings",
        ],
        extras: "You can switch on chats, or switch off booking, handing over visits and their own finances.",
    },
};

const QUESTION: Record<GuideRole, string> = { operator: "What can an operator do?", doctor: "What can a doctor do?" };
const HOW: Record<GuideRole, string> = { operator: "How does an operator work?", doctor: "How does a doctor work?" };

/**
 * One role's guide as a card: a summary line, what they can do, what they cannot, and what the owner can add. It opens
 * and closes so a long list never crowds the form beside it.
 */
export function RoleGuide({ role, defaultOpen = false, className, short = false }: { role: GuideRole; defaultOpen?: boolean; className?: string; /** Only a little title until opened (the summary and the add-on line move inside or go). */ short?: boolean }) {
    const t = useT();
    const [open, setOpen] = useState(defaultOpen);
    const guide = GUIDES[role];

    return (
        <section className={cn("rounded-2xl bg-surface-2 shadow-[inset_0_0_0_1px_var(--line)]", className)}>
            <button
                type="button"
                aria-expanded={open}
                onClick={() => setOpen((value) => !value)}
                className="flex w-full cursor-pointer items-center justify-between gap-3 px-4 py-3 text-left"
            >
                <span className="flex min-w-0 flex-col">
                    <span className="text-callout font-semibold text-fg">{t(short ? HOW[role] : QUESTION[role])}</span>
                    {!short && <span className="text-footnote text-fg-2">{t(guide.summary)}</span>}
                </span>
                <ChevronDown className={cn("size-5 shrink-0 text-fg-3 transition-transform", open && "rotate-180")} aria-hidden="true" />
            </button>
            {open && (
                <div className="flex flex-col gap-4 border-t border-separator px-4 py-4">
                    {short && <p className="text-callout font-semibold text-pretty text-fg">{t(guide.summary)}</p>}
                    <RoleDetails role={role} extras={!short} />
                </div>
            )}
        </section>
    );
}

/** A role's two lists, what it can and cannot do; with the line on what the owner can add when `extras` is set. */
export function RoleDetails({ role, extras = false }: { role: GuideRole; extras?: boolean }) {
    const t = useT();
    const guide = GUIDES[role];

    return (
        <div className="flex flex-col gap-4">
            <GuideList title={t("Can")} items={guide.can} icon={<Check className="size-4 text-success" aria-hidden="true" />} />
            <GuideList title={t("Cannot")} items={guide.cannot} icon={<Lock className="size-3.5 text-fg-3" aria-hidden="true" />} />
            {extras && (
                <p className="flex items-start gap-2 text-footnote text-fg-2">
                    <Plus className="mt-0.5 size-4 shrink-0 text-accent" aria-hidden="true" />
                    <span>{t(guide.extras)}</span>
                </p>
            )}
        </div>
    );
}

/** The one-line summary of a role. */
export function roleSummary(role: GuideRole): string {
    return GUIDES[role].summary;
}

function GuideList({ title, items, icon }: { title: string; items: string[]; icon: React.ReactNode }) {
    const t = useT();

    return (
        <div className="flex flex-col gap-1.5">
            <h3 className="text-footnote font-semibold text-fg-2">{title}</h3>
            <ul className="flex flex-col gap-1.5">
                {items.map((item) => (
                    <li key={item} className="flex items-start gap-2 text-callout text-fg">
                        <span className="mt-1 shrink-0">{icon}</span>
                        <span className="text-pretty">{t(item)}</span>
                    </li>
                ))}
            </ul>
        </div>
    );
}
