// Discover's Audiobooks kind (resources/js/discover-audiobooks-logic.js) — `yarn test:js`.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
    MIN_QUERY, listUrl, runtimeLabel, narratorLine, dayLabel, metaLine, seriesLine, todayYmd,
    cardAction, afterGet, freshItems, statusLine,
} from '../../resources/js/discover-audiobooks-logic.js';

const EP = '/novels/discover/audiobooks';

test('listUrl asks for a list and genre, or a search (which leaves both out), and pages past the first', () => {
    assert.equal(listUrl(EP), `${EP}?list=bestsellers`);
    assert.equal(listUrl(EP, { list: 'upcoming', category: '18580606011', page: 2 }), `${EP}?list=upcoming&category=18580606011&page=2`);
    assert.equal(listUrl(EP, { list: 'upcoming', category: '18580606011', q: '  the   way of kings ' }), `${EP}?q=the+way+of+kings`);
    assert.equal(listUrl(EP, { list: 'upcoming', q: 'a' }), `${EP}?list=upcoming`, `fewer than ${MIN_QUERY} characters is no search`);
    assert.equal(listUrl(EP, { page: 'junk' }), `${EP}?list=bestsellers`);
    assert.equal(listUrl(EP, { list: '', page: 1 }), `${EP}?list=bestsellers`);
});

test('runtimeLabel and narratorLine read as people say them', () => {
    assert.equal(runtimeLabel(742), '12 h 22 min');
    assert.equal(runtimeLabel(45), '45 min');
    assert.equal(runtimeLabel(180), '3 h');
    assert.equal(runtimeLabel(null), '');
    assert.equal(runtimeLabel(0), '');
    assert.equal(narratorLine(['Michael Kramer']), 'Read by Michael Kramer');
    assert.equal(narratorLine(['Michael Kramer', 'Kate Reading']), 'Read by Michael Kramer and Kate Reading');
    assert.equal(narratorLine(['A', 'B', 'C', 'D', 'E']), 'Read by A, B and 3 more');
    assert.equal(narratorLine([' ', null]), '');
    assert.equal(narratorLine(undefined), '');
});

test('metaLine gives the year, or the day a title not out yet comes out', () => {
    const item = { narrators: ['Kate Reading'], runtime_min: 600, year: 2026, release_date: '2026-11-01' };
    assert.equal(metaLine(item, '2026-12-03'), 'Read by Kate Reading · 10 h · 2026');
    const preorder = { ...item, year: 2027, release_date: '2027-01-12' };
    assert.equal(metaLine(preorder, '2026-12-03'), 'Read by Kate Reading · 10 h · Out 12 Jan 2027');
    assert.equal(metaLine({}, '2026-12-03'), '');
    assert.equal(dayLabel('2027-01-12'), '12 Jan 2027');
    assert.equal(dayLabel('soon'), '');
});

test('seriesLine names the series and the book in it', () => {
    assert.equal(seriesLine({ series: 'The Stormlight Archive', series_index: 3 }), 'The Stormlight Archive, book 3');
    assert.equal(seriesLine({ series: 'Mistborn', series_index: null }), 'Mistborn');
    assert.equal(seriesLine({ series: '' }), '');
    assert.equal(seriesLine(null), '');
});

test('todayYmd is the local calendar day', () => {
    assert.equal(todayYmd(new Date(2026, 0, 5, 23, 30)), '2026-01-05');
});

test('cardAction: in the library opens it, requested is done, otherwise Get audiobook', () => {
    assert.deepEqual(cardAction({ in_library: true, audiobook_url: '/audiobooks/4' }), { kind: 'open', label: 'In the library', href: '/audiobooks/4' });
    assert.deepEqual(cardAction({ in_library: true }), { kind: 'done', label: 'In the library' });
    assert.deepEqual(cardAction({ requested: { status: 'pending', by_me: false } }), { kind: 'done', label: 'Requested' });
    assert.deepEqual(cardAction({ in_library: false, requested: null }), { kind: 'get', label: 'Get audiobook' });
});

test('afterGet marks the card from the answer, and leaves other refusals to their message', () => {
    assert.deepEqual(afterGet(201, { request: { status: 'pending' } }), { requested: { status: 'pending', by_me: true } });
    assert.deepEqual(afterGet(200, {}), { requested: { status: 'pending', by_me: true } });
    assert.deepEqual(afterGet(409, { code: 'in_library', audiobook_url: '/audiobooks/9' }), { in_library: true, audiobook_url: '/audiobooks/9' });
    assert.deepEqual(afterGet(409, { code: 'already_requested', status: 'approved', by_me: true }), { requested: { status: 'approved', by_me: true } });
    assert.equal(afterGet(429, { code: 'pending_limit' }), null);
    assert.equal(afterGet(502, null), null);
    assert.equal(afterGet(0, undefined), null);
});

test('freshItems drops ASINs already shown and items without one', () => {
    const seen = new Set(['B000000001']);
    const fresh = freshItems([{ asin: 'B000000001' }, { asin: 'B000000002' }, { asin: 'B000000002' }, { title: 'none' }, null], seen);
    assert.deepEqual(fresh.map((i) => i.asin), ['B000000002']);
    assert.deepEqual([...seen], ['B000000001', 'B000000002']);
    assert.deepEqual(freshItems(undefined, seen), []);
});

test('statusLine says what is listed and how many', () => {
    assert.equal(statusLine({ count: 30, listName: 'Bestsellers' }), 'Bestsellers: 30 audiobooks');
    assert.equal(statusLine({ count: 1, listName: 'New & coming soon', genreName: 'Romance' }), 'New & coming soon in Romance: 1 audiobook');
    assert.equal(statusLine({ count: 0, listName: 'Bestsellers', genreName: 'History' }), 'Bestsellers in History: nothing right now');
    assert.equal(statusLine({ count: 12, q: 'dune' }), '12 audiobooks for “dune”');
    assert.equal(statusLine({ count: 0, q: 'zzz' }), 'No audiobooks for “zzz”');
    assert.equal(statusLine({ count: 28, listName: 'Bestsellers', left: 2 }), 'Bestsellers: 28 audiobooks (2 in another language or podcasts left out)');
});
