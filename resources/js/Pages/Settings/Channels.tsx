import { Link, router, useForm, usePoll } from "@inertiajs/react";
import { BookOpen, Bot, ChevronRight, CircleAlert, CircleCheck, Clock, Hand, MessageSquareText, MessagesSquare, Plug, RotateCcw, Send, Settings2, Unplug } from "lucide-react";
import { useEffect, useRef, useState, type ReactNode } from "react";
import { BrandIcon, type Brand } from "@/Components/icons/BrandIcon";
import { Page } from "@/Components/Page";
import { PageHeader } from "@/Components/PageHeader";
import { UsageMeter, type AiUsage } from "@/Components/plan/UsageMeter";
import { Badge } from "@/Components/ui/Badge";
import { Button, LinkButton } from "@/Components/ui/Button";
import { Spinner } from "@/Components/ui/Spinner";
import { TextField } from "@/Components/ui/TextField";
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

interface ShopifyStoreInfo {
    name: string;
    domain: string;
    status: "active" | "importing" | "error";
    lastError: string | null;
    /** The approved Shopify permissions do not cover orders (reading, fulfilling, cancelling). */
    needsReconnectForOrders: boolean;
    /** The Shopify store sells in another currency than this shop's prices: prices are not synced. */
    currencyMismatch: { shopify: string; shop: string } | null;
    importedAt: string | null;
    summary: { created: number; updated: number; failed: number; photos: number } | null;
    /** The running import: products gone through so far, of the total (null when Shopify did not say). */
    progress: { done: number; total: number | null };
    productsCount: number;
    /** When Shopify was last checked for changes ("2 minutes ago"); null before the first check. */
    checkedAt: string | null;
    /** Products on sale here that are not in Shopify yet. */
    unsyncedCount: number;
}

interface Props {
    connections: Connection[];
    /** The Shopify store card: whether connecting is set up on this server, and the connected store. */
    shopify: { configured: boolean; store: ShopifyStoreInfo | null };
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
export default function ChannelSettings({ connections, shopify, configured, aiReplies, aiIntro, aiIntroDefault, aiUsage, aiInPlan }: Props) {
    const t = useT();

    return (
        <Page narrow>
            <PageHeader
                back={{ href: route("more"), label: t("More") }}
                title={t("Connected accounts")}
                subtitle={t("New messages from these accounts arrive in Chats by themselves, already sorted.")}
            />

            {/* First time? The guide shows every screen and what to press. */}
            <Link
                href={route("guide")}
                className="mb-6 flex items-center gap-3 rounded-xl bg-accent-soft px-4 py-3 text-callout text-fg transition-colors duration-150 hover:bg-accent-soft/70"
            >
                <BookOpen className="size-5 shrink-0 text-accent" aria-hidden="true" />
                <span className="min-w-0 flex-1 text-pretty">{t("Not sure how? Follow the step-by-step guide with pictures.")}</span>
                <ChevronRight className="size-4.5 shrink-0 text-fg-3" aria-hidden="true" />
            </Link>

            <div className="flex flex-col gap-6">
                {/* One small card per platform: its logo, whether it is connected, and one button. */}
                <div className="grid grid-cols-2 gap-3 sm:gap-4">
                    <ProviderWidget provider="instagram" title="Instagram" connections={connections.filter((connection) => connection.provider === "instagram")} configured={configured.instagram} />
                    <ProviderWidget provider="facebook" title="Facebook" connections={connections.filter((connection) => connection.provider === "facebook")} configured={configured.facebook} />
                    <ProviderWidget provider="whatsapp" title="WhatsApp" connections={connections.filter((connection) => connection.provider === "whatsapp")} configured={configured.whatsapp} />
                    <ShopifyWidget configured={shopify.configured} store={shopify.store} />
                </div>

                {/* What is connected, in detail: each account with its numbers, and the Shopify sync. */}
                {connections.length > 0 && (
                    <section className="flex flex-col gap-3 rounded-xl bg-surface p-5 shadow-card sm:p-6">
                        <h2 className="text-headline text-fg">{t("Your accounts")}</h2>
                        <ul className="flex flex-col gap-2">
                            {connections.map((connection) => (
                                <ConnectionRow key={connection.id} connection={connection} />
                            ))}
                        </ul>
                    </section>
                )}

                {shopify.store && <ShopifyStorePanel store={shopify.store} />}

                {aiInPlan ? (
                    <AssistantCard enabled={aiReplies} hasConnections={connections.length > 0} intro={aiIntro} introDefault={aiIntroDefault} usage={aiUsage} />
                ) : (
                    <AssistantNotInPlan />
                )}

                <section className="grid grid-cols-1 gap-3 rounded-xl bg-surface p-5 shadow-card sm:grid-cols-3 sm:gap-5 sm:p-6">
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
        </Page>
    );
}

/**
 * The owner's switch for the AI assistant, with what it does and when it hands over, in plain words.
 */
function AssistantCard({ enabled, hasConnections, intro, introDefault, usage }: { enabled: boolean; hasConnections: boolean; intro: string | null; introDefault: string; usage: AiUsage }) {
    const t = useT();

    const [isOn, setIsOn] = useState(enabled);
    const [saving, setSaving] = useState(false);

    useEffect(() => {
        setIsOn(enabled);
    }, [enabled]);

    /** Flip at once and save in the background; a failed save puts the switch back. */
    const toggle = (next: boolean) => {
        if (saving) {
            return;
        }

        const previous = isOn;
        setIsOn(next);
        setSaving(true);
        router.put(
            route("settings.channels.assistant"),
            { enabled: next },
            {
                preserveScroll: true,
                onError: () => setIsOn(previous),
                onHttpException: () => setIsOn(previous),
                onNetworkError: () => setIsOn(previous),
                onFinish: () => setSaving(false),
            },
        );
    };

    return (
        <section id="assistant" className="flex scroll-mt-24 flex-col gap-5 rounded-xl bg-surface p-5 shadow-card sm:p-6">
            <div className="flex items-start gap-3.5">
                <span
                    className={cn(
                        "flex size-11 shrink-0 items-center justify-center rounded-xl transition-colors duration-200",
                        isOn ? "sheen bg-accent text-accent-fg" : "bg-surface-2 text-fg-3",
                    )}
                    aria-hidden="true"
                >
                    <Bot className="size-5.5" />
                </span>
                <fieldset disabled={saving} aria-busy={saving} className="contents">
                    <Toggle
                        className="min-w-0 flex-1"
                        checked={isOn}
                        onChange={toggle}
                        label={<span className="text-headline">{t("AI assistant answers buyers")}</span>}
                        description={
                            hasConnections
                                ? t("It replies to new Instagram and Facebook messages in a few seconds, any time of day.")
                                : t("Connect Instagram or Facebook first: the assistant answers the messages that arrive there.")
                        }
                    />
                </fieldset>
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
        <section className="flex flex-col gap-4 rounded-xl bg-surface p-5 shadow-card sm:flex-row sm:items-center sm:p-6">
            <span className="flex size-11 shrink-0 items-center justify-center rounded-xl bg-surface-2 text-fg-3" aria-hidden="true">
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

/**
 * Shopify: the owner approves the app once and every product of the store (variants, stock, prices, photos) is imported.
 */
/** The network's real logo in white on its own color, like its app icon. */
const TILES: Record<Brand, string> = {
    instagram: "bg-[linear-gradient(45deg,#feda75,#fa7e1e_25%,#d62976_50%,#962fbf_75%,#4f5bd5)]",
    facebook: "bg-[#0866ff]",
    whatsapp: "bg-[#25d366]",
    viber: "bg-[#7360f2]",
    shopify: "bg-[#7ab55c]",
};

/** A card's button fills its width, and a long label wraps instead of spilling out of a narrow card. */
const WIDGET_BUTTON = "h-auto! min-h-9 w-full py-2 text-center leading-tight whitespace-normal!";

function BrandTile({ brand }: { brand: Brand }) {
    return (
        <span className={cn("flex size-11 shrink-0 items-center justify-center rounded-xl text-white", TILES[brand])} aria-hidden="true">
            <BrandIcon brand={brand} mono className="size-6" aria-hidden="true" />
        </span>
    );
}

/**
 * One platform as a small card: its logo, whether it is connected, a line about it, and its button(s) at the bottom.
 */
function ChannelWidget({ brand, title, state, detail, children }: { brand: Brand; title: string; state: "off" | "on" | "busy" | "warning"; detail: ReactNode; children: ReactNode }) {
    const t = useT();
    const label = state === "on" ? t("Connected") : state === "busy" ? t("Importing") : t("Needs attention");

    return (
        <section className="flex min-w-0 flex-col gap-4 rounded-xl bg-surface p-4 shadow-card sm:p-5">
            <div className="flex items-start justify-between gap-2">
                <BrandTile brand={brand} />
                {state !== "off" && (
                    <span className={cn("inline-flex items-center gap-1.5 pt-1 text-footnote font-semibold", state === "warning" ? "text-warning" : "text-success")} title={label}>
                        {state === "busy" ? (
                            <Spinner className="size-3" />
                        ) : (
                            <span className={cn("size-2 shrink-0 rounded-full", state === "warning" ? "bg-warning" : "bg-success shadow-[0_0_0_3px_var(--success-soft)]")} aria-hidden="true" />
                        )}
                        <span className={cn(state === "on" ? "sr-only" : "max-sm:sr-only")}>{label}</span>
                    </span>
                )}
            </div>
            <div className="flex min-w-0 flex-1 flex-col gap-1">
                <h2 className="text-headline text-fg">{title}</h2>
                <div className="text-footnote text-pretty break-words text-fg-3">{detail}</div>
            </div>
            {children}
        </section>
    );
}

function ProviderWidget({ provider, title, connections, configured }: { provider: Provider; title: string; connections: Connection[]; configured: boolean }) {
    const t = useT();
    const [connecting, setConnecting] = useState(false);
    const hasReal = connections.some((connection) => !connection.isDemo);
    const needsLogin = connections.some((connection) => connection.status === "error");

    // The server answers with a redirect to Meta's login page.
    const connect = () => router.post(route("settings.channels.connect", provider), {}, { onStart: () => setConnecting(true), onFinish: () => setConnecting(false) });

    // Not connected: what it needs. Connected: which account.
    const detail =
        connections.length > 0
            ? connections.map((connection) => (connection.username ? (provider === "whatsapp" ? connection.username : `@${connection.username}`) : connection.name)).join(", ")
            : !configured
              ? t("Connecting is not set up on this server yet.")
              : provider === "instagram"
                ? t("Needs an Instagram professional account (Business or Creator).")
                : provider === "whatsapp"
                  ? t("Needs a phone number that is not used in the WhatsApp app. Meta sends it a code to confirm.")
                  : t("Needs a Facebook Page that you manage.");

    return (
        <ChannelWidget brand={provider} title={title} state={needsLogin ? "warning" : connections.length > 0 ? "on" : "off"} detail={detail}>
            <Button variant={hasReal && !needsLogin ? "secondary" : "primary"} size="sm" onClick={connect} loading={connecting} disabled={!configured} icon={<Plug className="size-4" />} className={WIDGET_BUTTON}>
                {/* One Instagram account and one Facebook Page per shop: once connected, the button only renews the login. */}
                {!hasReal ? t("Connect") : provider === "whatsapp" && !needsLogin ? t("Add number") : t("Log in again")}
            </Button>
        </ChannelWidget>
    );
}

/**
 * Shopify as a small card. Connecting asks for the store's address first, inside the card.
 */
function ShopifyWidget({ configured, store }: { configured: boolean; store: ShopifyStoreInfo | null }) {
    const t = useT();
    const form = useForm({ store: "" });
    const [asking, setAsking] = useState(false);

    if (store !== null) {
        const state = store.status === "error" || store.needsReconnectForOrders || store.currencyMismatch !== null ? "warning" : store.status === "importing" ? "busy" : "on";

        return (
            <ChannelWidget brand="shopify" title="Shopify" state={state} detail={store.domain}>
                <LinkButton href="#shopify-store" variant="secondary" size="sm" icon={<Settings2 className="size-4" />} className={WIDGET_BUTTON}>
                    {t("Manage")}
                </LinkButton>
            </ChannelWidget>
        );
    }

    return (
        <ChannelWidget brand="shopify" title="Shopify" state="off" detail={configured ? t("Already sell on Shopify? Connect your store and all its products, photos and stock come here.") : t("Connecting is not set up on this server yet.")}>
            {asking ? (
                <form
                    className="flex flex-col gap-2"
                    onSubmit={(event) => {
                        event.preventDefault();
                        form.post(route("settings.shopify.connect"), { preserveScroll: true });
                    }}
                >
                    <TextField
                        label={t("Store address")}
                        placeholder="nino.myshopify.com"
                        value={form.data.store}
                        onChange={(event) => form.setData("store", event.target.value)}
                        error={form.errors.store}
                        hint={t("Find it in Shopify admin → Settings → Domains (the address ending in myshopify.com).")}
                        autoFocus
                        autoCapitalize="none"
                        autoCorrect="off"
                        spellCheck={false}
                    />
                    <Button type="submit" size="sm" loading={form.processing} disabled={form.data.store.trim() === ""} icon={<Plug className="size-4" />} className={WIDGET_BUTTON}>
                        {t("Connect")}
                    </Button>
                    <Button type="button" variant="ghost" size="sm" onClick={() => setAsking(false)} className={WIDGET_BUTTON}>
                        {t("Cancel")}
                    </Button>
                </form>
            ) : (
                <Button size="sm" onClick={() => setAsking(true)} disabled={!configured} icon={<Plug className="size-4" />} className={WIDGET_BUTTON}>
                    {t("Connect")}
                </Button>
            )}
        </ChannelWidget>
    );
}

/**
 * The connected Shopify store in detail: the import as it runs, the sync, and what can be done with it.
 */
function ShopifyStorePanel({ store }: { store: ShopifyStoreInfo }) {
    const t = useT();
    const importing = store.status === "importing";
    const [busy, setBusy] = useState(false);

    // While products are coming in, the card refreshes itself every moment, then stops.
    const { start, stop } = usePoll(1500, { only: ["shopify"] }, { autoStart: false });

    useEffect(() => {
        if (importing) {
            start();
        } else {
            stop();
        }
    }, [importing, start, stop]);

    // An import that finished while the page was open gets a short "done" moment.
    const wasImporting = useRef(importing);
    const [justFinished, setJustFinished] = useState(false);

    useEffect(() => {
        if (wasImporting.current && !importing && store.status === "active") {
            setJustFinished(true);
        }

        wasImporting.current = importing;
    }, [importing, store.status]);

    const pushAll = () => router.post(route("settings.shopify.push-all"), {}, { preserveScroll: true, onStart: () => setBusy(true), onFinish: () => setBusy(false) });

    const importAgain = () => router.post(route("settings.shopify.import"), {}, { preserveScroll: true, onStart: () => setBusy(true), onFinish: () => setBusy(false) });

    const disconnect = () => {
        if (window.confirm(t("Disconnect :name? Imported products stay in your catalog.", { name: store.name }))) {
            router.delete(route("settings.shopify.destroy"), { preserveScroll: true });
        }
    };

    const summary = store.summary;
    const facts = [store.domain, t(":count products", { count: store.productsCount }), store.importedAt ? t("imported :date", { date: store.importedAt }) : null].filter(Boolean) as string[];

    return (
        <section id="shopify-store" className="flex scroll-mt-6 flex-col gap-3 rounded-xl bg-surface p-5 shadow-card sm:p-6">
            <h2 className="text-headline text-fg">{t("Shopify store")}</h2>
            <div className="flex flex-col gap-2 rounded-xl bg-surface-2/60 px-4 py-3.5 shadow-[inset_0_0_0_1px_var(--line)]">
                <div className="flex items-center gap-3">
                    <BrandIcon brand="shopify" className="size-5 shrink-0" />
                    <div className="flex min-w-0 flex-1 flex-col gap-0.5">
                        <p className="truncate text-callout font-semibold text-fg" title={store.name}>
                            {store.name}
                        </p>
                        <p className="flex flex-wrap gap-x-2 text-footnote text-fg-3">
                            {facts.map((fact, index) => (
                                <span key={index} className="whitespace-nowrap">
                                    {index > 0 && (
                                        <span className="mr-2" aria-hidden="true">
                                            ·
                                        </span>
                                    )}
                                    {fact}
                                </span>
                            ))}
                        </p>
                    </div>
                    {importing ? (
                        <Badge className="max-sm:hidden">{t("Importing")}</Badge>
                    ) : store.status === "error" ? (
                        <Badge tone="warning">{t("Connect again")}</Badge>
                    ) : (
                        <Badge tone="success" className="max-sm:hidden">
                            {t("Active")}
                        </Badge>
                    )}
                </div>

                <div className="flex flex-col gap-2 pl-8">
                    {importing && <ImportProgress done={store.progress.done} total={store.progress.total} />}

                    {!importing && justFinished && summary && (
                        <p className="enter-fade flex items-center gap-1.5 text-callout font-semibold text-success" role="status">
                            <CircleCheck className="size-4 shrink-0" aria-hidden="true" />
                            {t("Done: :count products imported", { count: summary.created + summary.updated })}
                        </p>
                    )}

                    {!importing && summary && store.status === "active" && (
                        <p className="text-footnote text-fg-2">
                            {t(":created new, :updated updated, :photos photos", { created: summary.created, updated: summary.updated, photos: summary.photos })}
                            {summary.failed > 0 && ` · ${t(":count could not be imported", { count: summary.failed })}`}
                        </p>
                    )}

                    {store.status === "active" && (
                        <p className="flex flex-wrap items-center gap-x-2 gap-y-0.5 text-footnote text-fg-2">
                            <span className="flex items-center gap-2">
                                <span className="size-1.5 shrink-0 rounded-full bg-success shadow-[0_0_0_3px_var(--success-soft)]" aria-hidden="true" />
                                {t("Sync is on: products and stock update both ways")}
                            </span>
                            {store.checkedAt && <span className="text-fg-3">· {t("Last checked :time", { time: store.checkedAt })}</span>}
                        </p>
                    )}

                    {store.currencyMismatch && (
                        <p className="flex items-start gap-1.5 text-footnote text-pretty text-warning">
                            <CircleAlert className="mt-0.5 size-3.5 shrink-0" aria-hidden="true" />
                            {t("Your Shopify store sells in :shopify but this shop's prices are in :shop. Prices are not synced until both use the same currency — change it in Shop details.", store.currencyMismatch)}
                        </p>
                    )}

                    {store.status === "active" && store.needsReconnectForOrders && (
                        <p className="flex items-start gap-1.5 text-footnote text-pretty text-warning">
                            <CircleAlert className="mt-0.5 size-3.5 shrink-0" aria-hidden="true" />
                            {t("Reconnect Shopify to bring in orders")}
                        </p>
                    )}

                    {store.status === "error" && store.lastError && (
                        <p className="flex items-start gap-1.5 text-footnote text-pretty text-warning">
                            <CircleAlert className="mt-0.5 size-3.5 shrink-0" aria-hidden="true" />
                            {store.lastError}
                        </p>
                    )}

                    <div className="mt-1 flex flex-wrap gap-2">
                        {(store.status === "error" || (store.status === "active" && store.needsReconnectForOrders)) && (
                            <Button size="sm" icon={<Plug className="size-4" />} onClick={() => router.post(route("settings.shopify.connect"), { store: store.domain }, { preserveScroll: true })}>
                                {t("Connect again")}
                            </Button>
                        )}
                        {store.status === "active" && store.unsyncedCount > 0 && (
                            <Button size="sm" icon={<Send className="size-4" />} onClick={pushAll} loading={busy}>
                                {t("Send :count products to Shopify", { count: store.unsyncedCount })}
                            </Button>
                        )}
                        <Button variant="secondary" size="sm" icon={<RotateCcw className="size-4" />} onClick={importAgain} loading={busy} disabled={importing}>
                            {t("Import again")}
                        </Button>
                        <Button variant="ghost" size="sm" icon={<Unplug className="size-4" />} onClick={disconnect}>
                            {t("Disconnect")}
                        </Button>
                    </div>
                </div>
            </div>
        </section>
    );
}

/**
 * The running Shopify import: a bar that fills as products come in, with "12 of 40". When Shopify did not say how many
 * products there are, a short segment sweeps across instead.
 */
function ImportProgress({ done, total }: { done: number; total: number | null }) {
    const t = useT();
    const share = total !== null && total > 0 ? Math.min(1, done / total) : null;

    return (
        <div className="flex flex-col gap-2" role="status" aria-live="polite">
            <div className="flex items-baseline justify-between gap-3 text-footnote">
                <span className="flex items-center gap-2 font-semibold text-fg-2">
                    <Spinner className="size-3.5" />
                    {t("Importing products…")}
                </span>
                {total !== null && total > 0 ? (
                    <span className="text-fg-3 tabular-nums">{t(":done of :total", { done: Math.min(done, total), total })}</span>
                ) : (
                    done > 0 && <span className="text-fg-3 tabular-nums">{t(":count so far", { count: done })}</span>
                )}
            </div>
            <div
                className="relative h-1.5 overflow-hidden rounded-full bg-surface-3"
                role="progressbar"
                aria-label={t("Importing products…")}
                aria-valuemin={0}
                aria-valuemax={share !== null ? total ?? undefined : undefined}
                aria-valuenow={share !== null ? Math.min(done, total ?? 0) : undefined}
            >
                {share !== null ? (
                    <div
                        className="h-full origin-left rounded-full bg-success transition-transform duration-700 ease-linear motion-reduce:transition-none"
                        style={{ transform: `scaleX(${Math.max(share, 0.03)})` }}
                    />
                ) : (
                    <div className="progress-sweep absolute inset-y-0 left-0 w-2/5 rounded-full bg-success" />
                )}
            </div>
        </div>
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
        <li className="flex flex-col gap-2 rounded-xl bg-surface-2/60 px-4 py-3.5 shadow-[inset_0_0_0_1px_var(--line)]">
            <div className="flex items-center gap-3">
                <BrandIcon brand={connection.provider} className="size-5 shrink-0" />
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
                <p className="flex items-start gap-1.5 pl-8 text-footnote text-pretty text-warning">
                    <CircleAlert className="mt-0.5 size-3.5 shrink-0" aria-hidden="true" />
                    {connection.lastError}
                </p>
            )}
        </li>
    );
}

function Fact({ icon, title, children }: { icon: ReactNode; title: string; children: ReactNode }) {
    return (
        <div className="flex items-start gap-3">
            <span className="flex size-9 shrink-0 items-center justify-center rounded-lg bg-accent-soft text-accent [&>svg]:size-4.5" aria-hidden="true">
                {icon}
            </span>
            <div className="min-w-0">
                <p className="text-callout font-semibold text-fg">{title}</p>
                <p className="mt-0.5 text-footnote text-fg-2">{children}</p>
            </div>
        </div>
    );
}
