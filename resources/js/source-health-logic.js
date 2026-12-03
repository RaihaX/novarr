/**
 * Health → Sources on a narrow screen: the pure decisions for
 * ./source-health.js. No DOM: `yarn test:js` (tests/js/source-health.test.js).
 */

/** Below this width (px) the page is the phone layout (_views.scss: max-width 767.98px). */
export const NARROW_BELOW = 768;

export function isNarrow(width) {
    return (Number(width) || 0) < NARROW_BELOW;
}

/**
 * How the page starts at a viewport width: on a phone each source is one
 * line that opens to its details (collapsible) and the healthy ones are
 * folded away (foldOpen false); a wide screen shows every row in full with
 * the healthy group open.
 */
export function layoutFor(width) {
    const narrow = isNarrow(width);
    return { collapsible: narrow, foldOpen: !narrow };
}
