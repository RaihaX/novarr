// When the offline queue is sent by itself (resources/js/offline-queue-logic.js) — `yarn test:js`.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { shouldFlush, STALL_WAIT_MS, createReplayRun, queuedMessage, refusalMessage } from '../../resources/js/offline-queue-logic.js';

const now = 1_000_000;
const ask = (o) => shouldFlush({ trigger: 'load', running: false, size: 2, stalledAt: null, now, ...o });
const TRIGGERS = ['load', 'visible', 'write', 'online'];

test('every trigger sends a waiting queue', () => {
    for (const trigger of TRIGGERS) assert.equal(ask({ trigger }), true, trigger);
});

test('nothing to send, or a replay already running: no', () => {
    for (const trigger of TRIGGERS) {
        assert.equal(ask({ trigger, size: 0 }), false, trigger);
        assert.equal(ask({ trigger, running: true }), false, trigger);
    }
});

test('after a stall the automatic triggers wait 30 seconds; a reconnect does not', () => {
    assert.equal(STALL_WAIT_MS, 30_000);
    for (const trigger of ['load', 'visible', 'write']) {
        assert.equal(ask({ trigger, stalledAt: now - 29_999 }), false, trigger);
        assert.equal(ask({ trigger, stalledAt: now - 30_000 }), true, trigger);
    }
    assert.equal(ask({ trigger: 'online', stalledAt: now }), true);
});

test('a clock set back since the stall does not hold the queue', () => {
    assert.equal(ask({ stalledAt: now + 3_600_000 }), true);
});

/** Feed outcomes until the run stops: [how many were tried, stalled?]. */
function replay(outcomes) {
    const run = createReplayRun();
    let tried = 0;
    for (const o of outcomes) {
        tried += 1;
        if (!run.next(o)) break;
    }
    return [tried, run.stalled()];
}

test('a single failing write between good ones is stepped over', () => {
    assert.deepEqual(replay(['done', 'retry', 'done']), [3, false]);
    assert.deepEqual(replay(['retry', 'done', 'retry', 'done']), [4, false], 'not in a row');
    assert.deepEqual(replay(['done', 'retry']), [2, false]);
});

test('two failures in a row, or no network, stop the replay and stall it', () => {
    assert.deepEqual(replay(['done', 'retry', 'retry', 'done']), [3, true]);
    assert.deepEqual(replay(['network', 'done']), [1, true]);
    assert.deepEqual(replay(['retry', 'network', 'done']), [2, true]);
});

test('a queue of one that fails stalls; signed out stops without stalling', () => {
    assert.deepEqual(replay(['retry']), [1, true]);
    assert.deepEqual(replay(['signed-out', 'done']), [1, false]);
    assert.deepEqual(replay([]), [0, false]);
});

test('the message says why a write was queued', () => {
    const server = 'Saved on this device. It will sync when the server answers again.';
    assert.equal(queuedMessage('server'), server);
    assert.equal(queuedMessage('server', 'Highlight saved offline.'), server);
    for (const reason of ['offline', 'signed-out', undefined]) {
        assert.equal(queuedMessage(reason), 'Saved offline — will sync when you reconnect.');
        assert.equal(queuedMessage(reason, 'Highlight saved offline.'), 'Highlight saved offline.');
    }
});

test('a refusal is worded by the server, except for its internal messages', () => {
    assert.equal(refusalMessage(422, { message: 'The note is too long.' }), 'The note is too long.');
    assert.equal(refusalMessage(404, { message: 'No query results for model [App\\NovelChapter] 5' }), 'HTTP 404');
    for (const data of [null, {}, { message: '' }, { message: 5 }]) assert.equal(refusalMessage(418, data), 'HTTP 418');
});
