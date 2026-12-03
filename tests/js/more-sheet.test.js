// The phone More sheet's collapsible groups (resources/js/more-sheet-logic.js) — `yarn test:js`.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { GROUPS_KEY, parseGroupState, groupStartsOpen, withGroupState } from '../../resources/js/more-sheet-logic.js';

test('the stored state: booleans kept, anything else ignored', () => {
    assert.equal(GROUPS_KEY, 'novarr_more_groups');
    assert.deepEqual(parseGroupState('{"manage":true,"system":false}'), { manage: true, system: false });
    assert.deepEqual(parseGroupState('{"manage":"yes","system":1,"x":true}'), { x: true });
    assert.deepEqual(parseGroupState(null), {});
    assert.deepEqual(parseGroupState(''), {});
    assert.deepEqual(parseGroupState('not json'), {});
    assert.deepEqual(parseGroupState('[true]'), {});
    assert.deepEqual(parseGroupState('null'), {});
});

test('groups start closed unless remembered open or holding the current page', () => {
    assert.equal(groupStartsOpen('manage', false, {}), false, 'nothing remembered: closed');
    assert.equal(groupStartsOpen('manage', false, { manage: true }), true);
    assert.equal(groupStartsOpen('manage', false, { system: true }), false);
    assert.equal(groupStartsOpen('system', true, {}), true, 'the current page\'s group');
    assert.equal(groupStartsOpen('system', true, { system: false }), true, 'even when it was left closed');
    assert.equal(groupStartsOpen('system', false, null), false);
});

test('opening or closing one group keeps the others', () => {
    assert.deepEqual(withGroupState({ manage: true }, 'system', true), { manage: true, system: true });
    assert.deepEqual(withGroupState({ manage: true }, 'manage', false), { manage: false });
    assert.deepEqual(withGroupState(null, 'manage', 1), { manage: true });
    const before = { manage: true };
    withGroupState(before, 'manage', false);
    assert.deepEqual(before, { manage: true }, 'not changed in place');
});
