// Continuous reading's end bars (resources/js/reader/end-bar-logic.js) — run with `yarn test:js`.
import { test } from 'node:test';
import assert from 'node:assert/strict';

import { endBarIds } from '../../resources/js/reader/end-bar-logic.js';

test('one chapter loaded: no end bar, the full footer is under it', () => {
    assert.deepEqual(endBarIds([{ id: 3 }]), []);
});

test('every loaded chapter but the last shows its end bar', () => {
    assert.deepEqual(endBarIds([{ id: 3 }, { id: 4 }]), ['3']);
    assert.deepEqual(endBarIds([{ id: 3 }, { id: 4 }, { id: 5 }]), ['3', '4']);
});

test('ids come back as strings (they are matched against data attributes)', () => {
    assert.deepEqual(endBarIds([{ id: '12' }, { id: 13 }]), ['12']);
});

test('nothing loaded, or not a list: no end bars', () => {
    assert.deepEqual(endBarIds([]), []);
    assert.deepEqual(endBarIds(null), []);
    assert.deepEqual(endBarIds(undefined), []);
});
