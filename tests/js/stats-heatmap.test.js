// The Stats page's activity heatmap (resources/js/stats-heatmap-logic.js) — `yarn test:js`.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { endScroll, clippedLabels } from '../../resources/js/stats-heatmap-logic.js';

test('the heatmap starts at its most recent weeks', () => {
    assert.equal(endScroll(810, 440), 370);
    assert.equal(endScroll(810, 1200), 0, 'a heatmap that fits does not scroll');
    assert.equal(endScroll(undefined, 440), 0);
});

test('a month label cut by the left edge is hidden, whole ones are kept', () => {
    const labels = [{ x: 30, width: 18 }, { x: 360, width: 20 }, { x: 420, width: 19 }];
    assert.deepEqual(clippedLabels(labels, 0), [false, false, false], 'nothing scrolled: all whole');
    assert.deepEqual(clippedLabels(labels, 370), [false, true, false], 'Mar at 360–380 shows only "r"');
    assert.deepEqual(clippedLabels(labels, 360), [false, false, false], 'a label starting at the edge is whole');
    assert.deepEqual(clippedLabels(labels, 385), [false, false, false], 'one wholly out of view is left alone');
    assert.deepEqual(clippedLabels([], 100), []);
});
