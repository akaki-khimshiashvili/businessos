import type { Transition } from 'motion/react';

/**
 * Motion tokens.
 * - Default UI spring is critically damped (no bounce): calm, non-distracting.
 * - A little bounce only after a gesture that carried momentum (a flick).
 * - Durations stay under 300ms for UI.
 */
export const spring = {
    default: { type: 'spring', bounce: 0, duration: 0.35 } satisfies Transition,
    sheet: { type: 'spring', bounce: 0, duration: 0.4 } satisfies Transition,
    flick: { type: 'spring', bounce: 0.15, duration: 0.4 } satisfies Transition,
};

export const ease = {
    out: [0.23, 1, 0.32, 1] as const,
    inOut: [0.77, 0, 0.175, 1] as const,
    drawer: [0.32, 0.72, 0, 1] as const,
};

/** Exponential-decay momentum projection (how far a flick would travel). */
export function project(velocityPxPerSecond: number, decelerationRate = 0.998): number {
    return ((velocityPxPerSecond / 1000) * decelerationRate) / (1 - decelerationRate);
}

/** Progressive resistance past a boundary instead of a hard stop. */
export function rubberband(overshoot: number, dimension: number, constant = 0.55): number {
    return (overshoot * dimension * constant) / (dimension + constant * Math.abs(overshoot));
}
