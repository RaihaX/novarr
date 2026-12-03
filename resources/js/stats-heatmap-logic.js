/**
 * The Stats page's activity heatmap (stats/index): the pure decisions for
 * ./stats-heatmap.js. No DOM: `yarn test:js` (tests/js/stats-heatmap.test.js).
 */

/** Where the heatmap starts: scrolled to the end, so the most recent weeks show on a phone. */
export function endScroll(scrollWidth, clientWidth) {
    return Math.max(0, Math.round((Number(scrollWidth) || 0) - (Number(clientWidth) || 0)));
}

/**
 * Which month labels ({ x, width } in the heatmap's scroll coordinates) to
 * hide at this scroll position: those cut by the left edge, which would
 * show as a stray letter or two ("r" of "Mar"). Labels wholly in or out of
 * view are kept. Returns one boolean a label, true = hide.
 */
export function clippedLabels(labels, scrollLeft) {
    const edge = Math.max(0, Number(scrollLeft) || 0);

    return (labels || []).map(({ x, width }) => {
        const left = Number(x) || 0;
        return left < edge && left + (Number(width) || 0) > edge;
    });
}
