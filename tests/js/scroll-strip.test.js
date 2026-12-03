// Sideways-scrolling link rows (resources/js/scroll-strip-logic.js), the Downloads tabs — `yarn test:js`.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { edgeFades, revealScroll, CURRENT_TAB } from '../../resources/js/scroll-strip-logic.js';

test('the current tab is a link marked as the page or a selected tab of a tablist', () => {
    assert.deepEqual(CURRENT_TAB.split(', '), ['[aria-current]', '[role="tab"][aria-selected="true"]']);
});

test('a strip that fits fades neither edge', () => {
    assert.deepEqual(edgeFades(0, 600, 600), { start: false, end: false });
    assert.deepEqual(edgeFades(0, 601, 600), { start: false, end: false }, 'a pixel of rounding is not more to see');
});

test('the edge with more past it fades', () => {
    assert.deepEqual(edgeFades(0, 900, 500), { start: false, end: true }, 'at the start: more at the end');
    assert.deepEqual(edgeFades(200, 900, 500), { start: true, end: true }, 'in the middle: both');
    assert.deepEqual(edgeFades(400, 900, 500), { start: true, end: false }, 'at the end');
    assert.deepEqual(edgeFades(399.4, 900, 500), { start: true, end: false }, 'a sub-pixel short of the end counts as the end');
    assert.deepEqual(edgeFades(undefined, 900, 500), { start: false, end: true }, 'no position yet: the start');
});

test('the current link is scrolled into view, with room for the fade', () => {
    // A 500 px strip, 900 px of links: the last tab (800–880) is shown whole.
    assert.equal(revealScroll(800, 80, 0, 500, 900), 400, 'clamped to the end');
    assert.equal(revealScroll(600, 80, 0, 500, 900), 204, 'its right edge plus the margin');
    assert.equal(revealScroll(100, 80, 300, 500, 900), 76, 'left of the view: its left edge minus the margin');
    assert.equal(revealScroll(10, 80, 300, 500, 900), 0, 'never below 0');
});

test('a link already in view leaves the strip where it is', () => {
    assert.equal(revealScroll(200, 80, 100, 500, 900), 100);
    assert.equal(revealScroll(0, 80, 0, 500, 500), 0, 'a strip that fits never scrolls');
});
