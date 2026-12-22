/**
 * "Download for offline": one download run between the page and the service
 * worker, and what to say about it afterwards. The wiring (IndexedDB, the
 * worker, the manifest) is in ./offline.js; the worker's half is cacheUrls()
 * in public/sw.js. No DOM here, so it is tested with fakes
 * (tests/js/offline-download.test.js).
 *
 * The protocol, every message carrying the run's `job` id:
 *   page → worker  CACHE_URLS     {job, urls}                 (at most BATCH_SIZE)
 *   worker → page  CACHE_PROGRESS {job, url, stored}          (after each URL)
 *   worker → page  CACHE_COMPLETE {job, stored: [urls], reason}  (end of the batch;
 *                                 reason: null, STOP_SIGNED_OUT or STOP_STORAGE)
 */

/** URLs per message, so one message never pins a worker event for thousands of fetches. */
export const BATCH_SIZE = 25;
/** No word from the worker for this long: it was stopped, and the run is over. */
export const INACTIVITY_MS = 60 * 1000;

export const STOP_SIGNED_OUT = 'signed-out';
export const STOP_STORAGE = 'storage';
export const STOP_INTERRUPTED = 'interrupted';

export function batchesOf(urls, size = BATCH_SIZE) {
    const batches = [];
    for (let i = 0; i < urls.length; i += size) batches.push(urls.slice(i, i + size));
    return batches;
}

let jobCount = 0;

/** Unique across this browser's tabs: the worker answers the tab that asked, but a tab can run several. */
export function newJobId() {
    jobCount += 1;
    return `${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 10)}-${jobCount}`;
}

/**
 * Send `urls` to the worker batch by batch and collect what it stored.
 * Resolves {stored: Set, failed: Set, stopped}: `stopped` is null when every
 * URL was tried, else why it ended early (URLs never tried are in neither
 * set). Rejects only when the first batch could not be sent at all.
 *
 * @param {object} o
 * @param {string[]} o.urls
 * @param {string} [o.job]
 * @param {(message: object) => (void|Promise<void>)} o.send  post to the worker
 * @param {(handler: (data: object) => void) => (() => void)} o.listen  worker messages; returns the unsubscribe
 * @param {(done: number, total: number) => void} [o.onProgress]  of the whole run, not the batch
 * @param {number} [o.timeoutMs]
 */
export function runDownload({ urls, job = newJobId(), send, listen, onProgress, timeoutMs = INACTIVITY_MS }) {
    const all = [...new Set(urls)];
    const batches = batchesOf(all);
    const stored = new Set();
    const failed = new Set();

    return new Promise((resolve, reject) => {
        let index = -1;
        let timer = null;
        let settled = false;
        let unlisten = () => {};

        function settle(stopped, error = null) {
            if (settled) return;
            settled = true;
            clearTimeout(timer);
            unlisten();
            if (error) reject(error);
            else resolve({ stored, failed, stopped });
        }

        // The browser may kill the worker mid-run, and then nothing more arrives.
        function stillAlive() {
            clearTimeout(timer);
            timer = setTimeout(() => settle(STOP_INTERRUPTED), timeoutMs);
        }

        function sendNext() {
            index += 1;
            if (index >= batches.length) {
                settle(null);
                return;
            }
            stillAlive();
            const first = index === 0;
            Promise.resolve()
                .then(() => send({ type: 'CACHE_URLS', job, urls: batches[index] }))
                .catch((err) => (first ? settle(null, err) : settle(STOP_INTERRUPTED)));
        }

        unlisten = listen((data) => {
            if (settled || !data || data.job !== job) return;
            if (data.type === 'CACHE_PROGRESS') {
                (data.stored ? stored : failed).add(data.url);
                stillAlive();
                onProgress?.(stored.size + failed.size, all.length);
            } else if (data.type === 'CACHE_COMPLETE') {
                (data.stored || []).forEach((url) => { stored.add(url); failed.delete(url); });
                if (data.reason) settle(data.reason);
                else sendNext();
            }
        });
        sendNext();
    });
}

/**
 * The chapters on this device after a run: those recorded before, plus this
 * run's stored ones, in reading order. A chapter recorded before that the
 * worker just failed to store is not on the device (it keeps a copy it
 * already has), so its old record was wrong and goes.
 */
export function mergeChapters(existing, asked, { stored, failed }) {
    const byId = new Map();
    (existing || []).forEach((c) => { if (!failed.has(c.url)) byId.set(c.id, c); });
    asked.forEach((c) => { if (stored.has(c.url)) byId.set(c.id, c); });
    return [...byId.values()].sort(
        (a, b) => (a.book - b.book) || (parseFloat(a.chapter) - parseFloat(b.chapter))
    );
}

/**
 * What to tell the reader: {text, type} for the toast. `saved` and `failed`
 * count this run's chapters, `total` every chapter now on the device.
 */
export function downloadNotice({ saved, failed, total, stopped }) {
    if (failed === 0) return { text: `Saved ${saved} chapter(s) for offline (${total} total).`, type: 'success' };
    const count = `Saved ${saved} of ${saved + failed} chapters.`;
    switch (stopped) {
        case STOP_SIGNED_OUT:
            return { text: `${count} You are signed out. Sign in again to get the rest.`, type: 'warning' };
        case STOP_STORAGE:
            return { text: `${count} This device is out of space.`, type: 'danger' };
        case STOP_INTERRUPTED:
            return { text: 'Saving stopped. Try again to get the rest.', type: 'warning' };
        default:
            return { text: `${count} Try again to get the rest.`, type: 'warning' };
    }
}
