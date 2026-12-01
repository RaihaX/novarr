// Pre-orders and "Use one in the library" on the Requests page (resources/js/requests-logic.js) — `yarn test:js`.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
    releaseDateLabel, unreleasedLine, looseTitle, audiobookChoices, preselectedAudiobook, audiobookApproveError,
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
