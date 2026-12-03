/**
 * The offline fallback page (/offline): is the server reachable after all?
 * The pure decisions behind offline-page.js. No DOM: `yarn test:js`
 * (tests/js/offline-page.test.js).
 */

/** How long the reachability check may take before it counts as offline. */
export const PROBE_TIMEOUT_MS = 3000;

/**
 * Ask the server once, with a short timeout. Any HTTP answer (even an error
 * or a sign-in redirect) means the server is there; only a network failure
 * or the timeout means it is not. `fetchFn` is window.fetch in the page.
 *
 * The request asks for JSON and is not a navigation, so the service worker
 * (public/sw.js) passes it straight to the network instead of answering
 * from its cache, and `no-store` keeps the HTTP cache out of it too.
 */
export async function probeServer(fetchFn, url, timeoutMs = PROBE_TIMEOUT_MS) {
    if (typeof fetchFn !== 'function' || !url) return false;
    const controller = typeof AbortController === 'function' ? new AbortController() : null;
    let timer;
    // Resolves empty on time-out even if the fetch ignores the abort.
    const timeout = new Promise((resolve) => {
        timer = setTimeout(() => { controller?.abort(); resolve(null); }, timeoutMs);
    });
    try {
        const res = await Promise.race([
            fetchFn(url, {
                cache: 'no-store',
                credentials: 'same-origin',
                redirect: 'manual',
                headers: { Accept: 'application/json' },
                signal: controller?.signal,
            }),
            timeout,
        ]);
        return !!res;
    } catch (e) {
        return false;
    } finally {
        clearTimeout(timer);
    }
}

/**
 * Which message the page shows: 'online' only when the browser says it is
 * online AND the server answered; anything else keeps the offline text.
 */
export function offlinePageMode(navigatorOnLine, reachable) {
    return navigatorOnLine !== false && reachable === true ? 'online' : 'offline';
}
