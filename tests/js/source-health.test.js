// Health → Sources on a narrow screen (resources/js/source-health-logic.js) — `yarn test:js`.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { isNarrow, layoutFor, NARROW_BELOW } from '../../resources/js/source-health-logic.js';

test('the phone layout is below 768 px, as the stylesheet', () => {
    assert.equal(NARROW_BELOW, 768);
    assert.equal(isNarrow(500), true);
    assert.equal(isNarrow(767), true);
    assert.equal(isNarrow(768), false);
    assert.equal(isNarrow(1280), false);
    assert.equal(isNarrow(undefined), true, 'no width known: the phone layout, which works everywhere');
});

test('a phone: one line per source, the healthy ones folded', () => {
    assert.deepEqual(layoutFor(500), { collapsible: true, foldOpen: false });
});

test('a wide screen: every row in full, the healthy group open', () => {
    assert.deepEqual(layoutFor(1280), { collapsible: false, foldOpen: true });
});
