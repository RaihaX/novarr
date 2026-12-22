// Which cached copies go when the account changes (resources/js/account-caches-logic.js) — `yarn test:js`.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { accountCachePlan } from '../../resources/js/account-caches-logic.js';

const plan = (signed, reader, remembered) => accountCachePlan({ signed, reader, remembered });

test('pressing Sign out clears everything and forgets the reader', () => {
    assert.deepEqual(plan('out', null, '7'), { pages: true, downloads: true, remember: null });
    assert.deepEqual(plan('out', null, null), { pages: true, downloads: true, remember: null });
});

test('an expired session clears the pages and keeps the downloads, still that reader\'s', () => {
    assert.deepEqual(plan('none', null, '7'), { pages: true, downloads: false, remember: '7' });
});

test('the same reader signing back in keeps their downloads', () => {
    assert.deepEqual(plan('in', '7', '7'), { pages: true, downloads: false, remember: '7' });
    assert.deepEqual(plan(null, '7', '7'), { pages: false, downloads: false, remember: '7' });
});

test('a different reader signing in clears the downloads, with or without the "just signed in" mark', () => {
    assert.deepEqual(plan('in', '9', '7'), { pages: true, downloads: true, remember: '9' });
    assert.deepEqual(plan(null, '9', '7'), { pages: true, downloads: true, remember: '9' });
});

test('no remembered reader yet: the current one takes over what is there', () => {
    assert.deepEqual(plan(null, '7', null), { pages: false, downloads: false, remember: '7' });
    assert.deepEqual(plan('in', '7', null), { pages: true, downloads: false, remember: '7' });
});

test('a page nobody is signed in to, without a mark, changes nothing', () => {
    assert.deepEqual(plan(null, null, '7'), { pages: false, downloads: false, remember: '7' });
});
