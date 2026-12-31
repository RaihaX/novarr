// The series page's pure decisions (resources/js/novel-logic.js) — `yarn test:js`.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { chapterName, unitCount, willRefresh } from '../../resources/js/novel-logic.js';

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

test('a comic\'s row is "issue N" (the page\'s data-unit)', () => {
    assert.equal(chapterName(false, '#7 – Last Bell', 7, 'issue'), 'issue 7');
    assert.equal(chapterName(true, 'Prologue', 2, 'issue'), 'Prologue');
});

test('counts take the page\'s unit words', () => {
    assert.equal(unitCount(1), '1 chapter');
    assert.equal(unitCount(3), '3 chapters');
    assert.equal(unitCount(1, 'issue', 'issues'), '1 issue');
    assert.equal(unitCount(1200, 'issue', 'issues'), `${(1200).toLocaleString()} issues`);
});

test('a moved chapter that kept its pages "will refresh"', () => {
    const moved = { downloaded: false, pages: 34, state: 'queued', unavailable: null, review: false };
    assert.equal(willRefresh(moved, true), true);
    assert.equal(willRefresh(moved, false), true);
    assert.equal(willRefresh({ ...moved, pages: null }, true), false, 'never downloaded: queued');
    assert.equal(willRefresh({ ...moved, downloaded: true, state: 'downloaded' }, true), false);
    // The owner keeps seeing what needs a look; a reader can still read it.
    for (const problem of [{ state: 'failed' }, { unavailable: '3 Jan' }, { review: true }]) {
        assert.equal(willRefresh({ ...moved, ...problem }, true), false);
        assert.equal(willRefresh({ ...moved, ...problem }, false), true);
    }
});
