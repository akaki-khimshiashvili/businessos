import { Head, Link, router } from "@inertiajs/react";
import { CircleCheck, CircleHelp } from "lucide-react";
import { useState, type FormEvent } from "react";
import { Button } from "@/Components/ui/Button";
import { TextField } from "@/Components/ui/TextField";
import { cn } from "@/lib/cn";
import { useT } from "@/lib/i18n";

interface Props {
    slug: string;
    title: string;
    /** Rendered on the server from the app's own Markdown files (raw HTML stripped). */
    html: string;
    version: string;
    documents: { slug: string; title: string; href: string }[];
    /** Data deletion page only: the Meta deletion request looked up by its confirmation code. */
    lookup?: { code: string | null; found: boolean; completedOn: string | null };
}

/**
 * One legal document: its title, links to the others, and the text. The data deletion page adds a status lookup for
 * the confirmation code Meta shows people.
 */
export default function LegalDocument({ slug, title, html, version, documents, lookup }: Props) {
    const t = useT();

    return (
        <>
            <Head title={title} />

            {documents.length > 0 && <nav aria-label={t("Legal")} className="no-scrollbar -mx-4 mb-8 flex gap-2 overflow-x-auto px-4 sm:mx-0 sm:flex-wrap sm:px-0">
                {documents.map((document) => (
                    <Link
                        key={document.slug}
                        href={document.href}
                        aria-current={document.slug === slug ? "page" : undefined}
                        className={cn(
                            "pressable inline-flex h-9 shrink-0 items-center rounded-full px-3.5 text-footnote font-semibold whitespace-nowrap",
                            document.slug === slug ? "bg-primary text-primary-fg" : "bg-surface-2 text-fg-2 hover:text-fg",
                        )}
                    >
                        {document.title}
                    </Link>
                ))}
            </nav>}

            <h1 className="text-large-title text-fg">{title}</h1>
            <p className="mt-2 text-footnote text-fg-3">{t("Version :version", { version })}</p>

            {lookup && <DeletionStatus lookup={lookup} />}

            <article className="legal-prose mt-8" dangerouslySetInnerHTML={{ __html: html }} />
        </>
    );
}

function DeletionStatus({ lookup }: { lookup: NonNullable<Props["lookup"]> }) {
    const t = useT();
    const [code, setCode] = useState(lookup.code ?? "");

    const check = (event: FormEvent) => {
        event.preventDefault();
        router.get(route("legal.data-deletion"), code.trim() === "" ? {} : { code: code.trim() }, { preserveScroll: true, preserveState: true });
    };

    return (
        <section className="mt-8 flex flex-col gap-4 rounded-xl bg-surface p-5 shadow-card sm:p-6" aria-labelledby="deletion-status">
            <h2 id="deletion-status" className="text-headline text-fg">
                {t("Check a deletion request")}
            </h2>
            <form onSubmit={check} className="flex flex-col gap-3 sm:flex-row sm:items-end">
                <TextField
                    label={t("Confirmation code")}
                    name="code"
                    autoCapitalize="characters"
                    autoComplete="off"
                    value={code}
                    onChange={(event) => setCode(event.target.value)}
                    className="flex-1"
                />
                <Button type="submit" variant="secondary" className="sm:w-auto">
                    {t("Check")}
                </Button>
            </form>

            {lookup.code !== null &&
                (lookup.found ? (
                    <p className="flex items-start gap-2.5 rounded-xl bg-success-soft p-4 text-callout text-fg">
                        <CircleCheck className="mt-0.5 size-5 shrink-0 text-success" aria-hidden="true" />
                        {t("Done. The data for this request was deleted on :date.", { date: lookup.completedOn ?? "" })}
                    </p>
                ) : (
                    <p className="flex items-start gap-2.5 rounded-xl bg-surface-2 p-4 text-callout text-fg-2">
                        <CircleHelp className="mt-0.5 size-5 shrink-0 text-fg-3" aria-hidden="true" />
                        {t("We could not find this code. Check it, or write to us.")}
                    </p>
                ))}
        </section>
    );
}
