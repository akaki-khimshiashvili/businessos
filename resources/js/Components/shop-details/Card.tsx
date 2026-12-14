import type { ReactNode } from "react";

/** One group of fields on Shop details. */
export function Card({ id, title, description, children }: { id?: string; title: string; description?: string; children: ReactNode }) {
    return (
        <section id={id} className="flex scroll-mt-20 flex-col gap-4 rounded-xl bg-surface p-5 shadow-card sm:p-6">
            <div>
                <h2 className="text-headline text-fg">{title}</h2>
                {description && <p className="mt-0.5 text-footnote text-fg-2">{description}</p>}
            </div>
            {children}
        </section>
    );
}
