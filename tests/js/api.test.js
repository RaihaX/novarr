// The shared fetch helper's expired-token retry (resources/js/api.js) — `yarn test:js`.
import { test, beforeEach, after } from 'node:test';
import assert from 'node:assert/strict';
import { api } from '../../resources/js/api.js';
import { saveStreak, SAVE_FAILED_NOTICE } from '../../resources/js/audiobook-player-logic.js';

const csrf = { content: 'old' };
let reader = null;
let calls;
let tokenAnswer;   // what GET /csrf-token answers
let accepted;      // the token the server takes
const realFetch = globalThis.fetch;

const json = (status, body = {}) => new Response(JSON.stringify(body), { status });
const tick = () => new Promise((r) => setTimeout(r, 2));

beforeEach(() => {
    csrf.content = 'old';
    reader = null;
    calls = [];
    accepted = 'new';
    tokenAnswer = () => json(200, { token: 'new', reader: 7 });
    globalThis.document = {
        querySelector: (sel) => {
            if (sel === 'meta[name="csrf-token"]') return csrf;
            return sel === 'meta[name="novarr-reader"]' && reader ? { content: reader } : null;
        },
    };
    globalThis.fetch = async (url, init) => {
        calls.push({ url, method: init.method || 'GET', token: init.headers['X-CSRF-TOKEN'], init });
        await tick();
        if (url === '/csrf-token') return tokenAnswer();
        return init.headers['X-CSRF-TOKEN'] === accepted ? json(200, { ok: 1 }) : json(419, { message: 'CSRF token mismatch.' });
    };
});
after(() => { globalThis.fetch = realFetch; delete globalThis.document; });

const urls = () => calls.map((c) => c.url);

test('419: a fresh token goes into the page and the request is sent once more, unchanged', async () => {
    const r = await api('PUT', '/save', { a: 1 }, undefined, { 'X-Novarr-Device': 'w_1' });
    assert.equal(r.status, 200);
    assert.deepEqual(urls(), ['/save', '/csrf-token', '/save']);
    assert.equal(csrf.content, 'new');
    const last = calls.at(-1);
    assert.equal(last.method, 'PUT');
    assert.equal(last.init.body, '{"a":1}');
    assert.equal(last.init.headers['X-Novarr-Device'], 'w_1');
    assert.equal(calls[1].init.cache, 'no-store');
});

test('419 again after the refresh is returned: one retry only', async () => {
    accepted = 'something else';
    const r = await api('POST', '/save', {});
    assert.equal(r.status, 419);
    assert.equal(r.data.message, 'CSRF token mismatch.');
    assert.deepEqual(urls(), ['/save', '/csrf-token', '/save']);
});

test('calls refused at the same time share one refresh', async () => {
    const rs = await Promise.all([api('POST', '/a', {}), api('POST', '/b', {}), api('POST', '/c', {})]);
    assert.deepEqual(rs.map((r) => r.status), [200, 200, 200]);
    assert.equal(urls().filter((u) => u === '/csrf-token').length, 1);
});

test('a refresh that fails (signed out, offline) returns the 419 without a retry', async () => {
    for (const answer of [() => json(401, {}), () => { throw new TypeError('offline'); }, () => json(200, {})]) {
        calls = [];
        tokenAnswer = answer;
        const r = await api('POST', '/save', {});
        assert.equal(r.status, 419);
        assert.deepEqual(urls(), ['/save', '/csrf-token']);
        assert.equal(csrf.content, 'old');
    }
});

test('another reader signed in on this browser: this page\'s write is not sent as theirs', async () => {
    reader = '9';
    assert.equal((await api('POST', '/save', {})).status, 419);
    assert.deepEqual(urls(), ['/save', '/csrf-token']);
    reader = '7';
    assert.equal((await api('POST', '/save', {})).status, 200);
});

test('other answers are returned as they are, and a network error still throws', async () => {
    globalThis.fetch = async (url) => { calls.push({ url }); return json(500, {}); };
    assert.equal((await api('POST', '/save', {})).status, 500);
    assert.deepEqual(urls(), ['/save']);
    globalThis.fetch = async () => { throw new TypeError('Failed to fetch'); };
    await assert.rejects(api('POST', '/save', {}), TypeError);
});

test('a refused audiobook save is said once per streak', () => {
    let failing = false;
    const notices = [];
    for (const status of [200, 419, 419, 503, 422, 401, 200, 422, 500, 500]) {
        const s = saveStreak(failing, status);
        failing = s.failing;
        if (s.notify) notices.push(status);
    }
    assert.deepEqual(notices, [419, 500]);
    assert.match(SAVE_FAILED_NOTICE, /isn't being saved/);
});
