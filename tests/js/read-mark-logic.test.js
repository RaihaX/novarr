// The reader's automatic read mark (resources/js/reader/read-mark-logic.js) — `yarn test:js`.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
    minReadSeconds, shouldAutoMark, endReached, secondsLeft, createReadClock,
    MIN_READ_SECONDS, MAX_READ_SECONDS, END_PCT,
} from '../../resources/js/reader/read-mark-logic.js';

test('the minimum time is the chapter read at 1,500 words a minute', () => {
    assert.equal(minReadSeconds(200), 8);
    assert.equal(minReadSeconds(500), 20);
    assert.equal(minReadSeconds(750), 30);
});

test('the minimum time never drops below 4 seconds', () => {
    assert.equal(MIN_READ_SECONDS, 4);
    assert.equal(minReadSeconds(100), 4);    // exactly the floor
    assert.equal(minReadSeconds(50), 4);
    assert.equal(minReadSeconds(0), 4);
    for (const bad of [undefined, null, '', 'abc', -20]) assert.equal(minReadSeconds(bad), 4, String(bad));
});

test('the minimum time never goes above 30 seconds', () => {
    assert.equal(MAX_READ_SECONDS, 30);
    assert.equal(minReadSeconds(2000), 30);
    assert.equal(minReadSeconds(20000), 30);
});

test('the end is 98% through the chapter, as the server counts it', () => {
    assert.equal(END_PCT, 98);
    assert.equal(endReached(97), false);
    assert.equal(endReached(98), true);
    assert.equal(endReached(100), true);
});

test('marks only when the end is reached and the time is up, exactly at the threshold included', () => {
    assert.equal(shouldAutoMark({ words: 200, visibleSeconds: 8, endReached: true }), true);
    assert.equal(shouldAutoMark({ words: 200, visibleSeconds: 7.99, endReached: true }), false);
    assert.equal(shouldAutoMark({ words: 200, visibleSeconds: 600, endReached: false }), false);
    // Floor and cap at the boundary.
    assert.equal(shouldAutoMark({ words: 10, visibleSeconds: 4, endReached: true }), true);
    assert.equal(shouldAutoMark({ words: 10, visibleSeconds: 3.9, endReached: true }), false);
    assert.equal(shouldAutoMark({ words: 2000, visibleSeconds: 30, endReached: true }), true);
    assert.equal(shouldAutoMark({ words: 2000, visibleSeconds: 29.9, endReached: true }), false);
    // A jump to the end on open: no time spent.
    assert.equal(shouldAutoMark({ words: 3000, visibleSeconds: 0, endReached: true }), false);
});

test('seconds left before a mark is allowed', () => {
    assert.equal(secondsLeft(200, 3), 5);
    assert.equal(secondsLeft(200, 8), 0);
    assert.equal(secondsLeft(200, 20), 0);
});

/** A fake clock: `advance(s)` moves time on by s seconds. */
function fakeTime() {
    let t = 1_000_000;
    return { now: () => t, advance: (s) => { t += s * 1000; } };
}

test('the clock counts only the current chapter', () => {
    const time = fakeTime();
    const clock = createReadClock(time.now);
    clock.focus(12);
    time.advance(5);
    clock.focus(13);   // continuous: 13 becomes current, 12 stops
    time.advance(3);
    assert.equal(clock.seconds(12), 5);
    assert.equal(clock.seconds(13), 3);
    assert.equal(clock.current, 13);
    // Back to 12: its own clock carries on from where it was.
    clock.focus(12);
    time.advance(2);
    assert.equal(clock.seconds(12), 7);
    assert.equal(clock.seconds(13), 3);
});

test('hidden tab time is not counted', () => {
    const time = fakeTime();
    const clock = createReadClock(time.now);
    clock.focus(1);
    time.advance(2);
    clock.setVisible(false);
    time.advance(600);
    assert.equal(clock.seconds(1), 2);
    clock.setVisible(true);
    time.advance(3);
    assert.equal(clock.seconds(1), 5);
    // Repeated visibility events change nothing.
    clock.setVisible(true);
    time.advance(1);
    assert.equal(clock.seconds(1), 6);
});

test('a page opened in a hidden tab starts counting only once shown', () => {
    const time = fakeTime();
    const clock = createReadClock(time.now, false);
    clock.focus(1);
    time.advance(50);
    assert.equal(clock.seconds(1), 0);
    clock.setVisible(true);
    time.advance(4);
    assert.equal(clock.seconds(1), 4);
});

test('a chapter switched to while hidden starts its clock when the page is shown', () => {
    const time = fakeTime();
    const clock = createReadClock(time.now);
    clock.focus(1);
    clock.setVisible(false);
    clock.focus(2);
    time.advance(30);
    clock.setVisible(true);
    time.advance(1);
    assert.equal(clock.seconds(1), 0);
    assert.equal(clock.seconds(2), 1);
});
