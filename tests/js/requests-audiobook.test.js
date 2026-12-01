// Asking for a book's audiobook on the Requests page (resources/js/requests-logic.js) — `yarn test:js`.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
    requestBody, formatChoices, chosenFormats, audiobookAction, formatOutcome, openLink, reviewLabel, pendingUsedLine,
} from '../../resources/js/requests-logic.js';

const book = (extra = {}) => ({
    medium: 'book', title: 'Dune', in_library: false, novel_id: null, requested: null,
    audiobook: { in_library: false, audiobook_id: null, requested: null }, ...extra,
});

test('the request body adds format only for the audiobook', () => {
    assert.deepEqual(requestBody({ type: 'search', searchId: 's1' }, 'k1', '', 'ebook'), { search_id: 's1', key: 'k1' }, 'the book: as before');
    assert.deepEqual(requestBody({ type: 'search', searchId: 's1' }, 'k1', 'hi', 'audiobook'), { search_id: 's1', key: 'k1', note: 'hi', format: 'audiobook' });
    assert.deepEqual(requestBody({ type: 'shelf', medium: 'book', list: 'popular', page: 2 }, 'k', '', 'audiobook'),
        { medium: 'book', list: 'popular', page: 2, key: 'k', format: 'audiobook' });
});

test('only a book has the choice, and only when the server offers audiobooks', () => {
    assert.equal(formatChoices(book(), false), null);
    assert.equal(formatChoices({ ...book(), medium: 'manga' }, true), null);
    assert.equal(formatChoices(null, true), null);
    assert.deepEqual(formatChoices(book(), true), [
        { format: 'ebook', label: 'Book', disabled: false, why: '', checked: true },
        { format: 'audiobook', label: 'Audiobook', disabled: false, why: '', checked: false },
    ], 'the book by default');
});

test('a choice that cannot be asked for is disabled with why', () => {
    const inLibrary = formatChoices(book({ in_library: true, novel_id: 4 }), true);
    assert.deepEqual([inLibrary[0].disabled, inLibrary[0].why, inLibrary[1].checked], [true, 'In the library', true], 'the audiobook is checked instead');
    const mine = formatChoices(book({ audiobook: { in_library: false, audiobook_id: null, requested: { status: 'pending', by_me: true } } }), true);
    assert.deepEqual([mine[1].disabled, mine[1].why, mine[0].checked], [true, 'You asked for this', true]);
    const late = formatChoices(book({ requested: { status: 'available', by_me: false } }), true);
    assert.deepEqual([late[0].disabled, late[0].why], [true, 'Requested']);
    const join = formatChoices(book({ requested: { status: 'pending', by_me: false } }), true);
    assert.equal(join[0].disabled, false, 'someone else’s open request is joined ("Me too")');
    const audioHere = formatChoices(book({ audiobook: { in_library: true, audiobook_id: 9, requested: null } }), true);
    assert.deepEqual([audioHere[1].disabled, audioHere[1].why], [true, 'In the library']);
    const none = formatChoices(book({ in_library: true, audiobook: { in_library: true, audiobook_id: 9, requested: null } }), true);
    assert.equal(none.some((c) => c.checked), false, 'nothing to check');
});

test('the formats sent are the enabled checked ones, the book first', () => {
    const choices = formatChoices(book(), true);
    assert.deepEqual(chosenFormats(choices, ['audiobook', 'ebook']), ['ebook', 'audiobook']);
    assert.deepEqual(chosenFormats(choices, ['audiobook']), ['audiobook']);
    assert.deepEqual(chosenFormats(choices, []), []);
    const inLibrary = formatChoices(book({ in_library: true, novel_id: 4 }), true);
    assert.deepEqual(chosenFormats(inLibrary, ['ebook', 'audiobook']), ['audiobook'], 'a disabled box is never sent');
});

test('a book in the library or requested still offers its audiobook, quietly', () => {
    assert.equal(audiobookAction(book(), true), null, 'a requestable book: the dialog offers both');
    assert.deepEqual(audiobookAction(book({ in_library: true, novel_id: 4 }), true), { kind: 'audiobook', label: 'Ask for the audiobook' });
    assert.deepEqual(audiobookAction(book({ requested: { status: 'pending', by_me: true } }), true), { kind: 'audiobook', label: 'Ask for the audiobook' });
    assert.equal(audiobookAction(book({ in_library: true, novel_id: 4, audiobook: { in_library: true, audiobook_id: 9, requested: null } }), true), null);
    assert.equal(audiobookAction(book({ in_library: true, novel_id: 4, audiobook: { in_library: false, audiobook_id: null, requested: { status: 'pending', by_me: true } } }), true), null);
    assert.equal(audiobookAction(book({ in_library: true, novel_id: 4 }), false), null, 'audiobooks off');
    assert.equal(audiobookAction({ ...book({ in_library: true, novel_id: 4 }), medium: 'manga' }, true), null);
});

test('one message for both requests', () => {
    assert.deepEqual(formatOutcome('Dune', [{ format: 'ebook', ok: true }, { format: 'audiobook', ok: true }]),
        { text: 'Requested the book and the audiobook of “Dune”.', tone: 'success' });
    assert.deepEqual(formatOutcome('Dune', [{ format: 'audiobook', ok: true }]),
        { text: 'Requested the audiobook of “Dune”.', tone: 'success' });
    assert.deepEqual(formatOutcome('Dune', [{ format: 'ebook', ok: true }, { format: 'audiobook', ok: true, joined: true }]),
        { text: 'Requested the book of “Dune”. You joined the request for the audiobook of “Dune”.', tone: 'success' });
    assert.deepEqual(formatOutcome('Dune', [{ format: 'ebook', ok: true }, { format: 'audiobook', ok: false, message: 'Too many requests.' }]),
        { text: 'Requested the book of “Dune”. The audiobook: Too many requests.', tone: 'warning' });
    assert.deepEqual(formatOutcome('Dune', [{ format: 'ebook', ok: false, message: 'In the library.' }]),
        { text: 'In the library.', tone: 'danger' });
});

test('a ready audiobook request opens its audiobook, else its book', () => {
    assert.deepEqual(openLink({ medium: 'audiobook', audiobook_id: 7, novel_id: 3 }), { href: '/audiobooks/7', label: 'Listen' });
    assert.deepEqual(openLink({ medium: 'audiobook', audiobook_id: null, novel_id: 3 }), { href: '/novels/3', label: 'Open' });
    assert.deepEqual(openLink({ medium: 'manga', novel_id: 3, audiobook_id: null }), { href: '/novels/3', label: 'Open' });
    assert.equal(openLink({ medium: 'audiobook', audiobook_id: null, novel_id: null }), null);
});

test('the owner finds a requested audiobook; audiobook requests count as title requests', () => {
    assert.equal(reviewLabel({ medium: 'audiobook', wanted: true }), 'Find the audiobook');
    assert.equal(reviewLabel({ medium: 'book', wanted: true }), 'Upload the ePub');
    assert.equal(reviewLabel({ medium: 'book', wanted: false }), 'Review and match');
    assert.equal(pendingUsedLine([{ status: 'pending', medium: 'audiobook', mine: 'requester' }], 5), '1 of 5 pending requests used');
});
