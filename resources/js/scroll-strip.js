/**
 * Sideways-scrolling tab rows ([data-scroll-strip], the site's .nv-tabs):
 * on load the current tab ([aria-current] link, or [aria-selected="true"] in
 * a tablist) is scrolled into view, and the
 * strip carries .has-more-start / .has-more-end while there is more past
 * that edge (the CSS fades that edge). The strip is position: relative, so
 * a link's offsetLeft is its place in the row. Decisions in
 * ./scroll-strip-logic.js.
 * Bound per Turbo visit.
 */
import { edgeFades, revealScroll, CURRENT_TAB } from './scroll-strip-logic';

let controller = null;

export function initScrollStrips() {
    teardownScrollStrips();
    const strips = [...document.querySelectorAll('[data-scroll-strip]')];
    if (!strips.length) return;
    controller = new AbortController();
    const { signal } = controller;

    strips.forEach((strip) => {
        const paint = () => {
            const { start, end } = edgeFades(strip.scrollLeft, strip.scrollWidth, strip.clientWidth);
            strip.classList.toggle('has-more-start', start);
            strip.classList.toggle('has-more-end', end);
        };

        const current = strip.querySelector(CURRENT_TAB);
        if (current) {
            strip.scrollLeft = revealScroll(current.offsetLeft, current.offsetWidth, strip.scrollLeft, strip.clientWidth, strip.scrollWidth);
        }
        paint();
        strip.addEventListener('scroll', paint, { passive: true, signal });
        window.addEventListener('resize', paint, { passive: true, signal });
    });
}

export function teardownScrollStrips() {
    controller?.abort();
    controller = null;
}
