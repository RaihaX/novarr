// Per-reader reading state in localStorage (resources/js/reader-storage.js) — `yarn test:js`.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readerKey, readerStorage, pageReaderId } from '../../resources/js/reader-storage.js';
import { markLocalWrite, localWriteAge, rememberAnswered, readDeclined } from '../../resources/js/reader/latest-position.js';
import { createProgress, readLocalPosition } from '../../resources/js/manga-reader/progress.js';

function storage(init = {}) {
    const m = new Map(Object.entries(init));
    return {
        getItem: (k) => (m.has(k) ? m.get(k) : null),
        setItem: (k, v) => { m.set(k, String(v)); },
        removeItem: (k) => { m.delete(k); },
        dump: () => Object.fromEntries(m),
    };
}

test('the key carries the reader; without one it stays as it was', () => {
    assert.equal(readerKey('reader_pos_12', '7'), 'reader_pos_12:r7');
    assert.equal(readerKey('reader_pos_12', 7), 'reader_pos_12:r7');
    for (const none of [null, undefined, '']) assert.equal(readerKey('reader_pos_12', none), 'reader_pos_12');
});

test('the reader comes from the page\'s meta tag', () => {
    const doc = (id) => ({ querySelector: (s) => (s === 'meta[name="novarr-reader"]' && id !== null ? { getAttribute: () => id } : null) });
    assert.equal(pageReaderId(doc('7')), '7');
    assert.equal(pageReaderId(doc('')), null);
    assert.equal(pageReaderId(doc(null)), null);
    assert.equal(pageReaderId(undefined), null);
});

test('no reader: the storage itself, plain keys', () => {
    const s = storage();
    assert.equal(readerStorage(s, null), s);
    assert.equal(readerStorage(null, '7'), null);
});

test('the first reader adopts an old value, the next one does not inherit it', () => {
    const s = storage({ reader_pos_1: '40' });
    assert.equal(readerStorage(s, '7').getItem('reader_pos_1'), '40');
    assert.deepEqual(s.dump(), { 'reader_pos_1:r7': '40' });
    assert.equal(readerStorage(s, '9').getItem('reader_pos_1'), null);
    assert.equal(readerStorage(s, '7').getItem('reader_pos_1'), '40');
});

test('a reader\'s own value wins over an old one', () => {
    const s = storage({ reader_pos_1: '40', 'reader_pos_1:r7': '60' });
    assert.equal(readerStorage(s, '7').getItem('reader_pos_1'), '60');
});

test('writing or removing first leaves no old value to come back', () => {
    const s = storage({ a: 'old', b: 'old' });
    const mine = readerStorage(s, '7');
    mine.setItem('a', 'new');
    mine.removeItem('b');
    assert.deepEqual(s.dump(), { 'a:r7': 'new' });
    assert.equal(mine.getItem('b'), null);
});

test('storage full while adopting: the value is still read, and kept', () => {
    const s = { ...storage({ a: 'old' }), setItem: () => { throw new Error('QuotaExceededError'); } };
    assert.equal(readerStorage(s, '7').getItem('a'), 'old');
    assert.equal(s.getItem('a'), 'old');
});

test('two readers: last write, answered prompt and manga page stay apart', () => {
    const s = storage();
    const [a, b] = [readerStorage(s, '7'), readerStorage(s, '9')];
    markLocalWrite(a, 3, 1000);
    rememberAnswered(a, 3, { at: '2026-12-01' });
    createProgress({ chapterId: 5, url: '/x', stored: null, read: false, count: 10, signal: { aborted: true }, storage: a }).pageShown(4);
    assert.equal(localWriteAge(a, 3, 1500), 500);
    assert.equal(readDeclined(a, 3), '2026-12-01');
    assert.equal(readLocalPosition(a, 5).page, 4);
    assert.equal(localWriteAge(b, 3, 1500), null);
    assert.equal(readDeclined(b, 3), null);
    assert.equal(readLocalPosition(b, 5), null);
});
