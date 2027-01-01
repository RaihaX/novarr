// The Library's Filters sheet (resources/js/library-filters-logic.js) and the
// shared tag search (resources/js/tagpicker.js) — `yarn test:js`.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { choicesKey, isDirty, applyLabel, submittedEntries } from '../../resources/js/library-filters-logic.js';

globalThis.document ??= { addEventListener() {}, querySelectorAll: () => [] };
const { tagMatches, bindTagSearch } = await import('../../resources/js/tagpicker.js');

test('the sheet is dirty only when a choice changed', () => {
    const opened = choicesKey([['filter', ''], ['tag', '7'], ['sort', 'read']]);
    assert.equal(isDirty(opened, choicesKey([['filter', ''], ['tag', '7'], ['sort', 'read']])), false);
    assert.equal(isDirty(opened, choicesKey([['filter', 'reading'], ['tag', '7'], ['sort', 'read']])), true);
    // Cleared to "All tags": the radio's empty value is still a change.
    assert.equal(isDirty(opened, choicesKey([['filter', ''], ['tag', ''], ['sort', 'read']])), true);
    assert.equal(choicesKey([['a', null]]), choicesKey([['a', '']]));
});

test('the primary button: Done until something changed, then Apply', () => {
    assert.equal(applyLabel(false), 'Done');
    assert.equal(applyLabel(true), 'Apply');
});

test('a submit leaves empty fields out of the URL', () => {
    assert.deepEqual(
        submittedEntries([['medium', 'novel'], ['filter', ''], ['list', ''], ['tag', '7'], ['origin', ''], ['sort', 'name']]),
        [['medium', 'novel'], ['tag', '7'], ['sort', 'name']],
    );
    assert.deepEqual(submittedEntries([]), []);
    assert.deepEqual(submittedEntries([['sort', ''], ['sort', 'name'], ['sort', 'read']]), [['sort', 'name']]);
});

test('a submit keeps every value of a list (genre[]), each once', () => {
    assert.deepEqual(
        submittedEntries([['genre[]', 'Fantasy'], ['genre[]', 'Romance'], ['genre[]', 'Fantasy'], ['genre[]', ''], ['fiction', ''], ['status', '0']]),
        [['genre[]', 'Fantasy'], ['genre[]', 'Romance'], ['status', '0']],
    );
    // One more genre ticked is a change.
    assert.equal(isDirty(choicesKey([['genre[]', 'Fantasy']]), choicesKey([['genre[]', 'Fantasy'], ['genre[]', 'Romance']])), true);
});

test('tag search: case ignored, blank shows everything', () => {
    assert.equal(tagMatches('Science Fiction', 'sci'), true);
    assert.equal(tagMatches('Science Fiction', 'FICTION'), true);
    assert.equal(tagMatches('Fantasy', 'sci'), false);
    assert.equal(tagMatches('Fantasy', ''), true);
    assert.equal(tagMatches('Fantasy', '   '), true);
    assert.equal(tagMatches(null, 'a'), false);
});

test('tag search hides rows that do not match, never the kept "All tags" row', () => {
    const row = (text, keep = false) => {
        const classes = new Set();
        return {
            textContent: text,
            hasAttribute: (a) => keep && a === 'data-tag-keep',
            classList: { toggle: (c, on) => (on ? classes.add(c) : classes.delete(c)), contains: (c) => classes.has(c) },
        };
    };
    const rows = [row('All tags', true), row('Fantasy'), row('Science Fiction')];
    let onInput = null;
    const search = { value: '', addEventListener: (type, fn) => { if (type === 'input') onInput = fn; } };
    bindTagSearch(search, { querySelectorAll: () => rows });

    search.value = 'sci';
    onInput();
    assert.deepEqual(rows.map((r) => r.classList.contains('d-none')), [false, true, false]);
    search.value = '';
    onInput();
    assert.deepEqual(rows.map((r) => r.classList.contains('d-none')), [false, false, false]);
    // No search box (8 tags or fewer): nothing to bind, no error.
    bindTagSearch(null, { querySelectorAll: () => rows });
});
