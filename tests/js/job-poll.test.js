// Following a queued command (resources/js/job-poll.js) — `yarn test:js`.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { pollJob, pollWait, TELL_AFTER, MAX_WAIT_MS } from '../../resources/js/job-poll.js';

const RUNNING = { status: 200, data: { status: 'running' } };
const DONE = { status: 200, data: { status: 'completed', result: { success: true, output: 'ok' } } };
const DOWN = () => { throw new TypeError('Failed to fetch'); };

/** Runs the answers in order (the last one repeats) on a clock that only sleeping moves. */
function run(answers, { timeout = 30 * 60 * 1000, ...more } = {}) {
    let clock = 0;
    let asked = 0;
    const waits = [];
    const said = [];
    const done = pollJob(async () => {
        const a = answers[Math.min(asked++, answers.length - 1)];
        return typeof a === 'function' ? a() : a;
    }, {
        interval: 2000,
        timeout,
        onLost: () => said.push('lost'),
        onBack: () => said.push('back'),
        sleep: async (ms) => { waits.push(ms); clock += ms; },
        now: () => clock,
        ...more,
    });
    return { done, waits, said, asked: () => asked };
}

test('a running command is asked at the same pace until it is done', async () => {
    const r = run([RUNNING, RUNNING, DONE]);
    assert.deepEqual(await r.done, { success: true, output: 'ok' });
    assert.deepEqual(r.waits, [2000, 2000, 2000]);
    assert.deepEqual(r.said, []);
});

test('a blip is not said, and slows the polling only until the next answer', async () => {
    const r = run([DOWN, { status: 502, data: null }, RUNNING, DONE]);
    assert.equal((await r.done).success, true);
    assert.deepEqual(r.waits, [2000, 4000, 8000, 2000]);
    assert.deepEqual(r.said, []);
});

test('failures in a row are said once, polling goes on, and the answer after them is said too', async () => {
    const r = run([...Array(TELL_AFTER + 3).fill(DOWN), RUNNING, DONE]);
    assert.equal((await r.done).success, true);
    assert.deepEqual(r.said, ['lost', 'back']);
    assert.equal(Math.max(...r.waits), MAX_WAIT_MS);
});

test('a JSON error and an answer that is no status count as failures', async () => {
    const r = run([{ status: 500, data: { message: 'Server Error' } }, { status: 200, data: null },
        { status: 200, data: {} }, { status: 429, data: {} }, DONE]);
    assert.equal((await r.done).success, true);
    assert.deepEqual(r.said, ['lost', 'back']);
});

test('signed out ends it at once, with what to do', async () => {
    const r = run([RUNNING, { status: 401, data: { message: 'Unauthenticated.' } }]);
    await assert.rejects(r.done, /signed out/);
    assert.equal(r.asked(), 2);
});

test('the time is up: a command that never ends, and a server that never answers, say different things', async () => {
    await assert.rejects(run([RUNNING], { timeout: 10000 }).done, /Timed out/);
    await assert.rejects(run([DOWN], { timeout: 10000 }).done, /could not be reached/);
});

test('a device that slept past the deadline still gets the result', async () => {
    const r = run([DONE], { timeout: 1000 });
    assert.equal((await r.done).success, true);
});

test('the wait doubles up to the longest, and is never below the interval', () => {
    assert.deepEqual([0, 1, 2, 3, 4, 9].map((n) => pollWait(n, 2000)), [2000, 4000, 8000, 16000, 30000, 30000]);
    assert.equal(pollWait(3, 60000), 60000);
});

test('other work is read its own way, with the same patience', async () => {
    const answer = (status) => ({ status: 200, data: { check: { status } } });
    const read = (data) => (data?.check?.status ? { done: data.check.status !== 'running', result: data.check } : null);
    const r = run([answer('running'), DOWN, { status: 200, data: {} }, answer('failed')], { read });
    assert.deepEqual(await r.done, { status: 'failed' });
    assert.deepEqual(r.waits, [2000, 2000, 4000, 8000]);
});

test('leaving the page ends it without another poll or word', async () => {
    const leave = new AbortController();
    const r = run([RUNNING, () => { leave.abort(); return DOWN(); }], { signal: leave.signal });
    await assert.rejects(r.done, { name: 'AbortError' });
    assert.equal(r.asked(), 2);
    assert.deepEqual(r.said, []);
});
