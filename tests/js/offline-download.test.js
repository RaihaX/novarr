// One "Download for offline" run (resources/js/offline-download-logic.js) — `yarn test:js`.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
    BATCH_SIZE, INACTIVITY_MS, batchesOf, newJobId, runDownload, mergeChapters, downloadNotice,
} from '../../resources/js/offline-download-logic.js';

const settled = () => new Promise((r) => setTimeout(r, 5));
const urlsOf = (n) => Array.from({ length: n }, (_, i) => `/chapters/${i + 1}`);

/**
 * A message channel to a fake worker. `answer(url)` is true / false (stored
 * or not), or a reason the batch stops with at that URL; null = the worker
 * dies there and nothing more arrives.
 */
function channel(answer = () => true) {
    const handlers = new Set();
    const sent = [];
    const emit = (data) => [...handlers].forEach((h) => h(data));
    return {
        sent, emit, handlers,
        listen: (h) => { handlers.add(h); return () => handlers.delete(h); },
        send: (message) => {
            sent.push(message);
            const { job, urls } = message;
            const stored = [];
            let reason = null;
            for (const url of urls) {
                const a = answer(url);
                if (a === null) return;
                if (a === true) stored.push(url);
                emit({ type: 'CACHE_PROGRESS', job, url, stored: a === true });
                if (typeof a === 'string') { reason = a; break; }
            }
            emit({ type: 'CACHE_COMPLETE', job, stored, reason });
        },
    };
}

test('batches hold at most 25 URLs, and progress counts the whole run', async () => {
    assert.equal(BATCH_SIZE, 25);
    assert.equal(INACTIVITY_MS, 60000);
    assert.deepEqual(batchesOf([]), []);
    const c = channel();
    const progress = [];
    const r = await runDownload({ urls: urlsOf(60), ...c, onProgress: (done, total) => progress.push([done, total]) });
    assert.deepEqual(c.sent.map((m) => m.urls.length), [25, 25, 10]);
    assert.equal(new Set(c.sent.map((m) => m.job)).size, 1);
    assert.deepEqual(progress[0], [1, 60]);
    assert.deepEqual(progress.at(-1), [60, 60]);
    assert.equal(r.stored.size, 60);
    assert.equal(r.stopped, null);
    assert.equal(c.handlers.size, 0, 'stops listening');
});

test('the next batch waits for the previous one', async () => {
    const c = channel();
    const sent = [];
    const run = runDownload({ urls: urlsOf(30), job: 'a', listen: c.listen, send: (m) => { sent.push(m); } });
    await settled();
    assert.equal(sent.length, 1);
    c.emit({ type: 'CACHE_COMPLETE', job: 'a', stored: sent[0].urls, reason: null });
    await settled();
    assert.equal(sent.length, 2);
    c.emit({ type: 'CACHE_COMPLETE', job: 'a', stored: sent[1].urls, reason: null });
    assert.equal((await run).stored.size, 30);
});

test('a failed URL is reported and the run goes on', async () => {
    const r = await runDownload({ urls: urlsOf(30), ...channel((u) => u !== '/chapters/3') });
    assert.deepEqual([...r.failed], ['/chapters/3']);
    assert.equal(r.stored.size, 29);
    assert.equal(r.stopped, null);
});

test('a stop reason ends the run: no further batch is sent', async () => {
    for (const reason of ['signed-out', 'storage']) {
        const c = channel((u) => (u === '/chapters/5' ? reason : true));
        const r = await runDownload({ urls: urlsOf(60), ...c });
        assert.equal(r.stopped, reason);
        assert.equal(r.stored.size, 4);
        assert.equal(c.sent.length, 1);
    }
});

test('two runs at once do not settle each other', async () => {
    const c = channel();
    const quiet = { listen: c.listen, send: () => {} };
    let aDone = false;
    const a = runDownload({ urls: ['/chapters/1'], job: 'a', ...quiet }).then((r) => { aDone = true; return r; });
    const b = runDownload({ urls: ['/chapters/2'], job: 'b', ...quiet });
    c.emit({ type: 'CACHE_PROGRESS', job: 'b', url: '/chapters/2', stored: true });
    c.emit({ type: 'CACHE_COMPLETE', job: 'b', stored: ['/chapters/2'], reason: null });
    assert.deepEqual([...(await b).stored], ['/chapters/2']);
    await settled();
    assert.equal(aDone, false);
    c.emit({ type: 'CACHE_COMPLETE', job: 'a', stored: [], reason: null });
    assert.equal((await a).stored.size, 0);
    assert.notEqual(newJobId(), newJobId());
});

test('a silent worker: the run settles as interrupted with what was confirmed', async () => {
    const c = channel((u) => (u === '/chapters/4' ? null : true));
    const r = await runDownload({ urls: urlsOf(60), ...c, timeoutMs: 20 });
    assert.equal(r.stopped, 'interrupted');
    assert.deepEqual([...r.stored], ['/chapters/1', '/chapters/2', '/chapters/3']);
    assert.equal(c.handlers.size, 0);
});

test('every progress message restarts the wait', async (t) => {
    t.mock.timers.enable({ apis: ['setTimeout'] });
    const c = channel();
    let result = null;
    const run = runDownload({ urls: urlsOf(3), job: 'a', listen: c.listen, send: () => {} }).then((r) => { result = r; });
    for (const url of ['/chapters/1', '/chapters/2']) {
        t.mock.timers.tick(INACTIVITY_MS - 1);
        c.emit({ type: 'CACHE_PROGRESS', job: 'a', url, stored: true });
    }
    t.mock.timers.tick(INACTIVITY_MS - 1);
    await Promise.resolve();
    assert.equal(result, null);
    t.mock.timers.tick(1);
    await run;
    assert.equal(result.stopped, 'interrupted');
    assert.equal(result.stored.size, 2);
});

test('no worker: the first send fails the run; a later one only ends it', async () => {
    const c = channel();
    await assert.rejects(runDownload({ urls: urlsOf(2), listen: c.listen, send: async () => { throw new Error('none'); } }), /none/);
    let n = 0;
    const r = await runDownload({ urls: urlsOf(30), listen: c.listen, send: (m) => { n += 1; if (n > 1) throw new Error('gone'); c.send(m); } });
    assert.equal(r.stopped, 'interrupted');
    assert.equal(r.stored.size, 25);
});

test('mergeChapters keeps earlier downloads, adds stored ones, drops ones that proved missing', () => {
    const ch = (id, chapter = String(id)) => ({ id, book: 0, chapter, url: `/chapters/${id}` });
    const merged = mergeChapters([ch(9), ch(2)], [ch(10), ch(1), ch(2), ch(3)], {
        stored: new Set(['/chapters/10', '/chapters/1']), failed: new Set(['/chapters/2']),
    });
    assert.deepEqual(merged.map((c) => c.id), [1, 9, 10]);
    assert.deepEqual(mergeChapters(undefined, [ch(1)], { stored: new Set(), failed: new Set() }), []);
});

test('the notice says what happened', () => {
    const n = (o) => downloadNotice({ saved: 180, failed: 20, total: 180, stopped: null, ...o });
    assert.deepEqual(n({ saved: 200, failed: 0, total: 250 }), { text: 'Saved 200 chapter(s) for offline (250 total).', type: 'success' });
    assert.equal(n().text, 'Saved 180 of 200 chapters. Try again to get the rest.');
    assert.match(n({ stopped: 'signed-out' }).text, /^Saved 180 of 200 chapters\. .*Sign in again/);
    assert.match(n({ stopped: 'storage' }).text, /out of space/);
    assert.equal(n({ stopped: 'interrupted' }).text, 'Saving stopped. Try again to get the rest.');
});
