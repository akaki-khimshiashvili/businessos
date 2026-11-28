import { BadgeCheck, ChevronDown, KeyRound, Link2, Monitor, MonitorSmartphone, Plug, Smartphone, Store, UserCog } from "lucide-react";
import { useEffect, useState, type ReactNode } from "react";
import { PressPath, type GuideStep } from "@/Components/guide/GuideStep";
import { MockScreen } from "@/Components/guide/MockScreen";
import { PageHeader } from "@/Components/PageHeader";
import { LinkButton } from "@/Components/ui/Button";
import { SegmentedControl } from "@/Components/ui/SegmentedControl";
import { cn } from "@/lib/cn";
import { useT } from "@/lib/i18n";

type Network = "instagram" | "facebook";

type Step = GuideStep;

type Device = "phone" | "computer";

/** What to tap or click in a step: different on a phone and a computer, the same on both, or only on a phone. */
type How = ({ phone: string[]; computer: string[] } | { both: string[] } | { phoneOnly: string[] } | { instagramApp: string[] }) & {
    /** Real screenshots of BusinessOS, one per line of the list (null for a line without one), per device. */
    photos?: Partial<Record<Device, (string | null)[]>>;
};

/** A screenshot taken in the real app (public/images/guide), for a phone or a desktop. */
const shot = (device: Device, name: string) => `/images/guide/${device === "phone" ? "phone" : "desktop"}/${name}.webp`;

/**
 * The setup guide: how to connect Instagram and Facebook, step by step, with a drawn screen for each step that
 * outlines what to press. Meta's own buttons are named in English, as most shops see them; the screens are in the same
 * place in any language.
 */
export default function GuideIndex({ canConnect }: { canConnect: boolean }) {
    const t = useT();
    const [network, setNetwork] = useState<Network>(() =>
        typeof window !== "undefined" && new URLSearchParams(window.location.search).get("for") === "facebook" ? "facebook" : "instagram",
    );

    // One guide that fits the screen: phone screenshots and wording on a phone, the desktop web app on a computer.
    const device = useDevice();
    const networkName = network === "instagram" ? "Instagram" : "Facebook";
    const otherName = network === "instagram" ? "Facebook" : "Instagram";

    const connectStep: Step = {
        title: t("Open Connected accounts in BusinessOS"),
        text: t("Signed in as the shop owner, on a phone or a computer."),
        path: [t("More"), t("Connected accounts"), t("Connect :network", { network: networkName })],
        screen: {
            brand: "businessos",
            title: t("Connected accounts"),
            rows: [
                { kind: "section", label: networkName },
                { kind: "row", label: network === "instagram" ? t("Direct messages of your Instagram professional account.") : t("Messenger messages of your Facebook Page.") },
                { kind: "button", label: t("Connect :network", { network: networkName }), highlight: true },
                { kind: "section", label: otherName },
                { kind: "button", label: t("Connect :network", { network: otherName }), secondary: true },
            ],
        },
    };

    const loginStep: Step = {
        title: t("Log in with Facebook"),
        text: t("Facebook’s window opens. Use the Facebook account that manages your shop’s Page. If it already knows you, just continue."),
        path: ["Continue as …"],
        screen: {
            brand: "facebook",
            title: "Facebook",
            rows: [
                { kind: "profile", name: "Nino", detail: "BusinessOS" },
                { kind: "button", label: "Continue as Nino", highlight: true },
                { kind: "button", label: "Edit previous settings", secondary: true },
            ],
        },
    };

    const permissionsStep: Step = {
        title: t("Review and save"),
        text: t("BusinessOS needs them to read and answer your messages. It never posts anything for you."),
        path: ["Save", "Got it"],
        screen: {
            brand: "facebook",
            title: "Review what BusinessOS can do",
            rows: [
                { kind: "toggle", label: "Manage and access messages", on: true },
                { kind: "toggle", label: "Read profile and posts", on: true },
                { kind: "toggle", label: "Manage comments", on: true },
                { kind: "button", label: "Save", highlight: true },
            ],
        },
    };

    const doneStep = (account: string): Step => ({
        title: t("Done: check that it works"),
        text: t("You are back in BusinessOS and the account shows as connected. Write to your shop from another account: the message appears in Chats within seconds."),
        screen: {
            brand: "businessos",
            title: t("Connected accounts"),
            rows: [
                { kind: "success", label: t("Connected"), detail: account },
                { kind: "row", label: t("Chats"), detail: t("1 new message") },
            ],
        },
    });

    const steps: Record<Network, Step[]> = {
        instagram: [
            {
                title: t("Switch Instagram to a professional account"),
                text: t("Messages can be connected only from a professional account. It is free, and nothing about your profile changes for buyers. Already professional? Skip this step."),
                path: ["☰", "Settings and activity", "Profile type and tools", "Profile type", "Professional"],
                screen: {
                    brand: "instagram",
                    title: "Profile type and tools",
                    rows: [
                        { kind: "section", label: "Your profile" },
                        { kind: "row", label: "Profile type", detail: "Professional", highlight: true },
                        { kind: "section", label: "Your core tools" },
                        { kind: "row", label: "Insights" },
                        { kind: "row", label: "Messaging tools" },
                    ],
                },
            },
            {
                title: t("Link it to your shop’s Facebook Page"),
                text: t("Instagram messages reach BusinessOS through Facebook, so the account must be linked to a Page you manage. No Page yet? Instagram offers to create one right there."),
                path: ["Edit profile", "Facebook · Connect", "Continue", "Log in to Facebook"],
                screen: {
                    brand: "instagram",
                    title: "Edit profile",
                    rows: [
                        { kind: "section", label: "Public business information" },
                        { kind: "row", label: "Facebook", detail: "Connect", highlight: true },
                        { kind: "row", label: "Category", detail: "Clothing (Brand)" },
                        { kind: "row", label: "Contact options" },
                        { kind: "row", label: "Action buttons", detail: "None active" },
                    ],
                },
            },
            {
                title: t("Allow access to messages"),
                text: t("Without this switch Instagram does not pass messages on to any app, so nothing would arrive."),
                path: ["Settings and activity", "Messages and story replies", "Message requests", "Allow access to messages"],
                screen: {
                    brand: "instagram",
                    title: "Message requests",
                    rows: [
                        { kind: "section", label: "Connected tools" },
                        { kind: "toggle", label: "Allow access to messages", on: true, highlight: true },
                        { kind: "section", label: "Who can send you message requests" },
                        { kind: "check", label: "Everyone", checked: true },
                    ],
                },
            },
            connectStep,
            loginStep,
            {
                title: t("Choose your business and the shop’s Instagram account"),
                text: t("Facebook shows “Select the business assets to share with BusinessOS”. Pick your business portfolio and the shop’s Instagram account."),
                path: ["Business portfolio", "Instagram Account", "Next"],
                screen: {
                    brand: "facebook",
                    title: "Select the business assets",
                    rows: [
                        { kind: "section", label: "Business portfolio" },
                        { kind: "row", label: "Nino's boutique" },
                        { kind: "section", label: "Instagram Account" },
                        { kind: "row", label: "nino.boutique", highlight: true },
                        { kind: "section", label: "Ad Account" },
                        { kind: "row", label: "Nino's boutique" },
                        { kind: "button", label: "Next" },
                    ],
                },
            },
            {
                title: t("Review and confirm"),
                text: t("Facebook shows “Review what you’ll share with BusinessOS”: your business, the Instagram account and what BusinessOS may do with it."),
                path: ["Confirm"],
                screen: {
                    brand: "facebook",
                    title: "Review what you'll share",
                    rows: [
                        { kind: "row", label: "Business", detail: "Nino's boutique" },
                        { kind: "row", label: "Instagram Account", detail: "nino.boutique" },
                        { kind: "button", label: "Confirm", highlight: true },
                    ],
                },
            },
            doneStep("nino.boutique"),
        ],
        facebook: [
            {
                title: t("Have a Facebook Page for your shop"),
                text: t("Messenger messages come to a Page, not to a personal profile, and you need full control of that Page. Already have one? Skip this step."),
                path: ["Menu", "Pages", "Nino's boutique"],
                screen: {
                    brand: "facebook",
                    title: "Pages",
                    rows: [
                        { kind: "section", label: "Your Pages" },
                        { kind: "row", label: "Nino's boutique", detail: "Full control", highlight: true },
                        { kind: "button", label: "Create new Page", secondary: true },
                    ],
                },
            },
            connectStep,
            loginStep,
            {
                title: t("Choose your shop’s Page"),
                text: t("Tick the Page buyers write to, then continue. Tick only the Pages BusinessOS should answer."),
                path: ["Opt in to current Pages only", "Nino's boutique", "Continue"],
                screen: {
                    brand: "facebook",
                    title: "Choose Pages",
                    rows: [
                        { kind: "check", label: "Nino's boutique", detail: "Facebook Page", checked: true, highlight: true },
                        { kind: "check", label: "Nino's blog", detail: "Facebook Page", checked: false },
                        { kind: "button", label: "Continue" },
                    ],
                },
            },
            permissionsStep,
            doneStep("Nino's boutique"),
        ],
    };

    // Exactly what to tap or click, on a phone and on a computer, for each step above (same order).
    const more = t("More");
    const connected = t("Connected accounts");
    const connectLabel = t("Connect :network", { network: networkName });

    const openBusinessOs: How = {
        phone: [
            t("Open BusinessOS on your phone and sign in as the shop owner."),
            t("Tap “:label” in the bar at the bottom of the screen.", { label: more }),
            t("Tap “:label”.", { label: connected }),
            t("In the :network card, tap “:label”.", { network: networkName, label: connectLabel }),
        ],
        computer: [
            t("Open BusinessOS in the browser and sign in as the shop owner."),
            t("Click “:label” in the menu on the left.", { label: more }),
            t("Click “:label”.", { label: connected }),
            t("In the :network card, click “:label”.", { network: networkName, label: connectLabel }),
        ],
        photos: {
            phone: [null, shot("phone", `${network}-1-more`), shot("phone", `${network}-2-connected-accounts`), shot("phone", `${network}-3-connect`)],
            computer: [null, shot("computer", `${network}-1-more`), shot("computer", `${network}-2-connected-accounts`), shot("computer", `${network}-3-connect`)],
        },
    };

    // Opening Chats: on a phone it is the chat icon at the top right; on a computer, the menu on the left.
    const openChats = (sent: string): How => ({
        phone: [
            t("Back in BusinessOS, the :network card shows the account as connected.", { network: networkName }),
            sent,
            t("Tap the chat icon in the top right corner of the screen: it opens “:label”. The message appears within a few seconds, already sorted.", { label: t("Chats") }),
        ],
        computer: [
            t("Back in BusinessOS, the :network card shows the account as connected.", { network: networkName }),
            sent,
            t("Click “:label” in the menu on the left. The message appears within a few seconds, already sorted.", { label: t("Chats") }),
        ],
        // Connected accounts with Instagram and Facebook both connected, as it really shows.
        photos: {
            phone: [shot("phone", "connected-both"), null, shot("phone", "chats-1-menu")],
            computer: [shot("computer", "connected-both"), null, shot("computer", "chats-1-menu")],
        },
    });

    const logIn: How = {
        phone: [
            t("A Facebook page opens in the browser (or the Facebook app asks you to continue)."),
            t("If it shows “Continue as …” with the name of the Page’s admin, tap it."),
            t("Otherwise tap “Log in to another account” and enter that account’s email or phone number and password, then tap “Log in”."),
            t("If Facebook sends you a code by SMS or email, enter it and tap “Continue”."),
        ],
        computer: [
            t("Facebook opens in the same browser tab."),
            t("If it shows “Continue as …” with the name of the Page’s admin, click it."),
            t("Otherwise click “Log in to another account”, enter that account’s email or phone number and password, and click “Log in”."),
            t("If Facebook asks for a code, enter it and click “Continue”."),
        ],
        // Facebook's "Continue as …" window, as it shows when connecting a Page.
        ...(network === "facebook" && {
            photos: {
                phone: [null, shot("computer", "facebook-meta-1-continue-as"), null, null],
                computer: [null, shot("computer", "facebook-meta-1-continue-as"), null, null],
            },
        }),
    };

    const allow: How = {
        both: [
            t("Facebook shows “Review BusinessOS’s access request”: what BusinessOS may do with your Page, such as reading and answering Messenger chats. Each line says “1 Page selected”."),
            t("Press “Save”."),
            t("Facebook says you are connected to BusinessOS. Press “Got it”: you are taken back to BusinessOS."),
        ],
        photos: {
            phone: [null, shot("computer", "facebook-meta-3-review"), shot("computer", "facebook-meta-4-connected")],
            computer: [null, shot("computer", "facebook-meta-3-review"), shot("computer", "facebook-meta-4-connected")],
        },
    };

    const how: Record<Network, How[]> = {
        instagram: [
            {
                instagramApp: [
                    t("Open the Instagram app in the shop’s account. Tap your profile picture in the bottom right corner, then ☰ in the top right corner."),
                    t("In “Settings and activity”, under “Your insights and tools”, tap “Profile type and tools”."),
                    t("Tap “Profile type”. If it already says “Professional”, this step is done."),
                    t("If it says “Personal”, tap “Switch profile type”, choose “Professional” and follow the screens (pick a category that fits the shop)."),
                ],
                photos: {
                    phone: [null, shot("phone", "instagram-meta-1-profile-type-and-tools"), shot("phone", "instagram-meta-2-profile-type"), shot("phone", "instagram-meta-3-professional")],
                },
            },
            {
                instagramApp: [
                    t("In the Instagram app, open your profile and tap “Edit profile”."),
                    t("Scroll down to “Public business information” and tap “Facebook” (it says “Connect”)."),
                    t("On “Connect or create a Facebook Page”, tap “Continue”."),
                    t("Tap “Log in to Facebook” and log in with the Facebook account that manages the shop’s Page."),
                    t("Choose the shop’s Page (or create one) and confirm."),
                ],
                photos: {
                    phone: [null, shot("phone", "instagram-meta-4-facebook-connect"), shot("phone", "instagram-meta-5-continue"), shot("phone", "instagram-meta-6-log-in"), null],
                },
            },
            {
                phoneOnly: [
                    t("Open the Instagram app on your phone, in the shop’s account. Tap your profile picture, then ☰ in the top right corner."),
                    t("In “Settings and activity”, under “How others can interact with you”, tap “Messages and story replies”."),
                    t("Tap “Message requests”."),
                    t("Under “Connected tools”, turn on “Allow access to messages”."),
                ],
                photos: {
                    phone: [null, shot("phone", "instagram-meta-7-messages"), shot("phone", "instagram-meta-8-message-requests"), shot("phone", "instagram-meta-9-allow-access")],
                },
            },
            openBusinessOs,
            logIn,
            {
                both: [
                    t("Under “Business portfolio”, choose your business. It is often already selected."),
                    t("Under “Instagram Account”, open the list and choose the shop’s account. Then press “Next” at the bottom."),
                    t("Not in the list? Close the list and press the blue link under it to connect an Instagram pro account. Log in to the shop’s Instagram, allow it, then choose it from the list."),
                    t("Leave “Ad Account” as it is: BusinessOS does not use it."),
                ],
                photos: {
                    phone: [null, shot("computer", "instagram-meta-10-business-assets"), null, null],
                    computer: [null, shot("computer", "instagram-meta-10-business-assets"), null, null],
                },
            },
            {
                both: [
                    t("Check the list: your business, the shop’s Instagram account, and what BusinessOS will be able to do."),
                    t("Press “Confirm”."),
                    t("You are taken back to BusinessOS."),
                ],
                photos: {
                    phone: [null, shot("computer", "instagram-meta-11-confirm"), null],
                    computer: [null, shot("computer", "instagram-meta-11-confirm"), null],
                },
            },
            openChats(t("From another Instagram account (a friend’s, or your personal one), send the shop a direct message.")),
        ],
        facebook: [
            {
                phone: [
                    t("Open the Facebook app and tap ☰ (Menu)."),
                    t("Tap “Pages”. The shop’s Page should be in the list; if it is not, tap “Create” and follow the steps."),
                    t("Open the Page and check that you can manage it: you need “Facebook access with full control”."),
                ],
                computer: [
                    t("Open facebook.com and click “Pages” in the menu on the left."),
                    t("Find the shop’s Page under “Pages you manage”, or click “Create new Page”."),
                    t("To check your access, switch to the Page and open “Settings” → “Page setup” → “Page access”. You need full control."),
                ],
            },
            openBusinessOs,
            logIn,
            {
                both: [
                    t("Facebook asks which Pages BusinessOS may access. Choose “Opt in to current Pages only”."),
                    t("Tick the shop’s Page and leave the other Pages unticked."),
                    t("Press “Continue”."),
                ],
                photos: {
                    phone: [null, null, shot("computer", "facebook-meta-2-choose-page")],
                    computer: [null, null, shot("computer", "facebook-meta-2-choose-page")],
                },
            },
            allow,
            openChats(t("From another Facebook account, send the Page a message in Messenger.")),
        ],
    };

    const before: Record<Network, { icon: ReactNode; text: string }[]> = {
        instagram: [
            { icon: <BadgeCheck />, text: t("An Instagram professional (business) account") },
            { icon: <Smartphone />, text: t("A phone with the Instagram app: one setting exists only there") },
            { icon: <Link2 />, text: t("A Facebook Page linked to it, that you manage") },
            { icon: <KeyRound />, text: t("The Facebook login of the Page’s admin") },
        ],
        facebook: [
            { icon: <Store />, text: t("A Facebook Page for the shop") },
            { icon: <UserCog />, text: t("Full control of that Page") },
            { icon: <KeyRound />, text: t("The Facebook login of the Page’s admin") },
        ],
    };

    const problems: { question: string; answer: string }[] = [
        {
            question: t("My Instagram account is not in the list"),
            answer: t("Facebook lists only the Instagram accounts in the business portfolio you picked. Press the blue “connect an Instagram pro account” link under the list and log in to the shop’s Instagram. If that is refused, the account is not professional yet: do step 1 of the Instagram guide, then connect again."),
        },
        {
            question: t("It says no Facebook Page was shared"),
            answer: t("In Facebook’s window every Page was left unticked. Connect again and tick your shop’s Page."),
        },
        {
            question: t("It is connected, but messages do not arrive"),
            answer: t("On Instagram, check that “Allow access to messages” is on (step 3). Messages sent before connecting are not brought over: only new ones arrive."),
        },
        {
            question: t("The connection stopped working"),
            answer: t("The Facebook login expired, or the password was changed. Press Connect again: chats and settings are kept."),
        },
    ];

    return (
        <div className="mx-auto w-full max-w-5xl">
            <PageHeader back={{ href: route("more"), label: t("More") }} title={t("Setup guide")} subtitle={t("Connect Instagram and Facebook so messages arrive in Chats by themselves.")} />

            <div className="flex flex-col gap-8">
                {/* Which account to connect. */}
                <div className="flex">
                    <SegmentedControl<Network>
                        label={t("Which account")}
                        value={network}
                        onChange={setNetwork}
                        options={[
                            { value: "instagram", label: "Instagram" },
                            { value: "facebook", label: "Facebook" },
                        ]}
                        className="h-11 w-full sm:w-72 [&>button]:text-callout"
                    />
                </div>

                {/* What to have ready: a short checklist, two columns on wide screens. */}
                <section aria-labelledby="before-heading" className="flex flex-col gap-3">
                    <h2 id="before-heading" className="px-1 text-headline text-fg">
                        {t("Before you start")}
                    </h2>
                    <ul className="grid grid-cols-1 gap-x-2 rounded-3xl bg-surface p-2 shadow-card sm:grid-cols-2">
                        {before[network].map((item) => (
                            <li key={item.text} className="flex items-center gap-3 rounded-2xl px-3 py-3">
                                <span className="flex size-9 shrink-0 items-center justify-center rounded-xl bg-accent-soft text-accent [&_svg]:size-4.5" aria-hidden="true">
                                    {item.icon}
                                </span>
                                <span className="min-w-0 text-callout leading-snug text-pretty text-fg">{item.text}</span>
                            </li>
                        ))}
                    </ul>
                    <p className="px-1 text-footnote leading-relaxed text-pretty text-fg-3">{t("Instagram and Facebook buttons are named in English below. In another language they are in the same place.")}</p>
                </section>

                <ol className="flex flex-col gap-4" aria-label={t("Steps")}>
                    {steps[network].map((step, index) => {
                        const current = how[network][index];
                        const hasPhotos = (current.photos?.[photoKey(current, device)] ?? []).some(Boolean);

                        return (
                        <li key={`${network}-${index}`} className={cn("grid grid-cols-1 items-start gap-5 rounded-[28px] bg-surface p-5 shadow-card sm:p-6 md:gap-8", !hasPhotos && "md:grid-cols-[minmax(0,1fr)_16.5rem]")}>
                            <div className="flex min-w-0 flex-col gap-3">
                                <div className="flex items-center gap-3">
                                    <span className="flex size-9 shrink-0 items-center justify-center rounded-full bg-accent text-callout font-semibold text-accent-fg tabular-nums">{index + 1}</span>
                                    <h3 className="text-headline text-pretty text-fg">{step.title}</h3>
                                </div>
                                {"phoneOnly" in how[network][index] && (
                                    <span className="inline-flex items-center gap-1.5 self-start rounded-full bg-warning-soft px-2.5 py-1 text-footnote font-semibold text-warning">
                                        <Smartphone className="size-3.5" aria-hidden="true" />
                                        {t("Only on a phone")}
                                    </span>
                                )}
                                <p className="text-callout leading-relaxed text-pretty text-fg-2">{step.text}</p>
                                {step.path && <PressPath path={step.path} />}
                                <DeviceSteps how={how[network][index]} device={device} />
                            </div>
                            {!hasPhotos && <MockScreen {...step.screen} className="justify-self-center md:sticky md:top-6 md:justify-self-end" />}
                        </li>
                        );
                    })}
                </ol>

                {/* The way to do it now, or who to ask. */}
                <section className="flex flex-col items-start gap-4 rounded-[28px] bg-accent-soft p-5 sm:flex-row sm:items-center sm:p-6">
                    <span className="flex size-11 shrink-0 items-center justify-center rounded-2xl bg-accent text-accent-fg" aria-hidden="true">
                        <Plug className="size-5" />
                    </span>
                    <div className="flex min-w-0 flex-1 flex-col gap-0.5">
                        <p className="text-headline text-fg">{t("Ready to connect?")}</p>
                        <p className="text-footnote leading-relaxed text-fg-2">
                            {canConnect ? t("It takes about two minutes.") : t("Only the shop owner can connect accounts. Send them this guide.")}
                        </p>
                    </div>
                    {canConnect && (
                        <LinkButton href={route("settings.channels")} className="shrink-0">
                            {t("Open Connected accounts")}
                        </LinkButton>
                    )}
                </section>

                <section aria-labelledby="problems-heading" className="flex flex-col gap-3">
                    <h2 id="problems-heading" className="px-1 text-headline text-fg">
                        {t("If something does not work")}
                    </h2>
                    <div className="overflow-hidden rounded-3xl bg-surface shadow-card [&>*+*]:border-t [&>*+*]:border-separator">
                        {problems.map((problem) => (
                            <details key={problem.question} className="group">
                                <summary className="flex cursor-pointer list-none items-center gap-3 px-5 py-4 text-callout font-semibold text-fg transition-colors duration-150 ease-out hover:bg-surface-2/60 [&::-webkit-details-marker]:hidden">
                                    <span className="min-w-0 flex-1 text-pretty">{problem.question}</span>
                                    <ChevronDown className="size-4.5 shrink-0 text-fg-3 transition-[rotate] duration-200 ease-[cubic-bezier(0.23,1,0.32,1)] group-open:rotate-180" aria-hidden="true" />
                                </summary>
                                {/* Fades in and settles a few pixels as the row opens (no movement with reduced motion). */}
                                <p className="px-5 pb-4 text-callout leading-relaxed text-pretty text-fg-2 transition-[opacity,translate] duration-200 ease-[cubic-bezier(0.23,1,0.32,1)] starting:-translate-y-1 starting:opacity-0 motion-reduce:starting:translate-y-0">
                                    {problem.answer}
                                </p>
                            </details>
                        ))}
                    </div>
                </section>
            </div>
        </div>
    );
}

/**
 * What to tap or click in one step, for the chosen device. A step that exists only in the Instagram app says so on a
 * computer and still lists the phone steps, so nobody is left looking for a setting the website does not have.
 */
function DeviceSteps({ how, device }: { how: How; device: Device }) {
    const t = useT();
    const list = "both" in how ? how.both : "phoneOnly" in how ? how.phoneOnly : "instagramApp" in how ? how.instagramApp : how[device];
    const photos = how.photos?.[photoKey(how, device)] ?? [];
    const onPhone = "phoneOnly" in how || "instagramApp" in how || ("phone" in how && device === "phone");

    return (
        <div className="flex flex-col gap-3 rounded-2xl bg-surface-2/70 p-4 shadow-[inset_0_0_0_1px_var(--line)]">
            {"phoneOnly" in how && device === "computer" && (
                <p className="flex items-start gap-2 rounded-xl bg-warning-soft px-3 py-2.5 text-footnote leading-relaxed text-warning">
                    <Smartphone className="mt-0.5 size-4 shrink-0" aria-hidden="true" />
                    {t("This setting is only in the Instagram app: instagram.com does not have it. Take your phone for this step.")}
                </p>
            )}
            <p className="flex items-center gap-1.5 text-footnote font-semibold text-fg-2">
                {"both" in how ? <MonitorSmartphone className="size-4" aria-hidden="true" /> : onPhone ? <Smartphone className="size-4" aria-hidden="true" /> : <Monitor className="size-4" aria-hidden="true" />}
                {"both" in how ? t("On a phone and on a computer") : "instagramApp" in how ? t("In the Instagram app") : onPhone ? t("On your phone") : t("On a computer")}
            </p>
            <ol className="flex flex-col gap-2.5">
                {list.map((line, position) => (
                    <li key={position} className="flex items-start gap-2.5 text-callout leading-relaxed text-pretty text-fg">
                        <span className="mt-0.5 flex size-5.5 shrink-0 items-center justify-center rounded-full bg-surface text-caption font-semibold text-fg-2 tabular-nums shadow-[inset_0_0_0_1px_var(--line)]">
                            {position + 1}
                        </span>
                        <span className="flex min-w-0 flex-1 flex-col gap-3">
                            <span>{line}</span>
                            {photos[position] && <Screenshot src={photos[position]} alt={line} />}
                        </span>
                    </li>
                ))}
            </ol>
        </div>
    );
}

/**
 * A real screenshot of the app with the thing to press framed in red. Phone shots stay phone-sized; desktop shots use
 * the width they have. Opens full size in a new tab.
 */
function Screenshot({ src, alt }: { src: string; alt: string }) {
    const isPhone = src.includes("/phone/");

    return (
        <a
            href={src}
            target="_blank"
            rel="noopener noreferrer"
            // The frame takes the picture's size: a phone screen stays phone-wide, a desktop window up to the column.
            className={cn(
                "block self-start overflow-hidden rounded-2xl shadow-[0_0_0_1px_var(--line),0_8px_24px_-12px_rgb(0_0_0/0.25)] transition-[translate] duration-500 ease-[cubic-bezier(0.37,0,0.63,1)] hover:-translate-y-0.5",
                isPhone ? "w-[min(100%,15rem)]" : "w-full max-w-xl",
            )}
        >
            <img src={src} alt={alt} loading="lazy" decoding="async" className="block w-full" />
        </a>
    );
}

/** Steps in the Instagram app always show the app's (phone) screenshots; the rest show the current screen's. */
function photoKey(how: How, device: Device): Device {
    return "phoneOnly" in how || "instagramApp" in how ? "phone" : device;
}

/** A computer when the screen is wide enough for the desktop layout of the app; follows window resizes. */
function useDevice(): Device {
    const query = "(min-width: 1024px)";
    const [wide, setWide] = useState(() => typeof window !== "undefined" && window.matchMedia(query).matches);

    useEffect(() => {
        const list = window.matchMedia(query);
        const onChange = () => setWide(list.matches);
        list.addEventListener("change", onChange);

        return () => list.removeEventListener("change", onChange);
    }, []);

    return wide ? "computer" : "phone";
}
