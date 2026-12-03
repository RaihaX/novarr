// The series page's pure decisions (resources/js/novel-logic.js) — `yarn test:js`.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { chapterName } from '../../resources/js/novel-logic.js';

test('a book\'s section is named by its title, else "section N"', () => {
    assert.equal(chapterName(true, 'Prologue', 2), 'Prologue');
    assert.equal(chapterName(true, '  Chapter 1 ', 3), 'Chapter 1');
    assert.equal(chapterName(true, '', 4), 'section 4');
    assert.equal(chapterName(true, null, 4), 'section 4');
    assert.equal(chapterName(true, null, null), '');
});

test('everything else is "chapter N", as App\\Support\\ChapterName', () => {
    assert.equal(chapterName(false, 'The Gate', 12), 'chapter 12');
    assert.equal(chapterName(false, 'Part', 2.1), 'chapter 2.1');
    assert.equal(chapterName(false, 'Prologue', ''), '');
});
