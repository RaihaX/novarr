// The /offline page's "back online" check (resources/js/offline-page-logic.js) — `yarn test:js`.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { probeServer, offlinePageMode } from '../../resources/js/offline-page-logic.js';

test('online only when the browser says so and the server answered', () => {
    assert.equal(offlinePageMode(true, true), 'online');
    assert.equal(offlinePageMode(undefined, true), 'online', 'no navigator.onLine: the answer decides');
    assert.equal(offlinePageMode(false, true), 'offline');
    assert.equal(offlinePageMode(true, false), 'offline');
    assert.equal(offlinePageMode(true, undefined), 'offline');
});

test('any HTTP answer means the server is there', async () => {
    let seen;
    const ok = await probeServer(async (url, opts) => { seen = { url, opts }; return { status: 503 }; }, '/up', 50);
    assert.equal(ok, true);
    assert.equal(seen.url, '/up');
    assert.equal(seen.opts.cache, 'no-store');
    assert.equal(seen.opts.headers.Accept, 'application/json', 'not text/html, so the service worker does not answer it');
});

test('a network failure or a slow answer counts as offline', async () => {
    assert.equal(await probeServer(async () => { throw new TypeError('Failed to fetch'); }, '/up', 50), false);
    const started = Date.now();
    assert.equal(await probeServer(() => new Promise(() => {}), '/up', 30), false);
    assert.ok(Date.now() - started < 1000, 'gives up at the timeout');
    assert.equal(await probeServer(null, '/up'), false);
    assert.equal(await probeServer(async () => ({}), ''), false, 'no address: offline');
});
