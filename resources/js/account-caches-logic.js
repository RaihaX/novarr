/**
 * What to clear from this browser's caches for the page that just loaded
 * (offline.js settleAccount). Two kinds of copy, treated differently:
 *  - pages cached as they were opened carry an account's read flags, so they
 *    go whenever someone signs in or out here;
 *  - downloads were chosen by a reader and are expensive to fetch again, so
 *    they go only when that reader signs out, or when another one signs in.
 */

/** Values of <meta name="novarr-signed"> (layouts/app.blade.php). */
export const SIGNED_IN = 'in';     // the first page after signing in
export const SIGNED_OUT = 'out';   // the first page after pressing Sign out
export const SIGNED_NONE = 'none'; // the sign-in page reached any other way (expired, revoked, a bookmark)

/**
 * @param {object} o
 * @param {string|null} o.signed      the page's novarr-signed value, null without one
 * @param {string|null} o.reader      the reader signed in on the page, null for nobody
 * @param {string|null} o.remembered  the reader the downloads belong to, null when not known yet
 * @returns {{pages: boolean, downloads: boolean, remember: string|null}}
 *   `remember` is the reader to keep as the downloads' owner (null: nobody's).
 */
export function accountCachePlan({ signed, reader, remembered }) {
    if (signed === SIGNED_OUT) return { pages: true, downloads: true, remember: null };
    if (reader === null) return { pages: signed !== null, downloads: false, remember: remembered };
    // Nobody remembered (the first load with this rule): the downloads are
    // taken to be this reader's.
    const someoneElse = remembered !== null && remembered !== reader;
    return { pages: signed !== null || someoneElse, downloads: someoneElse, remember: reader };
}
