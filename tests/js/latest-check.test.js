// "Jump to latest" and the automatic re-check (resources/js/reader/latest-check.js)
// — run with `yarn test:js`.
import { test } from 'node:test';
import assert from 'node:assert/strict';

import {
    createLatestCheck, fetchLatestPosition, CHECK_TIMEOUT_MS, RECHECK_AFTER_HIDDEN_MS,
} from '../../resources/js/reader/latest-check.js';
import { rememberAnswered, markLocalWrite } from '../../resources/js/reader/latest-position.js';

function storage() {
    const m = new Map();
    return {
        getItem: (k) => (m.has(k) ? m.get(k) : null),
        setItem: (k, v) => { m.set(k, String(v)); },
        removeItem: (k) => { m.delete(k); },
    };
}

const P = (over = {}) => ({
    chapter_id: 124, chapter_label: 'Chapter 124', chapter_number: '124',
    progress: 40, downloaded: true, device_id: 'k_kindle01', device_name: 'Kindle',
    at: '2026-12-05T10:00:00+00:00', age_seconds: 7200, url: '/chapters/124', ...over,
});

/** A checker with recording fakes; `answer` is what the server says. */
function harness({ answer = { ok: true, position: P() }, here = { chapterId: 120, progress: 10 }, store = storage() } = {}) {
    const log = [];
    const button = { disabled: false, attrs: {}, setAttribute(k, v) { this.attrs[k] = v; } };
    let resolveFetch;
    const ctl = new AbortController();
    let bar = false;
    const check = createLatestCheck({
        novelId: 7,
        storage: store,
        signal: ctl.signal,
        deviceId: () => 'w_browser1',
        current: () => here,
        hold: () => { log.push('hold'); return () => log.push('release'); },
        goTo: (position, opts) => log.push(['go', position.chapter_id, opts?.notice ?? null]),
        offer: (position) => { bar = true; log.push(['offer', position.chapter_id]); },
        barOpen: () => bar,
        notify: (text, type) => log.push(['notify', text, type]),
        fetchPosition: () => {
            log.push('fetch');
            return answer === 'pending' ? new Promise((r) => { resolveFetch = r; }) : Promise.resolve(answer);
        },
        button,
    });
    return { check, log, button, ctl, resolve: (v) => resolveFetch(v), store, closeBar: () => { bar = false; } };
}

test('manual go: writes held from before asking until after going, the message goes with it', async () => {
    const h = harness();
    assert.equal(await h.check.checkLatestNow({ manual: true }), 'go');
    assert.deepEqual(h.log, [
        'hold',
        'fetch',
        ['go', 124, 'Moved to Chapter 124 · 40%, from Kindle, 2 hours ago.'],
        'release',
    ]);
});

test('manual: the button is disabled while it asks, and a second press is ignored', async () => {
    const h = harness({ answer: 'pending' });
    const first = h.check.checkLatestNow({ manual: true });
    assert.equal(h.button.disabled, true);
    assert.equal(h.button.attrs['aria-busy'], 'true');
    assert.equal(h.check.busy, true);
    assert.equal(await h.check.checkLatestNow({ manual: true }), null);
    h.resolve({ ok: true, position: null });
    assert.equal(await first, 'none');
    assert.equal(h.button.disabled, false);
    assert.equal(h.log.filter((e) => e === 'fetch').length, 1);
    assert.deepEqual(h.log.at(-2), ['notify', 'No saved place for this book yet.', 'info']);
});

test('manual: own / same / unavailable / error only say so', async () => {
    let h = harness({ answer: { ok: true, position: P({ device_id: 'w_browser1' }) } });
    assert.equal(await h.check.checkLatestNow({ manual: true }), 'own');
    assert.deepEqual(h.log.find((e) => e[0] === 'notify'), ['notify', "You're already at the furthest place you've read.", 'info']);

    h = harness({ answer: { ok: true, position: P({ chapter_id: 120, progress: 10, age_seconds: 300 }) } });
    assert.equal(await h.check.checkLatestNow({ manual: true }), 'same');
    assert.deepEqual(h.log.find((e) => e[0] === 'notify'), ['notify', 'Already there. Last read on Kindle, 5 minutes ago.', 'info']);

    h = harness({ answer: { ok: true, position: P({ downloaded: false }) } });
    assert.equal(await h.check.checkLatestNow({ manual: true }), 'unavailable');
    assert.equal(h.log.find((e) => e[0] === 'notify')[2], 'warning');

    h = harness({ answer: { ok: false } });
    assert.equal(await h.check.checkLatestNow({ manual: true }), 'error');
    assert.deepEqual(h.log, ['hold', 'fetch', ['notify', "Couldn't reach the server to check.", 'warning'], 'release']);
});

test('manual: the latest is this browser\'s, the other device is ahead → goTo(other)', async () => {
    const other = P({ chapter_id: 130, chapter_label: 'Chapter 130', progress: 55, age_seconds: 600, ahead: true });
    const h = harness({ answer: { ok: true, position: P({ device_id: 'w_browser1', chapter_id: 120, progress: 10 }), other } });
    assert.equal(await h.check.checkLatestNow({ manual: true }), 'go');
    assert.deepEqual(h.log, ['hold', 'fetch', ['go', 130, 'Moved to Chapter 130 · 55%, from Kindle, 10 minutes ago.'], 'release']);

    // Not ahead: stays.
    const h2 = harness({ answer: { ok: true, position: P({ device_id: 'w_browser1', chapter_id: 120 }), other: { ...other, ahead: false } } });
    assert.equal(await h2.check.checkLatestNow({ manual: true }), 'own');
});

test('manual: an earlier "Stay here" on that position does not stop it', async () => {
    const store = storage();
    rememberAnswered(store, 7, P());
    const h = harness({ store });
    assert.equal(await h.check.checkLatestNow({ manual: true }), 'go');
});

test('automatic re-check: the bar under the usual rules, never during a manual check', async () => {
    let h = harness();
    assert.equal(await h.check.checkLatestNow(), true);
    assert.deepEqual(h.log, ['fetch', ['offer', 124]]);
    // The bar is open: not again.
    assert.equal(await h.check.checkLatestNow(), false);

    // Declined before: no bar (the manual check would still go).
    const store = storage();
    rememberAnswered(store, 7, P());
    h = harness({ store });
    assert.equal(await h.check.checkLatestNow(), false);

    // Same chapter, under 5 points: no bar.
    h = harness({ answer: { ok: true, position: P({ chapter_id: 120, progress: 13 }) } });
    assert.equal(await h.check.checkLatestNow(), false);

    // This browser wrote after it.
    const fresh = storage();
    markLocalWrite(fresh, 7, Date.now() - 60_000);
    h = harness({ store: fresh });
    assert.equal(await h.check.checkLatestNow(), false);

    // A manual check is running: the automatic one does nothing.
    h = harness({ answer: 'pending' });
    const manual = h.check.checkLatestNow({ manual: true });
    assert.equal(await h.check.checkLatestNow(), false);
    h.resolve({ ok: true, position: null });
    await manual;
    assert.equal(h.log.filter((e) => e === 'fetch').length, 1);
});

test('the automatic check runs again after a minute hidden, and on a back-forward restore', async () => {
    const h = harness();
    const listeners = {};
    let now = 1_000_000;
    const doc = {
        visibilityState: 'visible',
        addEventListener: (type, fn) => { listeners[type] = fn; },
    };
    const win = { addEventListener: (type, fn) => { listeners['win:' + type] = fn; } };
    const check = createLatestCheck({
        novelId: 7, storage: storage(), signal: h.ctl.signal, deviceId: () => 'w_browser1',
        current: () => ({ chapterId: 120, progress: 10 }), hold: () => () => {}, goTo: () => {},
        offer: () => h.log.push('offer'), barOpen: () => false, notify: () => {},
        fetchPosition: async () => { h.log.push('fetch'); return { ok: true, position: P() }; },
        now: () => now,
    });
    check.watch(doc, win);
    const flush = () => new Promise((r) => setTimeout(r, 0));

    doc.visibilityState = 'hidden'; listeners.visibilitychange();
    now += RECHECK_AFTER_HIDDEN_MS - 1;
    doc.visibilityState = 'visible'; listeners.visibilitychange();
    await flush();
    assert.deepEqual(h.log, [], 'under a minute: no check');

    doc.visibilityState = 'hidden'; listeners.visibilitychange();
    now += RECHECK_AFTER_HIDDEN_MS;
    doc.visibilityState = 'visible'; listeners.visibilitychange();
    await flush();
    assert.deepEqual(h.log, ['fetch', 'offer']);

    listeners['win:pageshow']({ persisted: false });
    await flush();
    assert.equal(h.log.length, 2);
    listeners['win:pageshow']({ persisted: true });
    await flush();
    assert.deepEqual(h.log, ['fetch', 'offer', 'fetch', 'offer']);
});

test('fetchLatestPosition: the session API, a fresh URL, and failures as {ok: false}', async () => {
    const calls = [];
    const api = async (method, url, body, signal) => {
        calls.push([method, url, signal instanceof AbortSignal]);
        return { ok: true, status: 200, data: { position: { ...P(), url: undefined } } };
    };
    const r = await fetchLatestPosition(api, 7);
    assert.deepEqual(calls, [['GET', '/api/v1/novels/7/position', true]]);
    assert.equal(r.ok, true);
    assert.equal(r.position.url, '/chapters/124');

    assert.deepEqual(await fetchLatestPosition(async () => ({ ok: true, data: { position: null, other: null } }), 7), { ok: true, position: null, other: null });
    const withOther = await fetchLatestPosition(async () => ({ ok: true, data: { position: P(), other: { ...P({ chapter_id: 9 }), url: undefined } } }), 7);
    assert.equal(withOther.other.url, '/chapters/9');
    assert.deepEqual(await fetchLatestPosition(async () => ({ ok: false, status: 500, data: {} }), 7), { ok: false });
    assert.deepEqual(await fetchLatestPosition(async () => { throw new TypeError('network'); }, 7), { ok: false });
    assert.deepEqual(await fetchLatestPosition(api, 7, { online: false }), { ok: false });
});

test('fetchLatestPosition gives up after the timeout', async () => {
    assert.equal(CHECK_TIMEOUT_MS, 8000);
    const hang = (m, u, b, signal) => new Promise((resolve, reject) => {
        signal.addEventListener('abort', () => reject(new DOMException('aborted', 'AbortError')));
    });
    const started = Date.now();
    assert.deepEqual(await fetchLatestPosition(hang, 7, { timeoutMs: 20 }), { ok: false });
    assert.ok(Date.now() - started < 1000);
});
