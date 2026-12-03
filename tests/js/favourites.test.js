// "Favourites" decisions (resources/js/favourite-logic.js) — `yarn test:js`.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { FAVOURITES, favouriteRequest, favouriteToast, favouriteLabel, favouriteTitle } from '../../resources/js/favourite-logic.js';
import { nameError, STARTERS, BUILT_IN_NAMES } from '../../resources/js/lists-logic.js';

test('the heart puts a series in with PUT and takes it out with DELETE', () => {
    assert.deepEqual(favouriteRequest(12, true), { method: 'PUT', url: '/api/v1/novels/12/favourite' });
    assert.deepEqual(favouriteRequest('12', false), { method: 'DELETE', url: '/api/v1/novels/12/favourite' });
});

test('no call for a missing or bad series id', () => {
    for (const bad of [undefined, null, '', 'abc', 0, -3, 1.5]) {
        assert.equal(favouriteRequest(bad, true), null, String(bad));
    }
});

test('labels say the state, a saved change says so in a toast', () => {
    assert.equal(FAVOURITES, 'Favourites');
    assert.equal(favouriteLabel(false), 'Favourite');
    assert.equal(favouriteLabel(true), 'In Favourites');
    assert.match(favouriteTitle(true), /remove/);
    assert.match(favouriteTitle(false), /^Add/);
    assert.equal(favouriteToast(true), 'Added to Favourites');
    assert.equal(favouriteToast(false), 'Removed from Favourites');
});

test('"Favourites" is reserved like "Want to read" and no longer a starter', () => {
    assert.deepEqual(BUILT_IN_NAMES, ['Want to read', 'Favourites']);
    assert.equal(nameError('Favourites'), '“Favourites” is already one of your lists.');
    assert.equal(nameError('  FAVOURITES '), '“Favourites” is already one of your lists.');
    assert.equal(nameError('Favourites 2'), null);
    assert.ok(!STARTERS.includes('Favourites'));
});
