/**
 * A page's tabs (an ARIA tablist above its panels, ?tab= in the URL): the
 * pure decisions shared by the Requests page (requests.js) and Manage
 * audiobooks (page-tabs.js). No DOM: `yarn test:js` (tests/js/page-tabs.test.js).
 */

/**
 * The page URL for a tab: ?tab= set, every other parameter (and the hash)
 * kept. The first of `keys` is the page's default, so it (or a key not in
 * `keys`) removes ?tab= instead.
 */
export function tabUrlFor(href, key, keys) {
    const url = new URL(href);
    if (!Array.isArray(keys) || keys.length === 0 || key === keys[0] || !keys.includes(key)) url.searchParams.delete('tab');
    else url.searchParams.set('tab', key);
    return url.toString();
}

/**
 * The tab a key press moves to, as an index into the shown tabs (`count` of
 * them, the focused one at `index`): Left / Right wrap round, Home / End go
 * to the ends. Null for any other key (or no tabs), so the page leaves it be.
 */
export function tabKeyTarget(key, index, count) {
    const n = Math.floor(Number(count) || 0);
    if (n <= 0 || index < 0 || index >= n) return null;
    switch (key) {
        case 'ArrowRight': return (index + 1) % n;
        case 'ArrowLeft': return (index - 1 + n) % n;
        case 'Home': return 0;
        case 'End': return n - 1;
        default: return null;
    }
}
