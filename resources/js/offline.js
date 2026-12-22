/**
 * Offline library + read-state sync queue (PWA pass 2).
 *
 * Two responsibilities:
 *  1. Download a novel for offline reading — fetch its chapter manifest and
 *     ask the service worker to pre-cache every chapter page + cover. A record
 *     of what's downloaded lives in IndexedDB so the offline library can render
 *     with no connection.
 *  2. Queue read-state writes (mark read / mark-to-here) and highlights made
 *     while offline, or while the server is failing, and replay them later.
 *     iOS Safari has no Background Sync, so the flush is driven from the page:
 *     on `online`, each page visit, the page shown again, and after a write
 *     that got through (offline-queue-logic.js).
 */

import { deviceHeaders } from './device.js';
import { runDownload, mergeChapters, downloadNotice } from './offline-download-logic.js';
import { accountCachePlan } from './account-caches-logic.js';
import {
    shouldFlush, createReplayRun, refusalMessage, QUEUED_OFFLINE, QUEUED_SIGNED_OUT, QUEUED_SERVER,
} from './offline-queue-logic.js';
import { pageReaderId } from './reader-storage.js';

const DB_NAME = 'novarr-offline';
const DB_VERSION = 1;

function openDb() {
    return new Promise((resolve, reject) => {
        const req = indexedDB.open(DB_NAME, DB_VERSION);
        req.onupgradeneeded = () => {
            const db = req.result;
            if (!db.objectStoreNames.contains('novels')) {
                db.createObjectStore('novels', { keyPath: 'id' });
            }
            if (!db.objectStoreNames.contains('queue')) {
                db.createObjectStore('queue', { keyPath: 'id', autoIncrement: true });
            }
        };
        req.onsuccess = () => resolve(req.result);
        req.onerror = () => reject(req.error);
    });
}

function idbReq(store, mode, fn) {
    return openDb().then((db) => new Promise((resolve, reject) => {
        const os = db.transaction(store, mode).objectStore(store);
        const r = fn(os);
        r.onsuccess = () => resolve(r.result);
        r.onerror = () => reject(r.error);
    }));
}

const idbPut = (store, value) => idbReq(store, 'readwrite', (os) => os.put(value));
const idbAdd = (store, value) => idbReq(store, 'readwrite', (os) => os.add(value));
const idbGet = (store, key) => idbReq(store, 'readonly', (os) => os.get(key));
const idbGetAll = (store) => idbReq(store, 'readonly', (os) => os.getAll());
const idbDelete = (store, key) => idbReq(store, 'readwrite', (os) => os.delete(key));

// ---- Service worker messaging ----

async function activeWorker() {
    if (!('serviceWorker' in navigator)) return null;
    const reg = await navigator.serviceWorker.ready;
    return reg.active;
}

/** Post a message to the worker. Throws when there is none (plain http, blocked). */
async function postToWorker(message) {
    const sw = await activeWorker();
    if (!sw) throw new Error('Offline storage is unavailable here.');
    sw.postMessage(message);
}

function listenToWorker(handler) {
    if (!('serviceWorker' in navigator)) return () => {};
    const onMessage = (e) => handler(e.data);
    navigator.serviceWorker.addEventListener('message', onMessage);
    return () => navigator.serviceWorker.removeEventListener('message', onMessage);
}

// ---- Public: downloads / library ----

/**
 * Download some or all of a novel's chapters for offline reading.
 * `opts` selects the range:
 *   { scope: 'all' }                       every downloaded chapter
 *   { scope: 'unread' }                    only unread chapters
 *   { scope: 'unread-next', limit: 100 }   the next N unread (reading order)
 *   { scope: 'range', from, to }           a chapter-number range
 * Downloads merge into any existing offline copy (union by chapter id).
 * Resolves with the manifest plus savedCount, failedCount, cachedCount (all
 * chapters now on the device), stopped (why it ended early, or null) and
 * notice ({text, type}: what to tell the reader).
 */
export async function downloadNovel(id, opts = {}, onProgress) {
    // Started before the first await, while the click's user activation is
    // still live (Firefox asks the reader). Not awaited: a pending prompt
    // must not hold up the download.
    requestPersistence().catch(() => {});

    const params = new URLSearchParams();
    if (opts.scope === 'unread' || opts.scope === 'unread-next') params.set('unread', '1');
    if (opts.scope === 'unread-next') params.set('limit', String(opts.limit || 100));
    if (opts.scope === 'range') {
        if (opts.from !== undefined && opts.from !== null && opts.from !== '') params.set('from', String(opts.from));
        if (opts.to !== undefined && opts.to !== null && opts.to !== '') params.set('to', String(opts.to));
    }
    const qs = params.toString();

    const res = await fetch(`/novels/${id}/offline-manifest${qs ? `?${qs}` : ''}`, { headers: { Accept: 'application/json' } });
    if (!res.ok) throw new Error('Could not load the chapter list.');
    const manifest = await res.json();

    if (!manifest.chapters.length) throw new Error('No matching chapters to download.');

    const urls = manifest.chapters.map((c) => c.url);
    urls.unshift(manifest.url);                 // the novel page itself
    if (manifest.cover) urls.push(manifest.cover);

    const { stored, failed, stopped } = await runDownload({
        urls, send: postToWorker, listen: listenToWorker, onProgress,
    });

    // Only what the worker says it stored is recorded as downloaded, merged
    // with the chapters already downloaded before.
    const existing = await idbGet('novels', id);
    const merged = mergeChapters(existing?.chapters, manifest.chapters, { stored, failed });
    if (merged.length) {
        await idbPut('novels', {
            id: manifest.id,
            name: manifest.name,
            author: manifest.author,
            cover: manifest.cover,
            url: manifest.url,
            chapters: merged,
            chapterCount: merged.length,
            downloadedAt: Date.now(),
        });
    } else if (existing) {
        await idbDelete('novels', id);
    }

    const savedCount = manifest.chapters.filter((c) => stored.has(c.url)).length;
    const failedCount = manifest.chapters.length - savedCount;
    return {
        ...manifest,
        savedCount,
        failedCount,
        stopped,
        cachedCount: merged.length,
        notice: downloadNotice({ saved: savedCount, failed: failedCount, total: merged.length, stopped }),
    };
}

export async function removeNovel(id) {
    const rec = await idbGet('novels', id);
    if (rec) {
        const urls = [rec.url, ...(rec.chapters || []).map((c) => c.url)];
        if (rec.cover) urls.push(rec.cover);
        const sw = await activeWorker();
        sw?.postMessage({ type: 'REMOVE_URLS', urls });
    }
    await idbDelete('novels', id);
}

// ---- Public: storage persistence / quota ----

/** localStorage key holding the outcome of our persist() request. */
export const PERSIST_KEY = 'novarr:storage-persist';

function rememberPersist(result) {
    try {
        localStorage.setItem(PERSIST_KEY, result);
    } catch (e) {
        // Private mode / blocked storage: the Downloads page re-checks live.
    }
    return result;
}

function rememberedPersist() {
    try {
        return localStorage.getItem(PERSIST_KEY);
    } catch (e) {
        return null;
    }
}

/**
 * Ask the browser to exempt this origin's storage from eviction, so
 * downloads survive storage pressure. Asked once (the first download);
 * resolves to 'granted' | 'denied' | 'unsupported' and remembers it.
 */
export async function requestPersistence() {
    const storage = typeof navigator !== 'undefined' ? navigator.storage : undefined;
    if (!storage?.persist) return rememberPersist('unsupported');
    if (storage.persisted && await storage.persisted()) return rememberPersist('granted');
    const asked = rememberedPersist();
    if (asked === 'denied' || asked === 'granted') return asked;
    return rememberPersist((await storage.persist()) ? 'granted' : 'denied');
}

/**
 * Storage used/quota and persistence state for the Downloads page.
 * `persistence` is 'granted' | 'denied' | 'unsupported' | 'unknown' (not
 * asked yet); usage/quota are bytes, or null when estimate() is missing.
 */
export async function storageStatus() {
    const storage = typeof navigator !== 'undefined' ? navigator.storage : undefined;
    let usage = null;
    let quota = null;
    if (storage?.estimate) {
        try {
            ({ usage = null, quota = null } = await storage.estimate());
        } catch (e) {
            // Leave unknown.
        }
    }

    let persistence;
    if (!storage?.persist || !storage?.persisted) {
        persistence = 'unsupported';
    } else {
        let granted = false;
        try {
            granted = await storage.persisted();
        } catch (e) {
            granted = false;
        }
        // A grant can be withdrawn (site data cleared): the live answer wins.
        persistence = granted ? 'granted' : (rememberedPersist() === 'denied' ? 'denied' : 'unknown');
    }
    return { usage, quota, persistence };
}

// Each waits for settleAccount(): a page's inline script may ask before
// `turbo:load`, and must not be shown another reader's downloads.
export const getLibrary = () => settleAccount().then(() => idbGetAll('novels'));
export const getNovel = (id) => settleAccount().then(() => idbGet('novels', id));
export const isDownloaded = (id) => getNovel(id).then((r) => !!r);

// ---- Accounts: whose queue, and clearing on sign-in / sign-out ----

/**
 * The reader this page belongs to, from <meta name="novarr-reader">
 * (layouts/app.blade.php): { id: '5', owner: bool }. 'guest' on a page
 * nobody is signed in to (the login page), null outside a browser page
 * (no document: tests, workers) — then the queue is not filtered.
 */
export function currentReader() {
    if (typeof document === 'undefined' || typeof document.querySelector !== 'function') return null;
    const meta = document.querySelector('meta[name="novarr-reader"]');
    if (!meta) return 'guest';
    const id = meta.getAttribute('content');
    if (!id) return 'guest';
    return { id: String(id), owner: meta.getAttribute('data-owner') === '1' };
}

/**
 * Does a queued write belong to `reader`? Entries are tagged with the
 * reader that made them; untagged ones were queued before accounts existed,
 * when every write was the owner's. Nobody signed in: nothing is anyone's.
 */
export function belongsTo(item, reader) {
    if (reader === null) return true;
    if (reader === 'guest') return false;
    if (item.reader === undefined || item.reader === null) return reader.owner;
    return String(item.reader) === reader.id;
}

const readerTag = () => {
    const reader = currentReader();
    return reader && reader !== 'guest' ? reader.id : null;
};

/**
 * Empty the service worker's page caches, which hold HTML with an account's
 * read flags, and with `downloads` the offline downloads and their list too
 * (accountCachePlan says when). Queued writes stay: each is tagged with its
 * reader and replays only for them. Device cookies stay. Resolves to whether
 * everything asked for was cleared.
 *
 * The page cache also held the app shell (Home, Downloads, "You're offline"),
 * which the worker otherwise stores only when it is installed: ask for it
 * again, or an offline launch would have nothing to show.
 */
export async function clearAccountCaches({ downloads = true } = {}) {
    let cleared = true;
    try {
        if (typeof caches !== 'undefined') {
            const names = await caches.keys();
            await Promise.all(names
                .filter((n) => /^novarr-v\d+-pages$/.test(n) || (downloads && /^novarr-(v\d+-)?offline$/.test(n)))
                .map((n) => caches.delete(n)));
        }
    } catch (e) {
        // Cache Storage unavailable: nothing cached to clear.
        cleared = false;
    }
    if (downloads) {
        try {
            await idbReq('novels', 'readwrite', (os) => os.clear());
        } catch (e) {
            // No IndexedDB: no download records.
            cleared = false;
        }
    }
    // Not awaited: the worker may still be installing (the first visit), and
    // the queue replay waits for this function.
    postToWorker({ type: 'PRECACHE_SHELL' }).catch(() => {});
    return cleared;
}

/** localStorage key: the id of the reader this browser's downloads belong to. */
export const DOWNLOADS_READER_KEY = 'novarr_downloads_reader';

function downloadsReader() {
    try {
        return localStorage.getItem(DOWNLOADS_READER_KEY);
    } catch (e) {
        return null;
    }
}

function rememberDownloadsReader(id) {
    try {
        if (id === null) localStorage.removeItem(DOWNLOADS_READER_KEY);
        else localStorage.setItem(DOWNLOADS_READER_KEY, id);
    } catch (e) {
        // Blocked storage: the downloads' reader stays unknown.
    }
}

let settling = Promise.resolve();

/**
 * Clear what the reader on this page must not see (accountCachePlan), then
 * remember whose downloads are left. `signed` is the page's novarr-signed
 * value; without it only the reader is compared. One at a time. A clear that
 * failed leaves the old reader remembered, so the next page tries again.
 */
export function settleAccount(signed = null) {
    const reader = pageReaderId();
    settling = settling.then(async () => {
        const plan = accountCachePlan({ signed, reader, remembered: downloadsReader() });
        const done = !plan.pages || await clearAccountCaches({ downloads: plan.downloads });
        if (done || !plan.downloads) rememberDownloadsReader(plan.remember);
    }).catch(() => {});
    return settling;
}

/** The page's novarr-signed value (layouts/app.blade.php), null without one. */
const signedMark = () => globalThis.document?.querySelector?.('meta[name="novarr-signed"]')?.getAttribute('content') ?? null;

// ---- Public: read-state sync queue ----

/** Queued writes older than this are dropped instead of replayed. */
export const QUEUE_TTL_MS = 30 * 24 * 60 * 60 * 1000;

/** Fired on `window` whenever the queue size may have changed: detail = { size }. */
export const QUEUE_EVENT = 'novarr:offline-queue';

const idbCount = (store) => idbReq(store, 'readonly', (os) => os.count());

/** Number of this reader's read-state writes waiting to be replayed. */
export async function offlineQueueSize() {
    try {
        const reader = currentReader();
        if (reader === null) return await idbCount('queue');
        return (await idbGetAll('queue')).filter((item) => belongsTo(item, reader)).length;
    } catch (e) {
        return 0;
    }
}

async function emitQueueSize() {
    if (typeof window === 'undefined' || typeof window.dispatchEvent !== 'function') return;
    const size = await offlineQueueSize();
    window.dispatchEvent(new CustomEvent(QUEUE_EVENT, { detail: { size } }));
}

const pathOf = (url) => {
    try {
        return new URL(url, 'http://localhost').pathname;
    } catch (e) {
        return String(url);
    }
};

const PROGRESS_PATH = /^\/chapters\/(\d+)\/progress$/;
/** The web reader's single "Mark read" / "Mark unread" (set, not toggle). */
const SET_READ_PATH = /^\/chapters\/(\d+)\/read$/;
const CHAPTER_PATH = /^\/chapters\/(\d+)\//;
const BULK_READ_PATH = '/chapters/bulk-read';
/** Read-state endpoints whose replayed writes carry their `age`. */
const READ_STATE_PATH = /^\/chapters\/(\d+\/(progress|toggle-read|read-through|read)|bulk-read)$/;

/** A scroll-position save: only `progress`, no read mark. */
function isProgressWrite(url, body) {
    return PROGRESS_PATH.test(pathOf(url))
        && body != null && body.progress !== undefined && !body.read;
}

/** An idempotent "mark read" (progress, set-read or bulk-read with read:true). */
function isReadMark(url, body) {
    const path = pathOf(url);
    return body?.read === true && (PROGRESS_PATH.test(path) || SET_READ_PATH.test(path) || path === BULK_READ_PATH);
}

/** Chapter ids a queued write touches (from the path, or bulk-read ids). */
function chaptersOf(item) {
    const path = pathOf(item.url);
    if (path === BULK_READ_PATH) return (item.body?.ids || []).map(String);
    const m = path.match(CHAPTER_PATH);
    return m ? [m[1]] : [];
}

const sameRequest = (item, url, method, body) => pathOf(item.url) === pathOf(url)
    && item.method === method
    && JSON.stringify(item.body ?? null) === JSON.stringify(body ?? null);

let enqueueChain = Promise.resolve();

/**
 * Park a write. A newer scroll position for the same chapter replaces the
 * queued one (removed, then appended, so it still replays after anything
 * queued in between); a read mark identical to one already queued, with
 * nothing touching that chapter queued after it, is not added twice.
 * Everything else keeps plain queue order. Serialised so two quick saves
 * can't both miss each other. `reason` (why it was not delivered) is passed
 * on to the caller, for the message (queuedMessage).
 */
function enqueue(url, method, body, reason) {
    const reader = currentReader();
    const tag = readerTag();
    const run = enqueueChain.then(async () => {
        // Only this reader's entries are merged with (another account's
        // queued writes on this browser are theirs to replay).
        const items = (await idbGetAll('queue')).filter((item) => belongsTo(item, reader));
        if (isProgressWrite(url, body)) {
            for (const item of items) {
                if (item.method === method && pathOf(item.url) === pathOf(url) && isProgressWrite(item.url, item.body)) {
                    await idbDelete('queue', item.id);
                }
            }
        } else if (isReadMark(url, body)) {
            const target = { url, body };
            const idx = items.findIndex((item) => sameRequest(item, url, method, body));
            if (idx !== -1) {
                const touched = new Set(chaptersOf(target));
                const changedSince = items.slice(idx + 1).some((item) => !isProgressWrite(item.url, item.body)
                    && chaptersOf(item).some((c) => touched.has(c)));
                if (!changedSince) return;
            }
        }
        const entry = { url, method, body, ts: Date.now() };
        if (tag !== null) entry.reader = tag;
        await idbAdd('queue', entry);
    });
    enqueueChain = run.catch(() => {});
    return run.then(() => {
        emitQueueSize();
        return { success: true, queued: true, reason };
    });
}

/**
 * The body to replay. Read-state writes (progress, read, toggle-read,
 * read-through, bulk-read) carry `age`: whole milliseconds since they were queued. The
 * server dates the write now - age, so its order against other writes holds
 * whatever this device's clock says (a relative age needs no clock sync).
 */
export function replayBody(item, now = Date.now()) {
    if (READ_STATE_PATH.test(pathOf(item.url)) && item.ts) {
        return { ...(item.body || {}), age: Math.max(0, Math.round(now - item.ts)) };
    }
    return item.body;
}

/**
 * Fetch a read-state write (or a highlight), queuing it for later replay if
 * it can't be delivered now: offline, signed out, or a passing server failure
 * (isRetryableStatus). Resolves with the server JSON, or `{ success: true,
 * queued: true, reason }` when it was parked in the offline queue. Any other
 * HTTP error rejects — replaying it later would not help — with the server's
 * message and the `status` on the error.
 */
export async function queuedFetch(url, { method = 'POST', body = null } = {}) {
    if (!navigator.onLine) {
        return enqueue(url, method, body, QUEUED_OFFLINE);
    }
    // This browser's device rides on every write (the server's "latest
    // position"); a replay below sends it again from the same browser.
    const headers = { Accept: 'application/json', ...deviceHeaders() };
    if (body) headers['Content-Type'] = 'application/json';
    let res;
    try {
        res = await fetch(url, {
            method,
            headers,
            body: body ? JSON.stringify(body) : undefined,
        });
    } catch (err) {
        // fetch() only rejects on a network failure (incl. "online" lie-fi).
        return enqueue(url, method, body, QUEUED_OFFLINE);
    }
    // Signed out meanwhile (sign-in on): keep the write for when this
    // reader signs in again rather than lose it.
    if (res.status === 401) return enqueue(url, method, body, QUEUED_SIGNED_OUT);
    if (isRetryableStatus(res.status)) return enqueue(url, method, body, QUEUED_SERVER);
    if (!res.ok) {
        let data = null;
        try {
            data = await res.json();
        } catch (e) {
            // Not JSON: the status will do.
        }
        throw Object.assign(new Error(refusalMessage(res.status, data)), { status: res.status });
    }
    // The server is taking writes: send what is still waiting, too.
    autoFlush('write');
    return res.json();
}

/**
 * Should a write that got this HTTP status be (re)tried later?
 * 5xx (server trouble), 408 (timeout) and 429 (rate limited) are transient;
 * any other 4xx will never succeed (deleted chapter, validation error…).
 */
export function isRetryableStatus(status) {
    return status >= 500 || status === 408 || status === 429;
}

/** When the last replay stalled on passing failures; null when it did not. */
let stalledAt = null;

async function replayQueue() {
    if (!navigator.onLine) return 0;
    // Only the signed-in reader's writes: another account's stay queued
    // for when they sign in on this browser again.
    const reader = currentReader();
    const items = (await idbGetAll('queue')).filter((item) => belongsTo(item, reader));
    const now = Date.now();
    let flushed = 0;
    const run = createReplayRun();
    for (const item of items) {
        if (!item.ts || now - item.ts > QUEUE_TTL_MS) {
            console.warn('[offline] dropping expired queued request', item.method, item.url);
            await idbDelete('queue', item.id);
            continue;
        }
        let res;
        try {
            const headers = { Accept: 'application/json', ...deviceHeaders() };
            const body = replayBody(item);
            if (body) headers['Content-Type'] = 'application/json';
            res = await fetch(item.url, {
                method: item.method,
                headers,
                body: body ? JSON.stringify(body) : undefined,
            });
        } catch (err) {
            run.next('network');
            break; // network gone again — keep the rest for the next flush
        }
        if (res.ok) {
            await idbDelete('queue', item.id);
            flushed += 1;
            run.next('done');
        } else if (res.status === 401) {
            break; // signed out: keep this and the rest until they sign in again
        } else if (isRetryableStatus(res.status)) {
            // Kept for a later flush. The ones behind it still get their
            // turn (the server orders marks and positions by their `age`),
            // unless the server is failing altogether.
            if (!run.next('retry')) break;
        } else {
            console.warn(`[offline] dropping queued request rejected with HTTP ${res.status}`, item.method, item.url);
            await idbDelete('queue', item.id);
            run.next('done');
        }
    }
    stalledAt = run.stalled() ? Date.now() : null;
    return flushed;
}

let inFlight = null;

/**
 * Replay this reader's queued writes in order. A network failure, two server
 * failures in a row and 401 (signed out) stop the replay (kept for later); a
 * single server failure is stepped over and kept; other 4xx responses and
 * entries older than 30 days are dropped. Concurrent calls share one in-flight replay, and when the Web
 * Locks API exists only one tab replays at a time, so nothing is sent twice.
 */
export function flushQueue() {
    if (inFlight) return inFlight;
    const run = (typeof navigator !== 'undefined' && navigator.locks?.request)
        ? navigator.locks.request('novarr-offline-flush', () => replayQueue())
        : replayQueue();
    inFlight = Promise.resolve(run)
        .then((flushed) => {
            if (flushed > 0 && window.Novarr?.showToast) {
                window.Novarr.showToast(`Synced ${flushed} reading update${flushed > 1 ? 's' : ''}.`, 'success');
            }
            return flushed;
        })
        .catch(() => 0)
        .finally(() => {
            inFlight = null;
            emitQueueSize();
        });
    return inFlight;
}

/**
 * Replay the queue if shouldFlush() says this is a moment for it (`trigger`
 * as there). flushQueue() itself is the explicit way and never waits.
 */
export async function autoFlush(trigger) {
    const size = await offlineQueueSize();
    const go = shouldFlush({ trigger, running: inFlight !== null, size, stalledAt, now: Date.now() });
    return go ? flushQueue() : 0;
}

let initialised = false;

/** Wire up automatic queue flushing. Safe to call once per page load. */
export function initOffline() {
    if (initialised || !('indexedDB' in window)) return;
    initialised = true;
    // Expose the pending count for page glue (e.g. the Library page); also
    // broadcast as the `novarr:offline-queue` window event.
    window.Novarr = window.Novarr || {};
    window.Novarr.offlineQueueSize = offlineQueueSize;
    window.Novarr.storageStatus = storageStatus;
    // Just signed in or out, or someone else here now (layouts/app.blade.php):
    // drop the previous account's copies before anything replays or caches anew.
    const visited = () => settleAccount(signedMark()).then(() => autoFlush('load'));
    visited();
    window.addEventListener('online', () => autoFlush('online'));
    // The same for a page reached by a Turbo visit (no full load).
    document.addEventListener?.('turbo:load', visited);
    // The server may have come back while the device stayed online: no event
    // says so, but the reader returning to the page is a good time to try.
    document.addEventListener?.('visibilitychange', () => {
        if (document.visibilityState === 'visible') autoFlush('visible');
    });
}
