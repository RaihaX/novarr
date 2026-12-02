// The requests page's tabs (resources/js/requests-logic.js) — `yarn test:js`.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { PAGE_TABS, chooseTab, tabBadge, tabUrl } from '../../resources/js/requests-logic.js';

test('the tabs are Find, My requests, To review, Find first', () => {
    assert.deepEqual(PAGE_TABS, ['find', 'mine', 'review']);
});

test('nothing asked: find', () => {
    assert.equal(chooseTab(), 'find');
    assert.equal(chooseTab({}), 'find');
    assert.equal(chooseTab({ reviewAvailable: false }), 'find');
    assert.equal(chooseTab({ reviewAvailable: true, pendingReview: 0 }), 'find');
});

test('rule 1: ?tab=find|mine wins over everything', () => {
    assert.equal(chooseTab({ tab: 'mine' }), 'mine');
    assert.equal(chooseTab({ tab: 'mine', medium: 'comic' }), 'mine', 'over a ?medium=');
    assert.equal(chooseTab({ tab: 'mine', reviewAvailable: true, pendingReview: 5 }), 'mine', 'over the owner\'s waiting requests');
    assert.equal(chooseTab({ tab: 'find', reviewAvailable: true, pendingReview: 5 }), 'find');
});

test('rule 1: ?tab=review once review is available; find while not known yet', () => {
    assert.equal(chooseTab({ tab: 'review', reviewAvailable: true }), 'review', 'even with nothing waiting');
    assert.equal(chooseTab({ tab: 'review', reviewAvailable: true, medium: 'book' }), 'review', 'over a ?medium=');
    assert.equal(chooseTab({ tab: 'review', reviewAvailable: null }), 'find', 'not known yet: find for now');
    assert.equal(chooseTab({ tab: 'review', reviewAvailable: null, medium: 'manga' }), 'find');
});

test('rule 1: ?tab=review without review, or an unknown tab, falls through', () => {
    assert.equal(chooseTab({ tab: 'review', reviewAvailable: false }), 'find');
    assert.equal(chooseTab({ tab: 'nope', reviewAvailable: true, pendingReview: 2 }), 'review', 'unknown: on to rule 3');
    assert.equal(chooseTab({ tab: 'nope', medium: 'book', reviewAvailable: true, pendingReview: 2 }), 'find', 'unknown: on to rule 2');
    assert.equal(chooseTab({ tab: '', reviewAvailable: true, pendingReview: 1 }), 'review');
});

test('rule 2: a ?medium= means find, over the owner\'s waiting requests', () => {
    assert.equal(chooseTab({ medium: 'comic', reviewAvailable: true, pendingReview: 3 }), 'find');
    assert.equal(chooseTab({ medium: '', reviewAvailable: true, pendingReview: 3 }), 'review', 'an empty ?medium= is none');
    assert.equal(chooseTab({ medium: '  ', reviewAvailable: true, pendingReview: 3 }), 'review');
});

test('rule 3: the owner with requests waiting gets review', () => {
    assert.equal(chooseTab({ reviewAvailable: true, pendingReview: 1 }), 'review');
    assert.equal(chooseTab({ reviewAvailable: true, pendingReview: '4' }), 'review');
    assert.equal(chooseTab({ reviewAvailable: null, pendingReview: 4 }), 'find', 'not known to be available');
    assert.equal(chooseTab({ reviewAvailable: false, pendingReview: 4 }), 'find');
});

test('the reader already chose: keep what is on screen (null)', () => {
    assert.equal(chooseTab({ interacted: true, reviewAvailable: true, pendingReview: 3 }), null);
    assert.equal(chooseTab({ interacted: true, tab: 'review', reviewAvailable: true }), null);
    assert.equal(chooseTab({ interacted: true, tab: 'mine' }), null);
});

test('a tab badge: the number, and the tab\'s name in words', () => {
    assert.deepEqual(tabBadge('review', 3), { badge: '3', label: 'To review, 3 waiting' });
    assert.deepEqual(tabBadge('review', 1), { badge: '1', label: 'To review, 1 waiting' });
    assert.deepEqual(tabBadge('mine', 2), { badge: '2', label: 'My requests, 2 in progress' });
    assert.deepEqual(tabBadge('mine', 0), { badge: '', label: 'My requests' });
    assert.deepEqual(tabBadge('review', null), { badge: '', label: 'To review' });
    assert.deepEqual(tabBadge('review', -2), { badge: '', label: 'To review' });
    assert.deepEqual(tabBadge('find', 7), { badge: '', label: 'Find' }, 'Find has no badge');
});

test('a tab\'s URL: ?tab= set, find removes it, other parameters kept', () => {
    assert.equal(tabUrl('https://n.test/requests', 'mine'), 'https://n.test/requests?tab=mine');
    assert.equal(tabUrl('https://n.test/requests?medium=comic', 'review'), 'https://n.test/requests?medium=comic&tab=review');
    assert.equal(tabUrl('https://n.test/requests?tab=mine&medium=comic', 'find'), 'https://n.test/requests?medium=comic');
    assert.equal(tabUrl('https://n.test/requests?tab=mine', 'review'), 'https://n.test/requests?tab=review');
    assert.equal(tabUrl('https://n.test/requests?tab=mine#x', 'find'), 'https://n.test/requests#x');
    assert.equal(tabUrl('https://n.test/requests?tab=mine', 'bogus'), 'https://n.test/requests');
});
