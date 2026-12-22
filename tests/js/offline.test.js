// Offline read-state queue (resources/js/offline.js) — run with `yarn test:js`.
import { test, beforeEach } from 'node:test';
import assert from 'node:assert/strict';

// ---- Minimal in-memory IndexedDB + browser globals ----
const stores = new Map();
let nextId = 1;

function request(fn) {
    const req = { onsuccess: null, onerror: null, result: undefined, error: null };
    setTimeout(() => {
        try {
            req.result = fn();
            req.onsuccess?.();
        } catch (e) {
            req.error = e;
            req.onerror?.();
        }
    }, 0);
    return req;
}

function objectStore(name) {
    const data = stores.get(name);
    return {
        add: (v) => request(() => { const id = nextId++; data.set(id, { ...v, id }); return id; }),
        put: (v) => request(() => { data.set(v.id, v); return v.id; }),
        get: (k) => request(() => data.get(k)),
        getAll: () => request(() => [...data.values()].sort((a, b) => a.id - b.id)),
        delete: (k) => request(() => { data.delete(k); }),
        count: () => request(() => data.size),
        clear: () => request(() => data.clear()),
    };
}

const db = {
    objectStoreNames: { contains: (n) => stores.has(n) },
    createObjectStore: (n) => { stores.set(n, new Map()); },
    transaction: () => ({ objectStore }),
};

globalThis.indexedDB = {
    open: () => {
        const req = { result: db, onupgradeneeded: null, onsuccess: null, onerror: null };
        setTimeout(() => { req.onupgradeneeded?.(); req.onsuccess?.(); }, 0);
        return req;
    },
};
Object.defineProperty(globalThis, 'navigator', { value: { onLine: true }, configurable: true, writable: true });
globalThis.window = globalThis;
globalThis.window.addEventListener ??= () => {};
const events = [];
globalThis.dispatchEvent = (e) => { events.push(e); return true; };

let responder = () => ({ ok: true, status: 200, json: async () => ({ success: true }) });
const fetched = [];
const sent = []; // { url, body } of every request, body JSON-parsed
const sentHeaders = []; // the headers of every request
globalThis.fetch = async (url, opts) => {
    fetched.push(url);
    sent.push({ url, body: opts?.body ? JSON.parse(opts.body) : null });
    sentHeaders.push(opts?.headers || {});
    await new Promise((r) => setTimeout(r, 5));
    return responder(url, opts);
};

const offline = await import('../../resources/js/offline.js');

const queue = () => [...(stores.get('queue')?.values() || [])];

async function seed(items) {
    await offline.offlineQueueSize(); // opens the db / creates stores
    stores.get('queue').clear();
    for (const it of items) {
        const id = nextId++;
        stores.get('queue').set(id, { id, method: 'POST', body: null, ts: Date.now(), ...it });
    }
}

const local = new Map();
globalThis.localStorage = {
    getItem: (k) => (local.has(k) ? local.get(k) : null),
    setItem: (k, v) => { local.set(k, String(v)); },
    removeItem: (k) => { local.delete(k); },
};

beforeEach(() => {
    fetched.length = 0;
    sent.length = 0;
    sentHeaders.length = 0;
    events.length = 0;
    navigator.onLine = true;
    responder = () => ({ ok: true, status: 200, json: async () => ({ success: true }) });
});

test('4xx entries are dropped, the rest replay', async () => {
    await seed([{ url: '/a' }, { url: '/gone' }, { url: '/b' }]);
    responder = (url) => (url === '/gone' ? { ok: false, status: 404 } : { ok: true, status: 200 });
    const flushed = await offline.flushQueue();
    assert.equal(flushed, 2);
    assert.deepEqual(fetched, ['/a', '/gone', '/b']);
    assert.equal(queue().length, 0);
});

test('one write the server keeps failing on is kept, and does not hold up the ones behind it', async () => {
    await seed([{ url: '/a' }, { url: '/err' }, { url: '/b' }]);
    responder = (url) => (url === '/err' ? { ok: false, status: 503 } : { ok: true, status: 200 });
    assert.equal(await offline.flushQueue(), 2);
    assert.deepEqual(queue().map((i) => i.url), ['/err']);
    // Others got through, so the next automatic replay does not wait.
    fetched.length = 0;
    await offline.autoFlush('load');
    assert.deepEqual(fetched, ['/err']);
});

test('two 5xx in a row stop the replay and keep everything from there on', async () => {
    await seed([{ url: '/a' }, { url: '/err1' }, { url: '/err2' }, { url: '/b' }]);
    responder = (url) => (url.startsWith('/err') ? { ok: false, status: 503 } : { ok: true, status: 200 });
    assert.equal(await offline.flushQueue(), 1);
    assert.deepEqual(fetched, ['/a', '/err1', '/err2']);
    assert.deepEqual(queue().map((i) => i.url), ['/err1', '/err2', '/b']);
    await offline.autoFlush('load');
    assert.equal(fetched.length, 3, 'stalled: the next automatic replay waits');
});

test('a network failure stops the replay', async () => {
    await seed([{ url: '/a' }, { url: '/b' }]);
    responder = () => { throw new TypeError('Failed to fetch'); };
    assert.equal(await offline.flushQueue(), 0);
    assert.deepEqual(fetched, ['/a']);
    assert.equal(queue().length, 2);
});

test('entries older than 30 days are dropped without a request', async () => {
    await seed([{ url: '/old', ts: Date.now() - offline.QUEUE_TTL_MS - 1000 }, { url: '/new' }]);
    assert.equal(await offline.flushQueue(), 1);
    assert.deepEqual(fetched, ['/new']);
    assert.equal(queue().length, 0);
});

test('concurrent flushes share one replay — nothing is sent twice', async () => {
    await seed([{ url: '/a' }, { url: '/b' }, { url: '/c' }]);
    const [x, y, z] = await Promise.all([offline.flushQueue(), offline.flushQueue(), offline.flushQueue()]);
    assert.deepEqual([x, y, z], [3, 3, 3]);
    assert.deepEqual(fetched, ['/a', '/b', '/c']);
});

test('pending count is exposed and broadcast', async () => {
    await seed([{ url: '/a' }, { url: '/b' }]);
    assert.equal(await offline.offlineQueueSize(), 2);
    navigator.onLine = false;
    await offline.flushQueue();
    await new Promise((r) => setTimeout(r, 20));
    const last = events.at(-1);
    assert.equal(last.type, offline.QUEUE_EVENT);
    assert.equal(last.detail.size, 2);
});

test('queuedFetch parks the write when the network fails', async () => {
    await seed([]);
    responder = () => { throw new TypeError('Failed to fetch'); };
    const res = await offline.queuedFetch('/chapters/1/toggle-read');
    assert.deepEqual(res, { success: true, queued: true, reason: 'offline' });
    assert.equal(queue().length, 1);
    assert.equal(offline.isRetryableStatus(500), true);
    assert.equal(offline.isRetryableStatus(419), false);
});

test('a newer reading position replaces the queued one for the same chapter', async () => {
    await seed([]);
    navigator.onLine = false;
    await offline.queuedFetch('/chapters/5/progress', { body: { progress: 10 } });
    await offline.queuedFetch('/chapters/6/toggle-read');
    await offline.queuedFetch('/chapters/7/progress', { body: { progress: 30 } });
    await offline.queuedFetch('/chapters/5/progress', { body: { progress: 40 } });

    // Chapter 5's position moved to the end (after the toggle queued in
    // between); chapter 7's is untouched.
    assert.deepEqual(queue().map((i) => [i.url, i.body?.progress ?? null]), [
        ['/chapters/6/toggle-read', null],
        ['/chapters/7/progress', 30],
        ['/chapters/5/progress', 40],
    ]);
});

test('quick successive saves coalesce even when enqueued concurrently', async () => {
    await seed([]);
    navigator.onLine = false;
    await Promise.all([10, 20, 30].map((progress) => offline.queuedFetch('/chapters/9/progress', { body: { progress } })));
    assert.deepEqual(queue().map((i) => i.body.progress), [30]);
});

test('a read mark is not queued twice for the same chapter', async () => {
    await seed([]);
    navigator.onLine = false;
    await offline.queuedFetch('/chapters/5/progress', { body: { read: true } });
    await offline.queuedFetch('/chapters/5/progress', { body: { progress: 50 } });
    await offline.queuedFetch('/chapters/5/progress', { body: { read: true } });
    await offline.queuedFetch('https://novarr.test/chapters/bulk-read', { body: { ids: [8], read: true } });
    await offline.queuedFetch('/chapters/bulk-read', { body: { ids: [8], read: true } });
    // Toggles are not idempotent: both stay.
    await offline.queuedFetch('/chapters/4/toggle-read');
    await offline.queuedFetch('/chapters/4/toggle-read');
    assert.deepEqual(queue().map((i) => i.url), [
        '/chapters/5/progress',
        '/chapters/5/progress',
        'https://novarr.test/chapters/bulk-read',
        '/chapters/4/toggle-read',
        '/chapters/4/toggle-read',
    ]);
});

test('a read mark is queued again after an unread for that chapter', async () => {
    await seed([]);
    navigator.onLine = false;
    await offline.queuedFetch('/chapters/bulk-read', { body: { ids: [3], read: true } });
    await offline.queuedFetch('/chapters/bulk-read', { body: { ids: [3], read: false } });
    await offline.queuedFetch('/chapters/bulk-read', { body: { ids: [3], read: true } });
    assert.deepEqual(queue().map((i) => i.body.read), [true, false, true]);
});

test('the reader\'s single set-read mark: not queued twice, queued again after an unread', async () => {
    await seed([]);
    navigator.onLine = false;
    await offline.queuedFetch('/chapters/5/read', { body: { read: true } });
    await offline.queuedFetch('/chapters/5/read', { body: { read: true } });
    // A scroll position in between does not change the read state.
    await offline.queuedFetch('/chapters/5/progress', { body: { progress: 50 } });
    await offline.queuedFetch('/chapters/5/read', { body: { read: true } });
    await offline.queuedFetch('/chapters/5/read', { body: { read: false } });
    await offline.queuedFetch('/chapters/5/read', { body: { read: true } });
    assert.deepEqual(queue().map((i) => [i.url, i.body.read ?? null]), [
        ['/chapters/5/read', true],
        ['/chapters/5/progress', null],
        ['/chapters/5/read', false],
        ['/chapters/5/read', true],
    ]);
});

test('a replayed set-read mark carries `age` (the server dates the read then)', async (t) => {
    const now = Date.parse('2026-12-05T00:30:00Z');
    t.mock.method(Date, 'now', () => now);
    await seed([{ url: '/chapters/5/read', body: { read: true }, ts: now - 90 * 60_000 }]);
    assert.equal(await offline.flushQueue(), 1);
    assert.deepEqual(sent, [{ url: '/chapters/5/read', body: { read: true, age: 90 * 60_000 } }]);
});

test('every replayed read-state write carries `age`, ms since it was queued', async (t) => {
    const now = Date.parse('2026-11-14T12:00:00Z');
    t.mock.method(Date, 'now', () => now);
    await seed([
        { url: '/chapters/5/progress', body: { progress: 40 }, ts: now - 60_000 },
        { url: 'https://novarr.test/chapters/bulk-read', body: { ids: [5], read: true }, ts: now - 50_000 },
        { url: '/chapters/6/toggle-read', body: null, ts: now - 40_000 },
        { url: '/chapters/7/read-through', body: null, ts: now - 30_000 },
        // A clock that moved backwards since: never a negative age.
        { url: '/chapters/8/progress', body: { progress: 3 }, ts: now + 5_000 },
        // Not a read-state write: sent as queued.
        { url: '/novels/1/bookmarks', body: { chapter_id: 5 }, ts: now - 10_000 },
    ]);
    assert.equal(await offline.flushQueue(), 6);
    assert.deepEqual(sent, [
        { url: '/chapters/5/progress', body: { progress: 40, age: 60_000 } },
        { url: 'https://novarr.test/chapters/bulk-read', body: { ids: [5], read: true, age: 50_000 } },
        { url: '/chapters/6/toggle-read', body: { age: 40_000 } },
        { url: '/chapters/7/read-through', body: { age: 30_000 } },
        { url: '/chapters/8/progress', body: { progress: 3, age: 0 } },
        { url: '/novels/1/bookmarks', body: { chapter_id: 5 } },
    ]);
    assert.equal(queue().length, 0);
});

test('offline: mark unread, then read to 40% — both replay in order, the position younger', async (t) => {
    let now = Date.parse('2026-11-14T09:00:00Z');
    t.mock.method(Date, 'now', () => now);
    await seed([]);
    navigator.onLine = false;
    await offline.queuedFetch('/chapters/5/toggle-read');
    now += 5 * 60_000;
    await offline.queuedFetch('/chapters/5/progress', { body: { progress: 40 } });

    now += 60 * 60_000; // reconnect an hour later
    navigator.onLine = true;
    assert.equal(await offline.flushQueue(), 2);
    assert.deepEqual(sent, [
        { url: '/chapters/5/toggle-read', body: { age: 65 * 60_000 } },
        { url: '/chapters/5/progress', body: { progress: 40, age: 60 * 60_000 } },
    ]);
});

test('an online write is sent without `age` (the server treats it as now)', async () => {
    await seed([]);
    await offline.queuedFetch('/chapters/5/progress', { body: { progress: 12 } });
    assert.deepEqual(sent, [{ url: '/chapters/5/progress', body: { progress: 12 } }]);
});

test('persistence is requested once and its outcome remembered', async () => {
    local.clear();
    let asked = 0;
    navigator.storage = {
        persisted: async () => false,
        persist: async () => { asked += 1; return false; },
        estimate: async () => ({ usage: 5 * 1024 * 1024, quota: 1024 * 1024 * 1024 }),
    };
    try {
        assert.equal(await offline.requestPersistence(), 'denied');
        assert.equal(await offline.requestPersistence(), 'denied');
        assert.equal(asked, 1);
        assert.equal(localStorage.getItem(offline.PERSIST_KEY), 'denied');
        assert.deepEqual(await offline.storageStatus(), {
            usage: 5 * 1024 * 1024, quota: 1024 * 1024 * 1024, persistence: 'denied',
        });

        navigator.storage.persisted = async () => true;
        assert.equal((await offline.storageStatus()).persistence, 'granted');
    } finally {
        delete navigator.storage;
    }
});

test('storage status without the Storage API reports unsupported', async () => {
    local.clear();
    assert.equal(await offline.requestPersistence(), 'unsupported');
    assert.deepEqual(await offline.storageStatus(), { usage: null, quota: null, persistence: 'unsupported' });
});

test('online writes and queued replays carry this browser\'s device headers', async () => {
    await seed([{ url: '/chapters/5/progress', body: { progress: 40 } }]);
    assert.equal(await offline.flushQueue(), 1);
    await offline.queuedFetch('/chapters/bulk-read', { body: { ids: [5], read: true } });
    assert.equal(sentHeaders.length, 2);
    const id = sentHeaders[0]['X-Novarr-Device'];
    assert.match(id, /^w_[0-9a-f]{24}$/);
    for (const h of sentHeaders) {
        assert.equal(h['X-Novarr-Device'], id);
        assert.equal(h['X-Novarr-Device-Name'], 'Web');
    }
});

// ---- Reader accounts: the queue is per reader -----------------------------

/** Pretend to be a page of reader `id` (owner?), or of nobody ('guest'). */
function asPage(reader) {
    globalThis.document = {
        querySelector: (sel) => {
            if (sel !== 'meta[name="novarr-reader"]' || reader === 'guest') return null;
            return { getAttribute: (a) => (a === 'content' ? String(reader.id) : (reader.owner ? '1' : '0')) };
        },
    };
}
const leavePage = () => { delete globalThis.document; };

test('queued writes are tagged with the page\'s reader', async () => {
    await seed([]);
    asPage({ id: 7, owner: false });
    try {
        navigator.onLine = false;
        await offline.queuedFetch('/chapters/5/toggle-read');
        assert.equal(queue()[0].reader, '7');
    } finally {
        leavePage();
    }
});

test('only the signed-in reader\'s writes replay; untagged ones are the owner\'s', async () => {
    await seed([
        { url: '/mine', reader: '7' },
        { url: '/theirs', reader: '9' },
        { url: '/old-untagged' },
    ]);
    asPage({ id: 7, owner: false });
    try {
        assert.equal(await offline.offlineQueueSize(), 1);
        assert.equal(await offline.flushQueue(), 1);
        assert.deepEqual(fetched, ['/mine']);
        assert.deepEqual(queue().map((i) => i.url), ['/theirs', '/old-untagged']);

        // The owner signs in on this browser: the untagged writes are theirs.
        fetched.length = 0;
        asPage({ id: 1, owner: true });
        assert.equal(await offline.flushQueue(), 1);
        assert.deepEqual(fetched, ['/old-untagged']);
        assert.deepEqual(queue().map((i) => i.url), ['/theirs']);
    } finally {
        leavePage();
    }
});

test('a page nobody is signed in to replays nothing', async () => {
    await seed([{ url: '/a', reader: '7' }, { url: '/b' }]);
    asPage('guest');
    try {
        assert.equal(await offline.flushQueue(), 0);
        assert.deepEqual(fetched, []);
        assert.equal(queue().length, 2);
        assert.equal(await offline.offlineQueueSize(), 0);
    } finally {
        leavePage();
    }
});

test('401 (signed out) stops the replay and keeps every entry', async () => {
    await seed([{ url: '/a', reader: '7' }, { url: '/b', reader: '7' }]);
    asPage({ id: 7, owner: false });
    responder = () => ({ ok: false, status: 401 });
    try {
        assert.equal(await offline.flushQueue(), 0);
        assert.deepEqual(fetched, ['/a']);
        assert.deepEqual(queue().map((i) => i.url), ['/a', '/b']);
    } finally {
        leavePage();
    }
});

test('an online write answered 401 is queued, not lost', async () => {
    await seed([]);
    asPage({ id: 7, owner: false });
    responder = () => ({ ok: false, status: 401 });
    try {
        const res = await offline.queuedFetch('/chapters/5/progress', { body: { read: true } });
        assert.deepEqual(res, { success: true, queued: true, reason: 'signed-out' });
        assert.deepEqual(queue().map((i) => [i.url, i.reader]), [['/chapters/5/progress', '7']]);
    } finally {
        leavePage();
    }
});

test('a reader\'s queued position does not replace another reader\'s', async () => {
    await seed([{ url: '/chapters/5/progress', body: { progress: 10 }, reader: '9' }]);
    asPage({ id: 7, owner: false });
    try {
        navigator.onLine = false;
        await offline.queuedFetch('/chapters/5/progress', { body: { progress: 40 } });
        assert.deepEqual(queue().map((i) => [i.reader, i.body.progress]), [['9', 10], ['7', 40]]);
    } finally {
        leavePage();
    }
});

/** A service worker on navigator: `onMessage(message, reply)` for each post. */
function fakeWorker(onMessage) {
    const handlers = new Set();
    const sent = [];
    const reply = (data) => [...handlers].forEach((h) => h({ data }));
    navigator.serviceWorker = {
        ready: Promise.resolve({ active: { postMessage: (m) => { sent.push(m); onMessage(m, reply); } } }),
        addEventListener: (type, h) => handlers.add(h),
        removeEventListener: (type, h) => handlers.delete(h),
    };
    return { sent, remove: () => { delete navigator.serviceWorker; } };
}

test('downloadNovel records only the chapters the worker stored', async () => {
    await seed([]);
    const ch = (id) => ({ id, book: 0, chapter: String(id), label: `Chapter ${id}`, url: `/chapters/${id}` });
    stores.get('novels').set(3, { id: 3, name: 'N', chapters: [ch(1)] });
    responder = () => ({ ok: true, status: 200, json: async () => ({ id: 3, name: 'N', url: '/novels/3', cover: null, chapters: [ch(2), ch(3), ch(4)] }) });
    const worker = fakeWorker(({ job, urls }, reply) => {
        const stored = urls.filter((u) => u !== '/chapters/3');
        urls.forEach((url) => reply({ type: 'CACHE_PROGRESS', job, url, stored: stored.includes(url) }));
        reply({ type: 'CACHE_COMPLETE', job, stored, reason: null });
    });
    const progress = [];
    try {
        const r = await offline.downloadNovel(3, { scope: 'all' }, (done, total) => progress.push(`${done}/${total}`));
        assert.deepEqual([r.savedCount, r.failedCount, r.cachedCount, r.stopped], [2, 1, 3, null]);
        assert.equal(r.notice.text, 'Saved 2 of 3 chapters. Try again to get the rest.');
        assert.deepEqual(progress, ['1/4', '2/4', '3/4', '4/4']);
        const rec = stores.get('novels').get(3);
        assert.deepEqual(rec.chapters.map((c) => c.id), [1, 2, 4]);
        assert.equal(rec.chapterCount, 3);
    } finally {
        worker.remove();
        stores.get('novels').clear();
    }
});

test('a download that stored nothing leaves no record', async () => {
    await seed([]);
    responder = () => ({ ok: true, status: 200, json: async () => ({ id: 4, name: 'N', url: '/novels/4', cover: null, chapters: [{ id: 1, book: 0, chapter: '1', url: '/chapters/1' }] }) });
    const worker = fakeWorker(({ job, urls }, reply) => {
        reply({ type: 'CACHE_PROGRESS', job, url: urls[0], stored: false });
        reply({ type: 'CACHE_COMPLETE', job, stored: [], reason: 'signed-out' });
    });
    try {
        const r = await offline.downloadNovel(4);
        assert.equal(r.stopped, 'signed-out');
        assert.equal(stores.get('novels').has(4), false);
    } finally {
        worker.remove();
    }
});

test('signing in or out empties the page caches and downloads, not the queue', async () => {
    await seed([{ url: '/a', reader: '7' }]);
    stores.get('novels').set(3, { id: 3, name: 'Downloaded' });
    const names = new Set(['novarr-v7-pages', 'novarr-v7-static', 'novarr-offline', 'novarr-covers', 'novarr-v3-offline']);
    globalThis.caches = {
        keys: async () => [...names],
        delete: async (n) => names.delete(n),
    };
    const worker = fakeWorker((message) => { worker.namesThen = [...names]; assert.equal(message.type, 'PRECACHE_SHELL'); });
    // The fake store has no clear(); give it one for this test.
    const realTransaction = db.transaction;
    db.transaction = (name) => ({
        objectStore: () => ({ ...objectStore(name), clear: () => request(() => stores.get(name).clear()) }),
    });
    try {
        await offline.clearAccountCaches();
        assert.deepEqual([...names].sort(), ['novarr-covers', 'novarr-v7-static']);
        assert.equal(stores.get('novels').size, 0);
        assert.equal(queue().length, 1);
        // The shell went with the page cache: asked for again, afterwards.
        await new Promise((r) => setTimeout(r, 5));
        assert.equal(worker.sent.length, 1);
        assert.ok(!worker.namesThen.includes('novarr-v7-pages'));
    } finally {
        worker.remove();
        db.transaction = realTransaction;
        delete globalThis.caches;
    }
});

test('belongsTo: no page context keeps the old, unfiltered behaviour', () => {
    assert.equal(offline.belongsTo({ reader: '9' }, null), true);
    assert.equal(offline.belongsTo({}, { id: '1', owner: true }), true);
    assert.equal(offline.belongsTo({}, { id: '2', owner: false }), false);
    assert.equal(offline.belongsTo({ reader: '2' }, 'guest'), false);
});

// ---- A passing server failure queues the write ----

test('an online write answered 408, 429 or 5xx is queued, not lost', async () => {
    for (const status of [408, 429, 500, 502, 503, 504, 522]) {
        await seed([]);
        responder = () => ({ ok: false, status });
        const res = await offline.queuedFetch('/chapters/5/read', { body: { read: true } });
        assert.deepEqual(res, { success: true, queued: true, reason: 'server' }, String(status));
        assert.deepEqual(queue().map((i) => [i.url, i.body]), [['/chapters/5/read', { read: true }]]);
    }
});

test('an online write refused for good rejects and is not queued', async () => {
    await seed([]);
    for (const status of [404, 419, 422]) {
        responder = () => ({ ok: false, status });
        await assert.rejects(offline.queuedFetch('/bookmarks', { body: { excerpt: 'x' } }), /HTTP/);
    }
    assert.equal(queue().length, 0);
});

const settle = () => new Promise((r) => setTimeout(r, 80));

test('a write that gets through sends the waiting queue; a stalled replay is not repeated at once', async (t) => {
    let now = Date.now();
    t.mock.method(Date, 'now', () => now);
    await seed([{ url: '/a' }]);
    await offline.queuedFetch('/chapters/5/progress', { body: { progress: 12 } });
    await settle();
    assert.deepEqual(fetched, ['/chapters/5/progress', '/a']);
    assert.equal(queue().length, 0);

    // The server fails: one attempt, then none for 30 seconds.
    await seed([{ url: '/b', ts: now }]);
    fetched.length = 0;
    responder = () => ({ ok: false, status: 503 });
    await offline.autoFlush('load');
    await offline.autoFlush('visible');
    assert.deepEqual(fetched, ['/b']);
    // The connection coming back, or an explicit flush, does not wait.
    await offline.autoFlush('online');
    await offline.flushQueue();
    assert.equal(fetched.length, 3);

    now += 30_000;
    responder = () => ({ ok: true, status: 200 });
    assert.equal(await offline.autoFlush('load'), 1);
    assert.equal(queue().length, 0);
});

test('a refused write rejects with the status and the server\'s message, if it gave one', async () => {
    await seed([]);
    const refusal = async (reply) => {
        responder = () => ({ ok: false, ...reply });
        return offline.queuedFetch('/bookmarks', { body: { excerpt: 'x' } }).then(() => null, (e) => [e.status, e.message]);
    };
    assert.deepEqual(await refusal({ status: 422, json: async () => ({ message: 'The note is too long.' }) }), [422, 'The note is too long.']);
    assert.deepEqual(await refusal({ status: 403, json: async () => { throw new SyntaxError('<!doctype'); } }), [403, 'HTTP 403']);
});

// ---- Whose downloads ----

test('downloads outlive an expired session, and go on Sign out or for another reader', async () => {
    await seed([]);
    local.clear();
    const names = new Set();
    globalThis.caches = { keys: async () => [...names], delete: async (n) => names.delete(n) };
    const reset = () => {
        ['novarr-v7-pages', 'novarr-offline'].forEach((n) => names.add(n));
        stores.get('novels').set(3, { id: 3, name: 'Downloaded' });
    };
    const owner = () => localStorage.getItem(offline.DOWNLOADS_READER_KEY);
    try {
        reset();
        asPage({ id: 7, owner: false });           // first load with this rule
        await offline.settleAccount();
        assert.deepEqual([...names], ['novarr-v7-pages', 'novarr-offline']);
        assert.equal(owner(), '7');

        asPage('guest');                            // expired: the sign-in page
        await offline.settleAccount('none');
        assert.deepEqual([...names], ['novarr-offline']);
        asPage({ id: 7, owner: false });           // the same reader is back
        await offline.settleAccount('in');
        assert.equal((await offline.getLibrary()).length, 1);

        // Another reader: a page's script asking first already sees nothing.
        asPage({ id: 9, owner: false });
        assert.deepEqual(await offline.getLibrary(), []);
        assert.deepEqual([...names], []);
        assert.equal(owner(), '9');

        reset();
        asPage('guest');                            // Sign out pressed
        await offline.settleAccount('out');
        assert.deepEqual([...names], []);
        assert.equal(stores.get('novels').size, 0);
        assert.equal(owner(), null);

        // A wipe that failed is tried again on the next page.
        asPage({ id: 7, owner: false });
        await offline.settleAccount();
        reset();
        const working = caches.keys;
        caches.keys = async () => { throw new Error('unavailable'); };
        asPage({ id: 9, owner: false });
        await offline.settleAccount();
        assert.equal(owner(), '7');
        caches.keys = working;
        await offline.settleAccount();
        assert.deepEqual([...names], []);
        assert.equal(owner(), '9');
    } finally {
        leavePage();
        delete globalThis.caches;
    }
});

test('a page load, a Turbo visit and coming back to the page each send the queue', async () => {
    const handlers = {};
    globalThis.document = {
        querySelector: () => null,
        visibilityState: 'visible',
        addEventListener: (type, fn) => { handlers[type] = fn; },
    };
    asPageOn(globalThis.document, 7);
    try {
        await seed([{ url: '/first', reader: '7' }]);
        offline.initOffline();
        await settle();
        assert.deepEqual(fetched, ['/first']);
        for (const type of ['turbo:load', 'visibilitychange']) {
            fetched.length = 0;
            await seed([{ url: `/${type}`, reader: '7' }]);
            handlers[type]();
            await settle();
            assert.deepEqual(fetched, [`/${type}`]);
        }
        fetched.length = 0;
        await seed([{ url: '/hidden', reader: '7' }]);
        document.visibilityState = 'hidden';
        handlers.visibilitychange();
        await settle();
        assert.deepEqual(fetched, []);
    } finally {
        leavePage();
    }
});

/** Give a fake document reader `id`'s meta tag. */
function asPageOn(doc, id) {
    doc.querySelector = (sel) => (sel === 'meta[name="novarr-reader"]'
        ? { getAttribute: (a) => (a === 'content' ? String(id) : '0') } : null);
}
