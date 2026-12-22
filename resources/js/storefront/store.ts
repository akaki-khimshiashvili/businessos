import { useSyncExternalStore } from 'react';
import { isFitProfile, type FitProfile } from './sizing';

/**
 * What a buyer keeps on this device: the bag, saved items, recently viewed ones and their delivery details (so the
 * next order is quicker). Each is a tiny store outside React: only the parts of the page that show it re-render when it
 * changes, and other tabs of the same shop follow along.
 */
interface Store<T> {
    get: () => T;
    set: (next: T | ((current: T) => T)) => void;
    subscribe: (listener: () => void) => () => void;
}

let scope = 'shop';

/** Separates shops that share one address (this app's /s/{name} pages): set once, before the first render. */
export function setStoreScope(name: string): void {
    scope = name;
}

function createStore<T>(name: string, fallback: T, isValid: (value: unknown) => value is T): Store<T> {
    const key = () => `sf:${scope}:${name}`;
    let state: T | undefined;
    const listeners = new Set<() => void>();

    const read = (): T => {
        try {
            const value: unknown = JSON.parse(localStorage.getItem(key()) ?? 'null');

            return isValid(value) ? value : fallback;
        } catch {
            return fallback;
        }
    };

    const get = () => (state ??= read());
    const emit = () => listeners.forEach((listener) => listener());

    // Another tab changed it.
    window.addEventListener('storage', (event) => {
        if (event.key === key()) {
            state = read();
            emit();
        }
    });

    return {
        get,
        set: (next) => {
            state = typeof next === 'function' ? (next as (current: T) => T)(get()) : next;

            try {
                localStorage.setItem(key(), JSON.stringify(state));
            } catch {
                // Private mode or full: it still works for this visit.
            }

            emit();
        },
        subscribe: (listener) => {
            listeners.add(listener);

            return () => listeners.delete(listener);
        },
    };
}

export function useStore<T>(store: Store<T>): T {
    return useSyncExternalStore(store.subscribe, store.get, store.get);
}

/* The bag ------------------------------------------------------------------------------------------------------ */

export interface BagLine {
    id: number;
    size: string | null;
    color: string | null;
    qty: number;
}

export const MAX_QTY = 10;

const isLines = (value: unknown): value is BagLine[] =>
    Array.isArray(value) && value.every((line) => typeof line === 'object' && line !== null && typeof (line as BagLine).id === 'number' && typeof (line as BagLine).qty === 'number');

export const bag = createStore<BagLine[]>('bag', [], isLines);

const sameLine = (a: Pick<BagLine, 'id' | 'size' | 'color'>, b: Pick<BagLine, 'id' | 'size' | 'color'>) => a.id === b.id && a.size === b.size && a.color === b.color;

export function addToBag(line: BagLine): void {
    bag.set((lines) => {
        const existing = lines.find((item) => sameLine(item, line));

        return existing
            ? lines.map((item) => (item === existing ? { ...item, qty: Math.min(MAX_QTY, item.qty + line.qty) } : item))
            : [...lines, { ...line, qty: Math.min(MAX_QTY, line.qty) }];
    });
}

export function setQty(line: BagLine, qty: number): void {
    bag.set((lines) => (qty <= 0 ? lines.filter((item) => !sameLine(item, line)) : lines.map((item) => (sameLine(item, line) ? { ...item, qty: Math.min(MAX_QTY, qty) } : item))));
}

export function removeFromBag(line: BagLine): void {
    bag.set((lines) => lines.filter((item) => !sameLine(item, line)));
}

/* Saved items and recently viewed ------------------------------------------------------------------------------ */

const isIds = (value: unknown): value is number[] => Array.isArray(value) && value.every((id) => typeof id === 'number');

export const saved = createStore<number[]>('saved', [], isIds);

export function toggleSaved(id: number): boolean {
    const isSaved = saved.get().includes(id);
    saved.set((ids) => (isSaved ? ids.filter((item) => item !== id) : [id, ...ids]));

    return !isSaved;
}

export const recent = createStore<number[]>('recent', [], isIds);

export function rememberViewed(id: number): void {
    recent.set((ids) => [id, ...ids.filter((item) => item !== id)].slice(0, 12));
}

/* The buyer's details ------------------------------------------------------------------------------------------ */

export interface Buyer {
    name: string;
    phone: string;
    city: string;
    address: string;
    /** The payment method picked (one of the shop's), or '' before picking. */
    payment: string;
    note: string;
}

const EMPTY_BUYER: Buyer = { name: '', phone: '', city: '', address: '', payment: '', note: '' };

const isBuyer = (value: unknown): value is Buyer => typeof value === 'object' && value !== null && typeof (value as Buyer).name === 'string';

const stored = createStore<Buyer>('buyer', EMPTY_BUYER, isBuyer);

/** Details saved by an earlier version lack the newer fields: they read as empty, never as undefined. */
export const buyer: Store<Buyer> = { ...stored, get: () => withDefaults(stored.get()) };

let lastStored: Buyer | null = null;
let lastFilled: Buyer = EMPTY_BUYER;

function withDefaults(value: Buyer): Buyer {
    // The same object for the same stored value, so React sees no change where there is none.
    if (value !== lastStored) {
        lastStored = value;
        lastFilled = { ...EMPTY_BUYER, ...value };
    }

    return lastFilled;
}

/* The size advisor --------------------------------------------------------------------------------------------- */

/** What the buyer told the size advisor (null: never used it). It never leaves the device. */
export const fitProfile = createStore<FitProfile | null>('fit', null, (value): value is FitProfile | null => value === null || isFitProfile(value));

export interface FitUnits {
    height: 'cm' | 'ft';
    weight: 'kg' | 'lb';
}

export const fitUnits = createStore<FitUnits>(
    'fit-units',
    { height: 'cm', weight: 'kg' },
    (value): value is FitUnits => typeof value === 'object' && value !== null && ['cm', 'ft'].includes((value as FitUnits).height) && ['kg', 'lb'].includes((value as FitUnits).weight),
);

/* Toasts ------------------------------------------------------------------------------------------------------- */

export interface Toast {
    id: number;
    message: string;
    action?: { label: string; run: () => void };
}

const isToast = (value: unknown): value is Toast | null => value === null || typeof value === 'object';

/** One message at a time (never stored: a fresh store per page load). */
export const toast: Store<Toast | null> = (() => {
    let state: Toast | null = null;
    const listeners = new Set<() => void>();

    return {
        get: () => state,
        set: (next) => {
            const value = typeof next === 'function' ? next(state) : next;
            state = isToast(value) ? value : null;
            listeners.forEach((listener) => listener());
        },
        subscribe: (listener) => {
            listeners.add(listener);

            return () => listeners.delete(listener);
        },
    };
})();

let toastTimer: number | undefined;
let toastId = 0;

export function notify(message: string, action?: Toast['action']): void {
    window.clearTimeout(toastTimer);
    toast.set({ id: ++toastId, message, action });
    toastTimer = window.setTimeout(() => toast.set(null), action ? 5200 : 3600);
}

/** Pauses hiding while the pointer is on the message, so a buyer can reach its button. */
export function holdToast(hold: boolean): void {
    window.clearTimeout(toastTimer);

    if (!hold) {
        toastTimer = window.setTimeout(() => toast.set(null), 2400);
    }
}
