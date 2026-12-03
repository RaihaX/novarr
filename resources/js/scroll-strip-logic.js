/**
 * A row of tabs that scrolls sideways on a narrow screen (the site's
 * .nv-tabs): the pure decisions for ./scroll-strip.js. No DOM: `yarn test:js`
 * (tests/js/scroll-strip.test.js).
 */

/**
 * The current tab, scrolled into view: a link marked as the page (Downloads,
 * Readers) or a tablist's selected tab (Requests, Audiobook inbox).
 */
export const CURRENT_TAB = '[aria-current], [role="tab"][aria-selected="true"]';

// Sub-pixel scroll positions (zoom, high-density screens) must not leave a
// fade showing at an edge that is in fact reached.
const SLACK = 2;

/**
 * Which edges have more to scroll to: { start, end }, each true while
 * content is hidden past that edge. A strip that fits shows neither.
 */
export function edgeFades(scrollLeft, scrollWidth, clientWidth) {
    const left = Math.max(0, Number(scrollLeft) || 0);
    const hidden = (Number(scrollWidth) || 0) - (Number(clientWidth) || 0);
    if (hidden <= SLACK) return { start: false, end: false };

    return { start: left > SLACK, end: left < hidden - SLACK };
}

/**
 * The scrollLeft that shows an item (its left edge and width, in the
 * strip's scroll coordinates) whole, with `margin` to spare so the edge
 * fade does not cover it. The current position when it is already in view;
 * never below 0 or past the end.
 */
export function revealScroll(itemLeft, itemWidth, scrollLeft, clientWidth, scrollWidth, margin = 24) {
    const left = Number(itemLeft) || 0;
    const right = left + (Number(itemWidth) || 0);
    const view = Number(clientWidth) || 0;
    const current = Number(scrollLeft) || 0;
    const max = Math.max(0, (Number(scrollWidth) || 0) - view);

    let target = current;
    if (left - margin < current) target = left - margin;
    else if (right + margin > current + view) target = right + margin - view;

    return Math.min(max, Math.max(0, Math.round(target)));
}
