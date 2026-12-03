/**
 * The Stats page's activity heatmap ([data-heatmap-scroll]): it is a year
 * wide, so on a narrow screen it starts scrolled to the most recent weeks,
 * and a month label cut by the left edge is hidden (.is-clipped) rather than
 * shown as a stray letter. Decisions in ./stats-heatmap-logic.js.
 * Bound per Turbo visit.
 */
import { endScroll, clippedLabels } from './stats-heatmap-logic';

let controller = null;

export function initStatsHeatmap() {
    teardownStatsHeatmap();
    const scrollers = [...document.querySelectorAll('[data-heatmap-scroll]')];
    if (!scrollers.length) return;
    controller = new AbortController();
    const { signal } = controller;

    scrollers.forEach((el) => {
        const months = [...el.querySelectorAll('.hm-month')];
        // The SVG sits at the scroller's left edge, so a label's x is its scroll offset.
        const labels = months.map((t) => ({ x: Number(t.getAttribute('x')) || 0, width: t.getComputedTextLength?.() || 0 }));
        const paint = () => {
            clippedLabels(labels, el.scrollLeft).forEach((hide, i) => months[i].classList.toggle('is-clipped', hide));
        };

        el.scrollLeft = endScroll(el.scrollWidth, el.clientWidth);
        paint();
        el.addEventListener('scroll', paint, { passive: true, signal });
    });
}

export function teardownStatsHeatmap() {
    controller?.abort();
    controller = null;
}
