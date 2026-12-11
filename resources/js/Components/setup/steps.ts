import { Bot, CircleHelp, Globe, MessagesSquare, Package, Store, Truck, type LucideIcon } from 'lucide-react';

export type SetupStepKey = 'shop' | 'products' | 'delivery' | 'channels' | 'assistant' | 'website' | 'answers';

export interface SetupStepInfo {
    icon: LucideIcon;
    title: string;
    text: string;
    action: string;
    href: () => string;
    /** A second way to do it (import from Excel, the step-by-step guide). */
    extra?: { label: string; href: () => string };
}

/** What each first step is about and where it is done. Texts are translation keys (lang/ka.json). */
export const SETUP_STEPS: Record<SetupStepKey, SetupStepInfo> = {
    shop: {
        icon: Store,
        title: "Your shop's details",
        text: 'Add your phone and city. They go on delivery lists and in messages to buyers.',
        action: 'Add details',
        href: () => route('settings.shop'),
    },
    products: {
        icon: Package,
        title: 'Add your first products',
        text: 'A photo, the price and the sizes with stock. The AI assistant and your website sell only what is here.',
        action: 'Add a product',
        href: () => route('products.create'),
        extra: { label: 'Import from Excel', href: () => route('products.import.create') },
    },
    delivery: {
        icon: Truck,
        title: 'Delivery and payment',
        text: 'Set the delivery price (by city too, if it differs), how buyers pay, and delivery times if you need them.',
        action: 'Set up delivery',
        href: () => `${route('settings.shop')}#delivery`,
    },
    channels: {
        icon: MessagesSquare,
        title: 'Connect Instagram and Facebook',
        text: 'Messages from buyers arrive here, and the AI assistant answers them for you, day and night.',
        action: 'Connect',
        href: () => route('settings.channels'),
        extra: { label: 'Step-by-step guide', href: () => route('guide') },
    },
    assistant: {
        icon: Bot,
        title: 'Turn on the AI assistant',
        text: 'It starts switched off. Once on, it answers buyers in Instagram and Facebook chats day and night and collects their orders for you to confirm.',
        action: 'Turn it on',
        href: () => `${route('settings.channels')}#assistant`,
    },
    website: {
        icon: Globe,
        title: 'Open your website',
        text: 'Pick a look and an address. Your products appear there on their own, and buyers order in a chat.',
        action: 'Set up the website',
        href: () => route('website.index'),
    },
    answers: {
        icon: CircleHelp,
        title: 'Answers for buyers',
        text: 'Write your return rules and answers to common questions. The website shows them and the AI assistant uses them.',
        action: 'Write answers',
        href: () => `${route('settings.shop')}#answers`,
    },
};
