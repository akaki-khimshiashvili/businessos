import { router, usePage } from '@inertiajs/react';
import { useEffect, useRef, useSyncExternalStore } from 'react';
import { isNotificationBroadcast } from './useLiveNotifications';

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

/** Comments, orders and stock come in runs: one chime, then quiet about the same thing for this long. */
const GROUP_QUIET_MS = 60_000;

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

/** Whether the browser lets this page make sound right now (it does not before the first click or key press). */
function canPlaySound(): boolean {
    return audio()?.state === 'running';
}

/**
 * Alerts for the shop's new notifications, on every page of the app: a chat that needs the team or a new order chimes
 * wherever they are (orders have their own sound), a run of comments or orders only once a minute; anything else only when they are away from the screen. Away (minimised, another
 * tab or program in front) there is a desktop notification too. Nothing sounds for chats the AI assistant is answering,
 * or for each further message: the server sends no notification for those. Browsers only allow sound after the page has
 * been clicked or typed in once, so the audio is unlocked then.
 */
export function useChatSounds() {
    const shopId = usePage().props.shop?.id;
    const lastMessageAt = useRef(0);
    const lastOfGroup = useRef(new Map<string, number>());

    useEffect(() => {
        const unlock = () => audio();
        window.addEventListener('pointerdown', unlock, { once: true });
        window.addEventListener('keydown', unlock, { once: true });

        return () => {
            window.removeEventListener('pointerdown', unlock);
            window.removeEventListener('keydown', unlock);
        };
    }, []);

    useEffect(() => {
        return router.on('live', (event) => {
            const payload = event.detail.payload;

            if (!isNotificationBroadcast(payload) || payload.shopId !== shopId) {
                return;
            }

            const { item } = payload;
            const prefs = alertPrefs();
            const away = document.visibilityState !== 'visible' || !document.hasFocus();
            const isChat = item.kind === 'chat' || item.kind === 'handoff' || item.kind === 'lead' || item.kind === 'order' || item.kind === 'test';

            // Every tab hears every event, so each keeps the same count and none chimes for the others.
            const comesInRuns = item.group !== null && (item.comment || item.kind === 'order' || item.kind === 'stock');
            const quiet = comesInRuns && Date.now() - (lastOfGroup.current.get(item.group as string) ?? 0) < GROUP_QUIET_MS;

            if (comesInRuns && !quiet) {
                lastOfGroup.current.set(item.group as string, Date.now());
            }

            if ((!isChat && !away) || !claim(item.id)) {
                return;
            }

            const gapPassed = item.sound === 'order' || Date.now() - lastMessageAt.current >= MESSAGE_GAP_MS;

            if (prefs.sound && gapPassed && !quiet) {
                lastMessageAt.current = Date.now();
                playChatSound(item.sound, prefs.volume);
            }

            // In front and focused, the page itself shows what happened; otherwise the system notification does.
            if (prefs.desktop && away && desktopNotificationsSupported() && Notification.permission === 'granted') {
                const notification = new Notification(item.title, {
                    body: item.body,
                    // The same tag replaces the earlier pop-up instead of piling up.
                    tag: `bos-${comesInRuns ? item.group : item.id}`,
                    icon: '/favicon.png',
                    // The page's own sound (at the chosen volume) is enough; if it cannot play, the system's sounds instead.
                    silent: quiet || (prefs.sound && canPlaySound()),
                });

                notification.onclick = () => {
                    window.focus();
                    notification.close();
                    router.visit(item.kind === 'test' ? route('inbox.index') : route('notifications.open', item.id));
                };
            }
        });
    }, [shopId]);
}
