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
    gsap.ticker.lagSmoothing(0);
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
 * Reveals blocks as they scroll into view: the words of a [data-split] title rise one after another, any other
 * [data-reveal] block rises and fades in, a [data-reveal-items] list staggers its children. Only what starts below the
 * screen is hidden first; what the buyer already sees (or scrolled past) stays as it is.
 */
export function revealOnScroll(root: HTMLElement): () => void {
    const fold = window.innerHeight * 0.92;
    const below = (element: Element) => element.getBoundingClientRect().top > fold;
    const targets = Array.from(root.querySelectorAll<HTMLElement>('[data-reveal], [data-reveal-items]')).filter(below);

    const animate = (element: HTMLElement) => {
        if (element.hasAttribute('data-reveal-items')) {
            gsap.to(element.children, { opacity: 1, y: 0, duration: 0.9, stagger: 0.07, ease: EASE, overwrite: true });
        } else if (element.hasAttribute('data-split')) {
            gsap.to(element.querySelectorAll('.split-word > span'), { yPercent: 0, duration: 1, stagger: 0.045, ease: EASE, overwrite: true });
        } else {
            gsap.to(element, { opacity: 1, y: 0, duration: 1, ease: EASE, overwrite: true });
        }
    };

    targets.forEach((element) => {
        if (element.hasAttribute('data-reveal-items')) {
            gsap.set(element.children, { opacity: 0, y: 32 });
        } else if (element.hasAttribute('data-split')) {
            gsap.set(element.querySelectorAll('.split-word > span'), { yPercent: 110 });
        } else {
            gsap.set(element, { opacity: 0, y: 40 });
        }
    });

    const observer = new IntersectionObserver(
        (entries) => {
            entries.forEach((entry) => {
                if (entry.isIntersecting) {
                    observer.unobserve(entry.target);
                    animate(entry.target as HTMLElement);
                }
            });
        },
        { rootMargin: '0px 0px -8% 0px' },
    );
    targets.forEach((element) => observer.observe(element));

    return () => observer.disconnect();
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

/**
 * Hero photos lean a little toward the mouse ([data-drift="depth"]). Additive only: they settle back when the mouse
 * leaves, the window loses focus or the tab is hidden; touch screens never get it.
 */
export function pointerDrift(root: HTMLElement): () => void {
    if (!finePointer()) {
        return () => {};
    }

    const layers = Array.from(root.querySelectorAll<HTMLElement>('[data-drift]')).map((element) => ({
        depth: Number(element.dataset.drift) || 1,
        x: gsap.quickTo(element, 'x', { duration: 1.1, ease: 'power3.out' }),
        y: gsap.quickTo(element, 'y', { duration: 1.1, ease: 'power3.out' }),
    }));

    if (layers.length === 0) {
        return () => {};
    }

    let frame = 0;
    const move = (event: PointerEvent) => {
        if (frame || event.pointerType !== 'mouse') {
            return;
        }

        frame = requestAnimationFrame(() => {
            frame = 0;
            const bounds = root.getBoundingClientRect();
            const dx = (event.clientX - bounds.left) / bounds.width - 0.5;
            const dy = (event.clientY - bounds.top) / bounds.height - 0.5;
            layers.forEach((layer) => {
                layer.x(dx * 14 * layer.depth);
                layer.y(dy * 10 * layer.depth);
            });
        });
    };
    const settle = () => layers.forEach((layer) => {
        layer.x(0);
        layer.y(0);
    });
    const onVisibility = () => document.visibilityState === 'hidden' && settle();

    root.addEventListener('pointermove', move);
    root.addEventListener('pointerleave', settle);
    window.addEventListener('blur', settle);
    document.addEventListener('visibilitychange', onVisibility);

    return () => {
        cancelAnimationFrame(frame);
        root.removeEventListener('pointermove', move);
        root.removeEventListener('pointerleave', settle);
        window.removeEventListener('blur', settle);
        document.removeEventListener('visibilitychange', onVisibility);
    };
}
