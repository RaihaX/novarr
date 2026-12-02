// A page's tabs (resources/js/page-tabs-logic.js), shared by Requests and Manage audiobooks — `yarn test:js`.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { tabUrlFor, tabKeyTarget } from '../../resources/js/page-tabs-logic.js';

const MANAGE = ['inbox', 'asked', 'find'];

test('a tab\'s URL: ?tab= set, the first (default) removes it, other parameters and the hash kept', () => {
    assert.equal(tabUrlFor('https://n.test/audiobooks/manage', 'asked', MANAGE), 'https://n.test/audiobooks/manage?tab=asked');
    assert.equal(tabUrlFor('https://n.test/audiobooks/manage?tab=asked', 'inbox', MANAGE), 'https://n.test/audiobooks/manage');
    assert.equal(tabUrlFor('https://n.test/audiobooks/manage?request=4#audiobookSearch', 'find', MANAGE), 'https://n.test/audiobooks/manage?request=4&tab=find#audiobookSearch');
    assert.equal(tabUrlFor('https://n.test/audiobooks/manage?tab=find', 'bogus', MANAGE), 'https://n.test/audiobooks/manage', 'an unknown key: the default');
    assert.equal(tabUrlFor('https://n.test/x?tab=a', 'a', []), 'https://n.test/x', 'no keys: never a ?tab=');
});

test('a key press moves along the shown tabs, wrapping round', () => {
    assert.equal(tabKeyTarget('ArrowRight', 0, 3), 1);
    assert.equal(tabKeyTarget('ArrowRight', 2, 3), 0);
    assert.equal(tabKeyTarget('ArrowLeft', 0, 3), 2);
    assert.equal(tabKeyTarget('ArrowLeft', 2, 3), 1);
    assert.equal(tabKeyTarget('Home', 2, 3), 0);
    assert.equal(tabKeyTarget('End', 0, 3), 2);
    assert.equal(tabKeyTarget('ArrowRight', 0, 1), 0, 'one tab: stays');
});

test('any other key, or no focused tab, is left alone', () => {
    assert.equal(tabKeyTarget('Enter', 0, 3), null);
    assert.equal(tabKeyTarget('ArrowDown', 1, 3), null);
    assert.equal(tabKeyTarget('ArrowRight', -1, 3), null, 'focus not on a tab');
    assert.equal(tabKeyTarget('ArrowRight', 3, 3), null);
    assert.equal(tabKeyTarget('Home', 0, 0), null);
});
