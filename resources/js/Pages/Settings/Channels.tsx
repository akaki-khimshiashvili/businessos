import { Link, router, useForm } from "@inertiajs/react";
import { BookOpen, Bot, Camera, ChevronRight, CircleAlert, Clock, Hand, MessageSquareText, MessagesSquare, Phone, Plug, RotateCcw, Send, Unplug } from "lucide-react";
import { useState, type ReactNode } from "react";
import { PageHeader } from "@/Components/PageHeader";
import { UsageMeter, type AiUsage } from "@/Components/plan/UsageMeter";
import { Badge } from "@/Components/ui/Badge";
import { Button, LinkButton } from "@/Components/ui/Button";
import { TextArea } from "@/Components/ui/TextArea";
import { Toggle } from "@/Components/ui/Toggle";
import { cn } from "@/lib/cn";
import { useT } from "@/lib/i18n";

type Provider = "instagram" | "facebook" | "whatsapp";

interface Connection {
    id: number;
    provider: Provider;
    name: string;
    username: string | null;
    status: "active" | "error";
    lastError: string | null;
    isDemo: boolean;
    connectedAt: string;
    chatsCount: number;
}

interface Props {
    connections: Connection[];
    /** Whether this server has the Meta app keys for each provider. */
    configured: Record<Provider, boolean>;
    /** Whether the AI assistant answers buyers (off by default). */
    aiReplies: boolean;
    /** The assistant's first message as the owner wrote it; null = the built-in one. */
    aiIntro: string | null;
    /** The built-in first message, shown as the placeholder. */
    aiIntroDefault: string;
    /** This month's AI chats: taken on so far, the plan's allowance, and the day it starts again. */
    aiUsage: AiUsage;
    /** False on Lite: the plan has no AI replies (the AI still sorts chats and drafts sales). */
    aiInPlan: boolean;
}


/**
 * Connected accounts: log in with Meta once, and new Messenger / Instagram / WhatsApp messages arrive in Chats by themselves.
 */
export default function ChannelSettings({ connections, configured, aiReplies, aiIntro, aiIntroDefault, aiUsage, aiInPlan }: Props) {
    const t = useT();

    return (
        <div className="mx-auto w-full max-w-4xl">
            <PageHeader
                back={{ href: route("more"), label: t("More") }}
                title={t("Connected accounts")}
                subtitle={t("New messages from these accounts arrive in Chats by themselves, already sorted.")}
            />

            {/* First time? The guide shows every screen and what to press. */}
            <Link
                href={route("guide")}
                className="mb-6 flex items-center gap-3 rounded-2xl bg-accent-soft px-4 py-3 text-callout text-fg transition-colors duration-150 hover:bg-accent-soft/70"
            >
                <BookOpen className="size-5 shrink-0 text-accent" aria-hidden="true" />
                <span className="min-w-0 flex-1 text-pretty">{t("Not sure how? Follow the step-by-step guide with pictures.")}</span>
                <ChevronRight className="size-4.5 shrink-0 text-fg-3" aria-hidden="true" />
            </Link>

            <div className="flex flex-col gap-6">
                {/* One full-width card per platform: room for names, numbers and dates on one line. */}
                <div className="flex flex-col gap-4">
                    <ProviderCard
                        provider="instagram"
                        title="Instagram"
                        description={t("Direct messages of your Instagram professional account.")}
                        connections={connections.filter((connection) => connection.provider === "instagram")}
                        configured={configured.instagram}
                    />
                    <ProviderCard
                        provider="facebook"
                        title="Facebook"
                        description={t("Messenger messages of your Facebook Page.")}
                        connections={connections.filter((connection) => connection.provider === "facebook")}
                        configured={configured.facebook}
                    />
                    <ProviderCard
                        provider="whatsapp"
                        title="WhatsApp"
                        description={t("Messages to your WhatsApp Business number. Replies within 24 hours are free.")}
                        connections={connections.filter((connection) => connection.provider === "whatsapp")}
                        configured={configured.whatsapp}
                    />
                </div>

                {aiInPlan ? (
                    <AssistantCard enabled={aiReplies} hasConnections={connections.length > 0} intro={aiIntro} introDefault={aiIntroDefault} usage={aiUsage} />
                ) : (
                    <AssistantNotInPlan />
                )}

                <section className="grid grid-cols-1 gap-3 rounded-3xl bg-surface p-5 shadow-card sm:grid-cols-3 sm:gap-5 sm:p-6">
                    <Fact icon={<MessagesSquare />} title={t("One chat per person")}>
                        {t("When someone writes again, their chat moves back to the top and is sorted by what they want now.")}
                    </Fact>
                    <Fact icon={<Send />} title={t("Answer from here")}>
                        {t("Send the suggested reply straight to their Instagram, Messenger or WhatsApp.")}
                    </Fact>
                    <Fact icon={<Clock />} title={t("Within 24 hours")}>
                        {t("Meta lets apps reply for 24 hours after the buyer’s last message, and on WhatsApp those replies are free. Later, answer in the app itself.")}
                    </Fact>
                </section>
            </div>
        </div>
    );
}

/**
 * The owner's switch for the AI assistant, with what it does and when it hands over, in plain words.
 */
function AssistantCard({ enabled, hasConnections, intro, introDefault, usage }: { enabled: boolean; hasConnections: boolean; intro: string | null; introDefault: string; usage: AiUsage }) {
    const t = useT();

    const toggle = (next: boolean) => router.put(route("settings.channels.assistant"), { enabled: next }, { preserveScroll: true });

    return (
        <section className="flex flex-col gap-5 rounded-3xl bg-surface p-5 shadow-card sm:p-6">
            <div className="flex items-start gap-3.5">
                <span
                    className={cn(
                        "flex size-11 shrink-0 items-center justify-center rounded-2xl transition-colors duration-200",
                        enabled ? "sheen bg-accent text-accent-fg" : "bg-surface-2 text-fg-3",
                    )}
                    aria-hidden="true"
                >
                    <Bot className="size-5.5" />
                </span>
                <Toggle
                    className="min-w-0 flex-1"
                    checked={enabled}
                    onChange={toggle}
                    label={<span className="text-headline">{t("AI assistant answers buyers")}</span>}
                    description={
                        hasConnections
                            ? t("It replies to new Instagram and Facebook messages in a few seconds, any time of day.")
                            : t("Connect Instagram or Facebook first: the assistant answers the messages that arrive there.")
                    }
                />
            </div>

            <UsageMeter usage={usage} planLink />

            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 sm:gap-5">
                <Fact icon={<MessagesSquare />} title={t("What it does")}>
                    {t("Answers prices, sizes, stock and delivery from your products, and asks buyers for the size, phone and address an order needs.")}
                </Fact>
                <Fact icon={<Hand />} title={t("When you take over")}>
                    {t("When a buyer asks for a person, an order is ready to confirm, or there is a return or problem, the chat moves to “Needs a person” and your team is notified.")}
                </Fact>
            </div>

            <IntroForm intro={intro} introDefault={introDefault} />
        </section>
    );
}

/** Lite: no AI replies to buyers. Says what the AI still does, and where to get replies. */
function AssistantNotInPlan() {
    const t = useT();

    return (
        <section className="flex flex-col gap-4 rounded-3xl bg-surface p-5 shadow-card sm:flex-row sm:items-center sm:p-6">
            <span className="flex size-11 shrink-0 items-center justify-center rounded-2xl bg-surface-2 text-fg-3" aria-hidden="true">
                <Bot className="size-5.5" />
            </span>
            <div className="flex min-w-0 flex-1 flex-col gap-1">
                <h2 className="text-headline text-fg">{t("AI replies are not in your plan")}</h2>
                <p className="text-footnote text-fg-2">{t("Your team answers every chat. The AI still sorts new messages into orders, questions and returns, and helps you create sales.")}</p>
            </div>
            <LinkButton href={route("settings.plan")} variant="secondary" size="sm" className="shrink-0 self-start sm:self-center">
                {t("See plans")}
            </LinkButton>
        </section>
    );
}

/**
 * The assistant's first message. Empty shows (and sends) the built-in one, so the placeholder is always the real fallback.
 */
function IntroForm({ intro, introDefault }: { intro: string | null; introDefault: string }) {
    const t = useT();
    const form = useForm({ intro: intro ?? "" });
    const saved = intro ?? "";
    const changed = form.data.intro.trim() !== saved;

    const save = (value: string) => {
        form.transform(() => ({ intro: value }));
        form.put(route("settings.channels.assistant.intro"), {
            preserveScroll: true,
            onSuccess: () => form.setDefaults({ intro: value.trim() }),
        });
    };

    return (
        <form
            className="flex flex-col gap-3 border-t border-separator pt-5"
            onSubmit={(event) => {
                event.preventDefault();
                save(form.data.intro);
            }}
        >
            <div className="flex items-center gap-2">
                <MessageSquareText className="size-4.5 text-accent" aria-hidden="true" />
                <h3 className="text-callout font-semibold text-fg">{t("First message to buyers")}</h3>
                {saved === "" && <Badge className="ml-auto">{t("Built-in")}</Badge>}
            </div>

            <TextArea
                label={t("What the assistant says the first time it answers someone")}
                value={form.data.intro}
                onChange={(event) => form.setData("intro", event.target.value)}
                placeholder={introDefault}
                maxLength={600}
                rows={3}
                error={form.errors.intro}
            />
            <p className="-mt-1 px-1 text-footnote text-fg-3">
                {t("Leave it empty to use the text shown in grey. If your text does not say how to reach a person, a short line about writing “operator” is added.")}
            </p>

            <div className="flex flex-wrap items-center gap-2.5">
                <Button type="submit" size="sm" loading={form.processing} disabled={!changed}>
                    {t("Save message")}
                </Button>
                {saved !== "" && (
                    <Button
                        variant="ghost"
                        size="sm"
                        icon={<RotateCcw className="size-4" />}
                        onClick={() => {
                            form.setData("intro", "");
                            save("");
                        }}
                    >
                        {t("Use the built-in message")}
                    </Button>
                )}
                <span className="ml-auto text-caption text-fg-3 tabular-nums">{form.data.intro.length}/600</span>
            </div>
        </form>
    );
}

function ProviderCard({
    provider,
    title,
    description,
    connections,
    configured,
}: {
    provider: Provider;
    title: string;
    description: string;
    connections: Connection[];
    configured: boolean;
}) {
    const t = useT();
    const [connecting, setConnecting] = useState(false);
    const hasReal = connections.some((connection) => !connection.isDemo);

    // The server answers with a redirect to Meta's login page.
    const connect = () => router.post(route("settings.channels.connect", provider), {}, { onStart: () => setConnecting(true), onFinish: () => setConnecting(false) });

    // What each needs, said once under the description.
    const requirement = !configured
        ? t("Connecting is not set up on this server yet.")
        : provider === "instagram"
          ? hasReal
              ? t("A shop connects one Instagram account. To use another, disconnect this one first.")
              : t("Needs an Instagram professional account (Business or Creator).")
          : provider === "whatsapp"
            ? t("Needs a phone number that is not used in the WhatsApp app. Meta sends it a code to confirm.")
            : hasReal
              ? t("A shop connects one Facebook Page. To use another, disconnect this one first.")
              : t("Needs a Facebook Page that you manage.");

    return (
        <section className="flex flex-col gap-5 rounded-3xl bg-surface p-5 shadow-card sm:p-6">
            <div className="flex flex-col gap-4 sm:flex-row sm:items-start sm:gap-5">
                <div className="flex min-w-0 flex-1 items-start gap-4">
                    <BrandTile provider={provider} />
                    <div className="flex min-w-0 flex-1 flex-col gap-1">
                        <h2 className="text-headline text-fg">{title}</h2>
                        <p className="max-w-prose text-callout text-pretty text-fg-2">{description}</p>
                        <p className="max-w-prose text-footnote text-pretty text-fg-3">{requirement}</p>
                    </div>
                </div>

                <Button
                    variant={hasReal ? "secondary" : "primary"}
                    onClick={connect}
                    loading={connecting}
                    disabled={!configured}
                    icon={<Plug className="size-4.5" />}
                    className="w-full shrink-0 sm:w-auto sm:min-w-44"
                >
                    {/* One Instagram account and one Facebook Page per shop: once connected, the button only renews the login. */}
                    {!hasReal ? t("Connect :network", { network: title }) : provider === "whatsapp" ? t("Connect another") : t("Log in again")}
                </Button>
            </div>

            {connections.length > 0 && (
                <ul className="flex flex-col gap-2">
                    {connections.map((connection) => (
                        <ConnectionRow key={connection.id} connection={connection} />
                    ))}
                </ul>
            )}
        </section>
    );
}

function ConnectionRow({ connection }: { connection: Connection }) {
    const t = useT();
    const needsLogin = connection.status === "error";
    const handle = connection.username && (connection.provider === "whatsapp" ? connection.username : `@${connection.username}`);
    // Each fact stays whole ("3 December 2026"); only the gaps between them wrap.
    const facts = [handle, t(":count chats", { count: connection.chatsCount }), t("since :date", { date: connection.connectedAt })].filter(Boolean) as string[];

    const disconnect = () => {
        if (window.confirm(t("Stop importing messages from :name? Chats already here stay.", { name: connection.name }))) {
            router.delete(route("settings.channels.destroy", connection.id), { preserveScroll: true });
        }
    };

    return (
        <li className="flex flex-col gap-2 rounded-2xl bg-surface-2/60 px-4 py-3.5 shadow-[inset_0_0_0_1px_var(--line)]">
            <div className="flex items-center gap-3">
                <span className={cn("size-2 shrink-0 rounded-full", needsLogin ? "bg-warning" : "bg-success shadow-[0_0_0_3px_var(--success-soft)]")} aria-hidden="true" />
                <div className="flex min-w-0 flex-1 flex-col gap-0.5">
                    <p className="truncate text-callout font-semibold text-fg" title={connection.name}>
                        {connection.name}
                    </p>
                    <p className="flex flex-wrap gap-x-2 text-footnote text-fg-3">
                        {facts.map((fact, index) => (
                            <span key={index} className="whitespace-nowrap">
                                {index > 0 && <span className="mr-2" aria-hidden="true">·</span>}
                                {fact}
                            </span>
                        ))}
                    </p>
                </div>
                <div className="flex shrink-0 items-center gap-2">
                    {connection.isDemo && <Badge>{t("Demo")}</Badge>}
                    {needsLogin ? <Badge tone="warning">{t("Log in again")}</Badge> : !connection.isDemo && <Badge tone="success" className="max-sm:hidden">{t("Active")}</Badge>}
                    <button
                        type="button"
                        onClick={disconnect}
                        className="hit-area rounded-lg p-1.5 text-fg-3 transition-colors hover:bg-surface-3 hover:text-danger"
                        aria-label={t("Disconnect :name", { name: connection.name })}
                        title={t("Disconnect")}
                    >
                        <Unplug className="size-4.5" aria-hidden="true" />
                    </button>
                </div>
            </div>
            {needsLogin && connection.lastError && (
                <p className="flex items-start gap-1.5 pl-5 text-footnote text-pretty text-warning">
                    <CircleAlert className="mt-0.5 size-3.5 shrink-0" aria-hidden="true" />
                    {connection.lastError}
                </p>
            )}
        </li>
    );
}

/** Network colours with a plain glyph: recognisable without copying the logos. */
function BrandTile({ provider }: { provider: Provider }) {
    if (provider === "whatsapp") {
        return (
            <span className="sheen flex size-11 shrink-0 items-center justify-center rounded-2xl bg-[#25d366] text-white" aria-hidden="true">
                <Phone className="size-5" strokeWidth={2.2} />
            </span>
        );
    }

    return provider === "instagram" ? (
        <span className="sheen flex size-11 shrink-0 items-center justify-center rounded-2xl bg-[linear-gradient(135deg,#f9a03f,#e0457b_55%,#8a3ab9)] text-white" aria-hidden="true">
            <Camera className="size-5.5" strokeWidth={2.2} />
        </span>
    ) : (
        <span className="sheen flex size-11 shrink-0 items-center justify-center rounded-2xl bg-[#1877f2] text-[1.375rem] leading-none font-bold text-white" aria-hidden="true">
            f
        </span>
    );
}

function Fact({ icon, title, children }: { icon: ReactNode; title: string; children: ReactNode }) {
    return (
        <div className="flex items-start gap-3">
            <span className="flex size-9 shrink-0 items-center justify-center rounded-xl bg-accent-soft text-accent [&>svg]:size-4.5" aria-hidden="true">
                {icon}
            </span>
            <div className="min-w-0">
                <p className="text-callout font-semibold text-fg">{title}</p>
                <p className="mt-0.5 text-footnote text-fg-2">{children}</p>
            </div>
        </div>
    );
}
