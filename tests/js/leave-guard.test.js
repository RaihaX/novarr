// Asking before a page that is sending files is left (resources/js/leave-guard.js) — `yarn test:js`.
import { test, beforeEach, after } from 'node:test';
import assert from 'node:assert/strict';
import { guardLeaving, uploadRunning } from '../../resources/js/leave-guard.js';

let answer;
let asked;

beforeEach(() => {
    asked = [];
    globalThis.document = new EventTarget();
    globalThis.window = Object.assign(new EventTarget(), { confirm: (m) => { asked.push(m); return answer; } });
});
after(() => { delete globalThis.document; delete globalThis.window; });

/** Whether the visit / unload was stopped. */
const visit = () => !document.dispatchEvent(new Event('turbo:before-visit', { cancelable: true }));
const unload = () => !window.dispatchEvent(new Event('beforeunload', { cancelable: true }));

test('an in-app link asks while files are sent; staying stops the visit, leaving runs onLeave', () => {
    let left = 0;
    const stop = guardLeaving({ sending: () => true, message: 'Still uploading.', onLeave: () => { left++; } });
    answer = false;
    assert.equal(visit(), true);
    assert.equal(left, 0);
    answer = true;
    assert.equal(visit(), false);
    assert.equal(left, 1);
    assert.deepEqual(asked, ['Still uploading.', 'Still uploading.']);
    assert.equal(unload(), true, 'a real page load: the browser asks');
    stop();
});

test('nothing is asked when nothing is sent, or once the guard is stopped', () => {
    let sending = false;
    const stop = guardLeaving({ sending: () => sending, message: 'x' });
    assert.equal(visit(), false);
    assert.equal(unload(), false);
    assert.equal(uploadRunning(), false);
    sending = true;
    assert.equal(uploadRunning(), true);
    stop();
    assert.equal(uploadRunning(), false);
    assert.equal(visit(), false);
    assert.equal(unload(), false);
    assert.deepEqual(asked, []);
});

test('two uploads on a page ask once when the answer is to stay', () => {
    const stops = [1, 2].map((n) => guardLeaving({ sending: () => true, message: `upload ${n}` }));
    answer = false;
    assert.equal(visit(), true);
    assert.deepEqual(asked, ['upload 1']);
    stops.forEach((s) => s());
});
