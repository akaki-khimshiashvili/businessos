import { gsap } from 'gsap';
import { ScrollTrigger } from 'gsap/ScrollTrigger';
import Lenis from 'lenis';
import 'lenis/dist/lenis.css';
import { useLayoutEffect, type DependencyList, type RefObject } from 'react';

/**
 * The website's motion: GSAP draws it, Lenis (the only smooth-scroll engine) eases the mouse wheel and feeds
 * ScrollTrigger from GSAP's own clock, so scrubbed parallax and the page scroll stay on one frame. Touch keeps the
 * phone's native scroll. When the buyer asks for less motion, none of it starts: everything is drawn in its final state.
 */
gsap.registerPlugin(ScrollTrigger);

export { gsap, ScrollTrigger };

export const EASE = 'expo.out';

export function prefersReducedMotion(): boolean {
    return window.matchMedia('(prefers-reduced-motion: reduce)').matches;
}

/** A mouse or trackpad that can hover (no pointer effects on touch screens). */
export function finePointer(): boolean {
    return window.matchMedia('(hover: hover) and (pointer: fine)').matches;
}

let lenis: Lenis | null = null;

/** Starts smooth wheel scrolling for the page; returns its cleanup. Does nothing under reduced motion. */
export function startSmoothScroll(): () => void {
    if (lenis || prefersReducedMotion()) {
        return () => {};
    }

    const instance = new Lenis({
        autoRaf: false,
        lerp: 0.11,
        // Bag, search, filters, dropdowns: lists that scroll on their own keep their own native scrolling.
        allowNestedScroll: true,
        prevent: (node) => node.closest?.('.sheet, .dropdown, .mega-panel, [role="dialog"]') !== null,
    });
    const tick = (time: number) => instance.raf(time * 1000);

    instance.on('scroll', ScrollTrigger.update);
    gsap.ticker.add(tick);
    // A long hitch (a slow phone still loading) counts as one short frame, so an entrance is never skipped to its end.
    gsap.ticker.lagSmoothing(120, 33);
    lenis = instance;

    // Late fonts and photos change the page's height: measure again once they are in.
    const refresh = () => {
        instance.resize();
        ScrollTrigger.refresh();
    };
    document.fonts?.ready.then(refresh).catch(() => {});
    window.addEventListener('load', refresh);

    return () => {
        window.removeEventListener('load', refresh);
        gsap.ticker.remove(tick);
        instance.destroy();
        lenis = null;
    };
}

/** A panel is open: the page under it holds still (and the wheel inside the panel scrolls the panel). */
export function holdScroll(held: boolean): void {
    if (held) {
        lenis?.stop();
    } else {
        lenis?.start();
    }
}

/** Puts the page at a spot at once (restoring a page, a new set of filters), without a smooth scroll fighting it. */
export function jumpTo(top: number): void {
    if (lenis) {
        lenis.resize();
        lenis.scrollTo(Math.max(0, top), { immediate: true, force: true });
    } else {
        window.scrollTo(0, Math.max(0, top));
    }
}

/**
 * Runs a GSAP setup inside a context scoped to an element, before the first paint (so nothing flashes in its final
 * state first), and reverts every tween, ScrollTrigger and inline style it made on cleanup. Skipped under reduced motion.
 */
export function useMotion(scope: RefObject<HTMLElement | null>, setup: (root: HTMLElement) => void | (() => void), deps: DependencyList): void {
    useLayoutEffect(() => {
        const root = scope.current;

        if (!root || prefersReducedMotion()) {
            return;
        }

        let teardown: void | (() => void);
        const context = gsap.context(() => {
            teardown = setup(root);
        }, root);

        return () => {
            teardown?.();
            context.revert();
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, deps);
}

/**
 * Scroll-scrubbed depth: each [data-parallax="n"] element drifts n% of its height while its section passes the screen.
 */
export function parallax(root: HTMLElement): void {
    root.querySelectorAll<HTMLElement>('[data-parallax]').forEach((element) => {
        const amount = Number(element.dataset.parallax) || 10;

        gsap.fromTo(
            element,
            { yPercent: -amount / 2 },
            {
                yPercent: amount / 2,
                ease: 'none',
                scrollTrigger: { trigger: element.parentElement ?? element, start: 'top bottom', end: 'bottom top', scrub: true },
            },
        );
    });
}

