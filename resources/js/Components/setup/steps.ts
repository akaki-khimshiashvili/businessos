import { BookOpen, Bot, CalendarCheck, CircleHelp, Clock, ConciergeBell, Globe, MessagesSquare, Package, Store, Truck, UserRound, type LucideIcon } from 'lucide-react';
import type { BusinessType } from '@/types/global';

export type SetupStepKey = 'shop' | 'products' | 'delivery' | 'hours' | 'services' | 'doctors' | 'channels' | 'assistant' | 'knowledge' | 'website' | 'booking_page' | 'answers';

export interface SetupStepInfo {
    icon: LucideIcon;
    title: string;
    /** Why it matters, in a sentence. */
    text: string;
    /** What to do there, in order. */
    how: string[];
    action: string;
    href: () => string;
    /** A second way to do it (import from Excel, the step-by-step guide). */
    extra?: { label: string; href: () => string };
    /** Not needed to start: shown under "When you are ready". */
    later?: boolean;
}

/**
 * What each first step is about and where it is done. Texts are translation keys (lang/ka.json); a clinic's words
 * become an appointments business's own through t().
 */
const STEPS: Record<SetupStepKey, SetupStepInfo> = {
    shop: {
        icon: Store,
        title: "Your shop's details",
        text: 'Add your phone and city. They go on delivery lists and in messages to buyers.',
        how: ['Write the phone number buyers can call.', 'Add the city, and the address if buyers can collect orders.', 'Save.'],
        action: 'Add details',
        href: () => route('settings.shop'),
    },
    products: {
        icon: Package,
        title: 'Add your first products',
        text: 'A photo, the price and the sizes with stock. The AI assistant and your website sell only what is here.',
        how: ['Start with the few products people ask about most.', 'Give each one a photo, a price and how many you have.', 'Have a list already? Bring them all in from Excel.'],
        action: 'Add a product',
        href: () => route('products.create'),
        extra: { label: 'Import from Excel', href: () => route('products.import.create') },
    },
    delivery: {
        icon: Truck,
        title: 'Delivery and payment',
        text: 'Set the delivery price (by city too, if it differs), how buyers pay, and delivery times if you need them.',
        how: ['Write the usual delivery price. Free delivery is 0.', 'Add the cities where the price is different.', 'Choose how buyers can pay.'],
        action: 'Set up delivery',
        href: () => `${route('settings.shop')}#delivery`,
    },
    hours: {
        icon: Clock,
        title: "The clinic's opening hours",
        text: 'Visits can only be booked while you are open.',
        how: ['Switch on the days you work and set the hours.', 'Add the holidays you already know about.', 'Someone works different hours? You can set theirs later, in their profile.'],
        action: 'Set the hours',
        href: () => route('booking.settings'),
    },
    services: {
        icon: ConciergeBell,
        title: 'Add the services you offer',
        text: 'Patients choose from this list, and the AI assistant takes prices from here.',
        how: ['Add each service with its price.', 'Set how long it takes: the free times are worked out from it.', 'Start with the ones booked most and add the rest later.'],
        action: 'Add services',
        href: () => route('services.index'),
    },
    doctors: {
        icon: UserRound,
        title: 'Add the doctors',
        text: 'Every visit is booked with a person, so each service needs someone who does it.',
        how: ['See patients yourself? Add yourself first.', 'Invite the others: each gets a login and a calendar of their own.', 'Choose the services each person does.'],
        action: 'Add doctors',
        href: () => route('doctors.index'),
    },
    channels: {
        icon: MessagesSquare,
        title: 'Connect Instagram and Facebook',
        text: 'Messages from buyers arrive here, and the AI assistant answers them for you, day and night.',
        how: ['Have the Facebook login that manages your page ready.', 'Press Connect and choose your page and Instagram account.', 'New messages start arriving here by themselves.'],
        action: 'Connect',
        href: () => route('settings.channels'),
        extra: { label: 'Step-by-step guide', href: () => route('guide') },
    },
    assistant: {
        icon: Bot,
        title: 'Turn on the AI assistant',
        text: 'It starts switched off. Once on, it answers buyers in Instagram and Facebook chats day and night and collects their orders for you to confirm.',
        how: ['Try it first: write to it the way a buyer would.', 'Something is wrong? Correct it in your details and ask again.', 'Happy with the answers? Switch it on.'],
        action: 'Turn it on',
        href: () => route('settings.ai'),
        extra: { label: 'Try it first', href: () => route('settings.ai.test') },
    },
    knowledge: {
        icon: BookOpen,
        title: 'Answers to common questions',
        text: 'The AI assistant answers from what you write here, for example about parking, payment or cancelling.',
        how: ['Think of the questions you answer every day.', 'Write each answer the way you would say it.'],
        action: 'Write answers',
        href: () => route('knowledge.index'),
        later: true,
    },
    website: {
        icon: Globe,
        title: 'Open your website',
        text: 'Pick a look and an address. Your products appear there on their own, and buyers order in a chat.',
        how: ['Choose a design you like.', 'Pick the address.', 'Publish it and put the link in your Instagram profile.'],
        action: 'Set up the website',
        href: () => route('website.index'),
        later: true,
    },
    booking_page: {
        icon: CalendarCheck,
        title: 'Open your booking page',
        text: 'Patients pick a free time themselves, without writing to you.',
        how: ['Create the page with one press.', 'Put its link in your Instagram profile.'],
        action: 'Open the booking page',
        href: () => route('booking.settings'),
        later: true,
    },
    answers: {
        icon: CircleHelp,
        title: 'Answers for buyers',
        text: 'Write your return rules and answers to common questions. The website shows them and the AI assistant uses them.',
        how: ['Say when and how something can be returned.', 'Add the questions buyers ask most, with your answers.'],
        action: 'Write answers',
        href: () => `${route('settings.shop')}#answers`,
        later: true,
    },
};

/** What a clinic or appointments business does differently in a step it shares with shops. */
const BOOKING: Partial<Record<SetupStepKey, Partial<SetupStepInfo>>> = {
    shop: {
        title: "The clinic's details",
        text: 'Patients are told this phone number and address when they ask or book.',
        how: ['Write the phone number patients can call.', 'Add the city and the address, so people can find you.', 'Save.'],
    },
    channels: { text: 'Messages from patients arrive here, and the AI assistant answers them and books visits, day and night.' },
    assistant: {
        text: 'It starts switched off. Once on, it answers patients day and night, offers free times and books visits into your calendar.',
        how: ['Try it first: write to it the way a patient would.', 'Something is wrong? Correct it in your services or details and ask again.', 'Happy with the answers? Switch it on.'],
    },
};

/** The same for an AI responder: it only answers questions, from what the business wrote. */
const RESPONDER: Partial<Record<SetupStepKey, Partial<SetupStepInfo>>> = {
    shop: {
        title: 'Business details',
        text: 'The assistant gives customers this phone number and address when they ask.',
        how: ['Write the phone number customers can call.', 'Add the city, and the address if customers come to you.', 'Save.'],
    },
    channels: { text: 'Messages from customers arrive here, and the AI assistant answers them for you, day and night.' },
    knowledge: {
        title: 'Tell the AI about your business',
        text: 'It answers customers only from what is written here: what it does not know, it passes to you.',
        how: ['List your services with their prices.', 'Add your working hours, where you work and how customers pay.', 'Short on time? The AI can fill it in from your Instagram, Facebook or website, and you check it.'],
        action: 'Write what it should know',
        extra: { label: 'Fill in automatically', href: () => `${route('settings.shop')}#autofill` },
        later: false,
    },
    assistant: {
        text: 'It starts switched off. Once on, it answers customers day and night and calls you when a person is needed.',
        how: ['Try it first: write to it the way a customer would.', 'Something is wrong? Correct what the AI knows and ask again.', 'Happy with the answers? Switch it on.'],
    },
};

/** A step in the words of this kind of business. */
export function setupStep(key: SetupStepKey, type: BusinessType): SetupStepInfo {
    const own = type === 'responder' ? RESPONDER[key] : type === 'shop' ? undefined : BOOKING[key];

    return { ...STEPS[key], ...own };
}
