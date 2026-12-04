import { useEcho } from '@laravel/echo-react';
import { router, usePage } from '@inertiajs/react';
import { useEffect, useRef, useSyncExternalStore } from 'react';
import { useT } from '@/lib/i18n';

/** What the server asks the open pages to play (see App\Events\ChatUpdated). */
export type ChatSound = 'message' | 'order';

/** How this device alerts the team. Kept per device: a phone and the shop's computer may want different things. */
export interface AlertPrefs {
    /** Play a sound for buyers' messages and ready orders. */
    sound: boolean;
    /** 0–1. */
    volume: number;
    /** A desktop (Windows / macOS) notification while the app is minimised or in another tab. */
    desktop: boolean;
}

const PREFS_KEY = 'bos:alert-prefs';
const DEFAULT_PREFS: AlertPrefs = { sound: true, volume: 0.7, desktop: true };
const PREFS_EVENT = 'bos:alert-prefs';

/** A burst of messages is one chime; an order always sounds. */
const MESSAGE_GAP_MS = 1500;

/** Every open tab hears the event: only the first one to claim it alerts. */
const CLAIM_MS = 2000;

let cachedRaw: string | null | undefined;
let cachedPrefs: AlertPrefs = DEFAULT_PREFS;

export function alertPrefs(): AlertPrefs {
    let raw: string | null = null;

    try {
        raw = window.localStorage.getItem(PREFS_KEY);
    } catch {
        return DEFAULT_PREFS;
    }

    if (raw !== cachedRaw) {
        cachedRaw = raw;

        try {
            cachedPrefs = { ...DEFAULT_PREFS, ...(raw ? (JSON.parse(raw) as Partial<AlertPrefs>) : {}) };
        } catch {
            cachedPrefs = DEFAULT_PREFS;
        }
    }

    return cachedPrefs;
}

export function setAlertPrefs(change: Partial<AlertPrefs>) {
    try {
        window.localStorage.setItem(PREFS_KEY, JSON.stringify({ ...alertPrefs(), ...change }));
    } catch {
        // No storage (private mode): the change lasts until the page reloads.
        cachedPrefs = { ...cachedPrefs, ...change };
    }

    window.dispatchEvent(new Event(PREFS_EVENT));
}

function subscribe(onChange: () => void) {
    window.addEventListener(PREFS_EVENT, onChange);
    // Changed in another tab.
    window.addEventListener('storage', onChange);

    return () => {
        window.removeEventListener(PREFS_EVENT, onChange);
        window.removeEventListener('storage', onChange);
    };
}

/** The device's alert settings, live. */
export function useAlertPrefs(): AlertPrefs {
    return useSyncExternalStore(subscribe, alertPrefs, () => DEFAULT_PREFS);
}

let context: AudioContext | null = null;

function audio(): AudioContext | null {
    const Context = window.AudioContext ?? (window as unknown as { webkitAudioContext?: typeof AudioContext }).webkitAudioContext;

    if (!Context) {
        return null;
    }

    context ??= new Context();

    if (context.state === 'suspended') {
        void context.resume();
    }

    return context;
}

/** One soft note: a quick rise, then a natural fade. */
function note(ctx: AudioContext, frequency: number, start: number, duration: number, volume: number, type: OscillatorType) {
    const oscillator = ctx.createOscillator();
    const gain = ctx.createGain();

    oscillator.type = type;
    oscillator.frequency.value = frequency;
    gain.gain.setValueAtTime(0.0001, start);
    gain.gain.exponentialRampToValueAtTime(Math.max(0.0002, volume), start + 0.015);
    gain.gain.exponentialRampToValueAtTime(0.0001, start + duration);
    oscillator.connect(gain).connect(ctx.destination);
    oscillator.start(start);
    oscillator.stop(start + duration + 0.05);
}

/** Plays a sound at the given loudness (0–1), whatever the settings say: the settings' "Play" buttons use it too. */
export function playChatSound(sound: ChatSound, volume = alertPrefs().volume) {
    const ctx = audio();

    if (!ctx || volume <= 0) {
        return;
    }

    // Loudness feels logarithmic: square the slider so its lower half stays usable.
    const level = volume * volume;
    const now = ctx.currentTime + 0.02;

    if (sound === 'order') {
        // A bright rising arpeggio, played twice: hard to miss, clearly not an ordinary message.
        [0, 0.55].forEach((offset) => {
            note(ctx, 1046.5, now + offset, 0.35, 0.32 * level, 'triangle');
            note(ctx, 1318.5, now + offset + 0.12, 0.35, 0.32 * level, 'triangle');
            note(ctx, 1568, now + offset + 0.24, 0.5, 0.34 * level, 'triangle');
        });

        return;
    }

    // A short, soft two-note chime.
    note(ctx, 880, now, 0.25, 0.22 * level, 'sine');
    note(ctx, 1318.5, now + 0.11, 0.35, 0.2 * level, 'sine');
}

/** Whether this tab is the one that alerts for this event (other open tabs stay quiet). */
function claim(id: string): boolean {
    try {
        const key = `bos:sound-claim:${id}`;
        const claimed = Number(window.localStorage.getItem(key) ?? 0);

        if (Date.now() - claimed < CLAIM_MS) {
            return false;
        }

        window.localStorage.setItem(key, String(Date.now()));
    } catch {
        // No storage (private mode): every tab alerts.
    }

    return true;
}

export function desktopNotificationsSupported(): boolean {
    return typeof window !== 'undefined' && 'Notification' in window;
}

/**
 * Plays a sound when a buyer writes and a different one when an order is ready to confirm, on every page of the app, and
 * shows a desktop notification while the app is minimised or another tab is in front. Browsers only allow sound after the
 * page has been clicked or typed in once, so the audio is unlocked then.
 */
export function useChatSounds() {
    const t = useT();
    const shopId = usePage().props.shop?.id ?? 0;
    const lastMessageAt = useRef(0);

    useEffect(() => {
        const unlock = () => audio();
        window.addEventListener('pointerdown', unlock, { once: true });
        window.addEventListener('keydown', unlock, { once: true });

        return () => {
            window.removeEventListener('pointerdown', unlock);
            window.removeEventListener('keydown', unlock);
        };
    }, []);

    useEcho<{ conversationId: number; sound: ChatSound | null; buyer?: string | null; preview?: string | null }>(
        `shop.${shopId}`,
        '.chat.updated',
        ({ conversationId, sound, buyer, preview }) => {
            const prefs = alertPrefs();

            if (!sound) {
                return;
            }

            if (sound === 'message') {
                if (Date.now() - lastMessageAt.current < MESSAGE_GAP_MS) {
                    return;
                }

                lastMessageAt.current = Date.now();
            }

            if (!claim(`${conversationId}:${sound}`)) {
                return;
            }

            if (prefs.sound) {
                playChatSound(sound, prefs.volume);
            }

            // In front and focused, the page itself shows what happened; otherwise the system notification does.
            const inBackground = document.visibilityState !== 'visible' || !document.hasFocus();

            if (prefs.desktop && inBackground && desktopNotificationsSupported() && Notification.permission === 'granted') {
                const title = sound === 'order' ? t('Order ready to confirm') : t('New message');
                const who = buyer || t('A buyer');
                const notification = new Notification(title, {
                    body: sound === 'order' ? t(':name finished an order with the assistant.', { name: who }) : preview ? `${who}: ${preview}` : who,
                    tag: `bos-chat-${conversationId}`,
                    icon: '/favicon.png',
                    // The sound comes from the page (at the chosen volume): the system stays quiet unless sounds are off.
                    silent: prefs.sound,
                });

                notification.onclick = () => {
                    window.focus();
                    notification.close();
                    router.visit(conversationId > 0 ? route('inbox.show', conversationId) : route('inbox.index'));
                };
            }
        },
        [shopId, t],
    );
}
