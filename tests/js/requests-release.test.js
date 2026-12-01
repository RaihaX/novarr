// Titles not out yet ("Coming soon") and "Use one in the library" on the Requests page (resources/js/requests-logic.js) — `yarn test:js`.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
    releaseDateLabel, unreleasedLine, looseTitle, audiobookChoices, preselectedAudiobook, audiobookApproveError,
    MINE_FILTERS, isComingSoon, inMineFilter, mineCounts, mineFilterLabel, mineView, soonestFirst, visibleMineFilters,
    defaultMineFilter, mineEmptyLine, comingSoonNote, withComingSoon, formatOutcome, reviewGroups,
    releaseDateSummary, canUseCatalogueDate, releaseDateBody, releaseDateSaved, pendingUsedLine, showsReviewLink,
} from '../../resources/js/requests-logic.js';

test('a release day reads as the page writes a day', () => {
    assert.equal(releaseDateLabel('2027-03-12'), '12 Mar 2027');
    assert.equal(releaseDateLabel('2026-12-01'), '1 Dec 2026');
    assert.equal(releaseDateLabel('2027-01-31'), '31 Jan 2027');
    for (const bad of [null, undefined, '', '2027', '2027-03', '2027-13-01', '2027-00-10', '12/03/2027', '2027-03-12T00:00:00Z']) {
        assert.equal(releaseDateLabel(bad), '', String(bad));
    }
});

test('only an unreleased request has the "Not out yet" badge', () => {
    assert.equal(unreleasedLine({ status: 'pending', unreleased: true, release_date: '2027-03-12' }), 'Not out yet · out 12 Mar 2027');
    assert.equal(unreleasedLine({ status: 'pending', unreleased: true, release_date: null }), 'Not out yet', 'a date the page cannot read');
    assert.equal(unreleasedLine({ status: 'pending', unreleased: false, release_date: '2026-01-02' }), '', 'out already');
    assert.equal(unreleasedLine({ status: 'available', unreleased: false, release_date: '2027-03-12' }), '', 'decided: the server says not unreleased');
    assert.equal(unreleasedLine({ status: 'pending' }), '', 'an older server: no keys');
    assert.equal(unreleasedLine(null), '');
});

test('titles are compared loosely', () => {
    assert.equal(looseTitle('The Quiet Orchard (Unabridged)'), 'the quiet orchard');
    assert.equal(looseTitle('Ça & Là: Été'), 'ca la ete');
    assert.equal(looseTitle(null), '');
});

test('the audiobooks of the request title come first, with their author and whether they are matched', () => {
    const answer = [
        { id: 3, title: 'Orchard Days', author: 'Bo Lark', novel_id: null },
        { id: 7, title: 'The Quiet Orchard', author: 'Ada Wren', novel_id: 12 },
        { id: 9, title: 'The quiet orchard [Unabridged]', author: null, novel_id: null },
        { id: null, title: 'broken' },
    ];
    const choices = audiobookChoices(answer, { title: 'The Quiet Orchard' });
    assert.deepEqual(choices.map((c) => c.id), [7, 9, 3], 'same title first, then the API order');
    assert.deepEqual(choices[0], { id: 7, title: 'The Quiet Orchard', author: 'Ada Wren', matched: true, detail: 'Ada Wren · matched to a book', suggested: true });
    assert.deepEqual([choices[1].detail, choices[1].suggested], ['not matched to a book', true]);
    assert.deepEqual([choices[2].detail, choices[2].suggested], ['Bo Lark · not matched to a book', false]);
    assert.equal(preselectedAudiobook(choices), 7, 'the first of the same title is checked');
    assert.equal(preselectedAudiobook(audiobookChoices([answer[0]], { title: 'The Quiet Orchard' })), null, 'none of the title: the owner picks');
    assert.deepEqual(audiobookChoices(null, { title: 'x' }), []);
});

test('an approve that failed says why in the dialog', () => {
    assert.deepEqual(audiobookApproveError(422, { code: 'unknown_audiobook', message: 'That audiobook is not in the library.' }),
        { text: 'That audiobook is not in the library.', reload: false });
    assert.deepEqual(audiobookApproveError(422, { code: 'unknown_audiobook' }).reload, false);
    assert.deepEqual(audiobookApproveError(409, { code: 'not_pending', message: 'Only a pending request can be approved.' }),
        { text: 'Only a pending request can be approved.', reload: true });
    assert.equal(audiobookApproveError(404, {}).reload, true, 'gone: the list is loaded again');
    assert.deepEqual(audiobookApproveError(503, { code: 'busy', message: 'Try again in a moment.' }), { text: 'Try again in a moment.', reload: false });
    assert.equal(audiobookApproveError(500, null).text, 'The request was not approved.');
});

// ---- Coming soon -------------------------------------------------------------------

const SOON = [
    { id: 1, status: 'pending', unreleased: false, release_date: null, title: 'Out Now' },
    { id: 2, status: 'pending', unreleased: true, release_date: '2027-06-01', title: 'Summer' },
    { id: 3, status: 'approved', unreleased: false, release_date: '2026-01-01', title: 'Downloading' },
    { id: 4, status: 'pending', unreleased: true, release_date: '2027-03-12', title: 'Spring' },
    { id: 5, status: 'available', unreleased: false, title: 'Here' },
    { id: 6, status: 'pending', unreleased: true, release_date: '2027-03-12', title: 'Spring Too' },
    { id: 7, status: 'pending', unreleased: true, release_date: null, title: 'Someday' },
];

test('a request not out yet is under Coming soon, not In progress', () => {
    assert.deepEqual(SOON.map(isComingSoon), [false, true, false, true, false, true, true]);
    assert.equal(isComingSoon({ status: 'declined', unreleased: true }), false, 'only a pending one');
    assert.equal(isComingSoon({ status: 'pending' }), false, 'an older server: no keys');
    assert.equal(isComingSoon(null), false);
    assert.deepEqual(SOON.filter((r) => inMineFilter(r, 'active')).map((r) => r.id), [1, 3]);
    assert.deepEqual(SOON.filter((r) => inMineFilter(r, 'soon')).map((r) => r.id), [2, 4, 6, 7]);
    assert.deepEqual(SOON.filter((r) => inMineFilter(r, 'all')).map((r) => r.id), [1, 2, 3, 4, 5, 6, 7], 'All is unchanged');
    assert.deepEqual(mineCounts(SOON), { active: 2, soon: 4, waiting: 5, approved: 1, ready: 1, declined: 0, all: 7 });
    assert.equal(mineFilterLabel('soon', mineCounts(SOON)), 'Coming soon (4)');
    assert.deepEqual(MINE_FILTERS.slice(0, 2), [{ id: 'active', label: 'In progress' }, { id: 'soon', label: 'Coming soon' }]);
});

test('Coming soon lists the soonest release first, the API order between equals', () => {
    assert.deepEqual(mineView(SOON, 'soon').items.map((r) => r.id), [4, 6, 2, 7], 'no readable date last');
    assert.deepEqual(mineView(SOON, 'all').items.map((r) => r.id), [1, 2, 3, 4, 5, 6, 7], 'All keeps the API order');
    assert.deepEqual(soonestFirst([{ id: 'a', release_date: 'soon' }, { id: 'b', release_date: '2027-01-02' }]).map((r) => r.id), ['b', 'a']);
    assert.deepEqual(soonestFirst(null), []);
});

test('the Coming soon button shows only when it holds something or is chosen', () => {
    const ids = (counts, selected) => visibleMineFilters(counts, selected).map((f) => f.id);
    assert.deepEqual(ids(mineCounts(SOON), 'active'), ['active', 'soon', 'ready', 'declined', 'all']);
    assert.deepEqual(ids(mineCounts([SOON[0]]), 'active'), ['active', 'ready', 'declined', 'all']);
    assert.deepEqual(ids(mineCounts([SOON[0]]), 'soon'), ['active', 'soon', 'ready', 'declined', 'all'], 'kept while chosen');
    assert.deepEqual(ids(null, null), ['active', 'ready', 'declined', 'all']);
});

test('the filter opens on in progress, else ready, else coming soon, else all', () => {
    assert.equal(defaultMineFilter(mineCounts(SOON)), 'active');
    assert.equal(defaultMineFilter(mineCounts([SOON[1], SOON[4]])), 'ready');
    assert.equal(defaultMineFilter(mineCounts([SOON[1], SOON[3]])), 'soon', 'only titles not out yet');
    assert.equal(defaultMineFilter(mineCounts([{ id: 9, status: 'declined' }])), 'all');
});

test('the empty lines point at Coming soon', () => {
    assert.equal(mineEmptyLine('soon', mineCounts([SOON[0]])).title, 'Nothing coming soon.');
    assert.match(mineEmptyLine('active', mineCounts([SOON[1]])).body, /Coming soon/);
    assert.match(mineEmptyLine('active', mineCounts([SOON[1], SOON[4]])).body, /Ready to read/, 'ready first');
});

test('a request just made that is not out yet says so', () => {
    assert.equal(comingSoonNote({ unreleased: true, release_date: '2027-03-12' }),
        'It isn’t out yet (out 12 Mar 2027), so it’s under Coming soon and will be looked for from that day.');
    assert.equal(comingSoonNote({ unreleased: true, release_date: null }),
        'It isn’t out yet, so it’s under Coming soon and will be looked for from its release day.');
    assert.equal(comingSoonNote({ unreleased: true, release_date: '2027-03-12' }, { both: true }),
        'They aren’t out yet (out 12 Mar 2027), so they’re under Coming soon and will be looked for from that day.');
    assert.equal(comingSoonNote({ unreleased: false, release_date: '2026-01-01' }), '');
    assert.equal(comingSoonNote(null), '');
    assert.equal(withComingSoon('Requested “X”.', { unreleased: true, release_date: '2027-03-12' }),
        'Requested “X”. It isn’t out yet (out 12 Mar 2027), so it’s under Coming soon and will be looked for from that day.');
    assert.equal(withComingSoon('Requested “X”.', { unreleased: false }), 'Requested “X”.');
    assert.equal(withComingSoon('Requested “X”.', undefined), 'Requested “X”.');
});

test('the book and audiobook message carries the Coming soon line once', () => {
    const ahead = { unreleased: true, release_date: '2027-03-12' };
    assert.deepEqual(formatOutcome('Dune', [{ format: 'ebook', ok: true, request: ahead }, { format: 'audiobook', ok: true, request: ahead }]), {
        text: 'Requested the book and the audiobook of “Dune”. They aren’t out yet (out 12 Mar 2027), so they’re under Coming soon and will be looked for from that day.',
        tone: 'success',
    });
    assert.deepEqual(formatOutcome('Dune', [{ format: 'ebook', ok: true, request: ahead }, { format: 'audiobook', ok: false, message: 'Too many requests.' }]), {
        text: 'Requested the book of “Dune”. It isn’t out yet (out 12 Mar 2027), so it’s under Coming soon and will be looked for from that day. The audiobook: Too many requests.',
        tone: 'warning',
    });
    assert.equal(formatOutcome('Dune', [{ format: 'ebook', ok: true, request: { unreleased: false } }]).text, 'Requested the book of “Dune”.');
    assert.match(formatOutcome('Dune', [{ format: 'ebook', ok: true, joined: true, request: ahead }]).text, /^You joined the request for the book of “Dune”\. It isn’t out yet/);
});

test('the review list keeps the queue and puts what is not out yet under Coming soon', () => {
    const { queue, soon } = reviewGroups(SOON);
    assert.deepEqual(queue.map((r) => r.id), [1, 3, 5], 'the given order');
    assert.deepEqual(soon.map((r) => r.id), [4, 6, 2, 7], 'soonest first');
    assert.deepEqual(reviewGroups(null), { queue: [], soon: [] });
});

test('the release date dialog: what it says, offers and sends', () => {
    assert.equal(releaseDateSummary({ release_date: '2027-03-12', release_date_by_owner: true }), 'Out 12 Mar 2027, set by you.');
    assert.equal(releaseDateSummary({ release_date: '2027-03-12', release_date_by_owner: false }), 'Out 12 Mar 2027, from the catalogue.');
    assert.equal(releaseDateSummary({ release_date: null, release_date_by_owner: true }), 'You said it’s out.');
    assert.equal(releaseDateSummary({ release_date: null }), 'No release date known: it’s treated as out.');
    assert.equal(releaseDateSummary(null), '');

    assert.equal(canUseCatalogueDate({ release_date_by_owner: true }), true);
    assert.equal(canUseCatalogueDate({ release_date_by_owner: false }), false);
    assert.equal(canUseCatalogueDate({}), false, 'an older server');

    assert.deepEqual(releaseDateBody('save', '2027-03-12'), { body: { release_date: '2027-03-12' } });
    assert.deepEqual(releaseDateBody('save', ' 2026-01-05 '), { body: { release_date: '2026-01-05' } }, 'a day gone by is allowed');
    for (const bad of ['', null, '2027-3-12', '12/03/2027', '2027-13-01']) {
        assert.deepEqual(releaseDateBody('save', bad), { error: 'Choose the day it comes out.' }, String(bad));
    }
    assert.deepEqual(releaseDateBody('out'), { body: { release_date: null } });
    assert.deepEqual(releaseDateBody('automatic', '2027-03-12'), { body: { automatic: true } });
});

test('the toast after a release date change', () => {
    const req = (extra) => ({ title: 'Dune', status: 'pending', ...extra });
    assert.equal(releaseDateSaved('save', req({ unreleased: true, release_date: '2027-03-12' })), '“Dune” is under Coming soon until 12 Mar 2027.');
    assert.equal(releaseDateSaved('save', req({ unreleased: false, release_date: '2026-11-01' })), '“Dune” came out on 1 Nov 2026: it’s in the queue.');
    assert.equal(releaseDateSaved('out', req({ unreleased: false, release_date: null })), '“Dune” is marked as out.');
    assert.equal(releaseDateSaved('automatic', req({ unreleased: true, release_date: '2027-03-12' })), '“Dune” goes by the catalogue’s date again: under Coming soon until 12 Mar 2027.');
    assert.equal(releaseDateSaved('automatic', req({ unreleased: false, release_date: null })), '“Dune” goes by the catalogue’s date again.');
});

test('Coming soon requests are left out of the pending limit line', () => {
    const mine = [
        { status: 'pending', medium: 'novel', mine: 'requester', unreleased: false },
        { status: 'pending', medium: 'audiobook', mine: 'requester', unreleased: true, release_date: '2027-03-12' },
        { status: 'pending', medium: 'comic', mine: 'requester', unreleased: true, release_date: '2027-04-01' },
        { status: 'pending', medium: 'manga', mine: 'requester' }, // an older server: no unreleased key
        { status: 'pending', medium: 'novel', mine: 'follower', unreleased: false },
        { status: 'approved', medium: 'novel', mine: 'requester', unreleased: false },
    ];
    assert.equal(pendingUsedLine(mine, 2), '2 of 2 pending requests used', 'the two Coming soon do not count');
    // Its day comes: the server answers unreleased false, and it counts again.
    const out = mine.map((r) => (r.medium === 'audiobook' ? { ...r, unreleased: false } : r));
    assert.equal(pendingUsedLine(out, 5), '3 of 5 pending requests used');
    assert.equal(pendingUsedLine(mine.filter((r) => r.unreleased), 1), '0 of 1 pending request used', 'only Coming soon: none used');
    assert.equal(pendingUsedLine(mine, null), '', 'the admin has no limit');
});

test('the owner has no "Find the audiobook" for a Coming soon audiobook request, but keeps the ePub upload', () => {
    const audiobook = { status: 'pending', medium: 'audiobook', review_url: '/audiobooks/manage?request=7', unreleased: false };
    assert.equal(showsReviewLink(audiobook), true);
    assert.equal(showsReviewLink({ ...audiobook, unreleased: true, release_date: '2027-03-12' }), false);
    const book = { status: 'pending', medium: 'book', wanted: true, review_url: '/books/review/8', unreleased: true };
    assert.equal(showsReviewLink(book), true, 'fulfilling it by hand is never held');
    assert.equal(showsReviewLink({ ...book, review_url: null }), false);
    assert.equal(showsReviewLink(null), false);
});
