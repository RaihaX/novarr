// The comic upload's decisions (resources/js/comic-upload-logic.js) — `yarn test:js`.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
    selectComicFiles, needsTick, toSend, checkLine, isSettled, statusText, pollDelay, MAX_POLLS,
    planChunks, contentRange, COMIC_EXTENSIONS,
} from '../../resources/js/comic-upload-logic.js';

const file = (name, size = 100) => ({ name, size });

test('only comic files within the limit go up, in natural order, the rest with a reason', () => {
    const { accepted, skipped } = selectComicFiles(
        [file('Dune 010.cbz'), file('Dune 002.CBR'), file('cover.jpg'), file('.DS_Store'), file('Dune 001.pdf', 0), file('Big.cb7', 5000), file('Dune 001.cbt')],
        { maxFile: 1000 },
    );
    assert.deepEqual(accepted.map((a) => a.name), ['Dune 001.cbt', 'Dune 002.CBR', 'Dune 010.cbz']);
    assert.deepEqual(Object.fromEntries(skipped.map((s) => [s.name, s.reason.split(' (')[0].split(',')[0]])), {
        'cover.jpg': 'not a comic file',
        '.DS_Store': 'a hidden file',
        'Dune 001.pdf': 'empty',
        'Big.cb7': 'larger than 1000 B',
    });
    assert.deepEqual(COMIC_EXTENSIONS, ['cbz', 'cbr', 'cb7', 'cbt', 'pdf']);
    assert.deepEqual(selectComicFiles([file('a.cbz')], { formats: ['pdf'] }).accepted, [], 'the server\'s list wins');
    assert.deepEqual(selectComicFiles(null), { accepted: [], skipped: [] });
});

test('a name that looks wrong needs "Upload anyway"; one that says nothing does not', () => {
    const items = [
        { name: 'Dune 001.cbz', check: { verdict: 'ok', text: 'Fills Issue #1' } },
        { name: 'Dune House Atreides 001.cbz', check: { verdict: 'wrong', text: 'Looks like a different comic' } },
        { name: 'Dune v01.cbz', check: { verdict: 'wrong', text: 'Looks like a volume' }, anyway: true },
        { name: 'scan_final.cbz', check: { verdict: 'unknown', text: 'Cannot tell from the name: it becomes the next issue (#2)' } },
        { name: 'unchecked.cbz', check: null },
    ];
    assert.equal(needsTick(items[1].check), true);
    assert.equal(needsTick(items[3].check), false);
    assert.equal(needsTick(null), false);
    assert.deepEqual(toSend(items).map((i) => i.name), ['Dune 001.cbz', 'Dune v01.cbz', 'scan_final.cbz', 'unchecked.cbz']);
    assert.equal(checkLine({ verdict: 'ok', text: 'Fills Issue #5', warning: '#5: this run has 3 issues' }), 'Fills Issue #5 · #5: this run has 3 issues');
    assert.equal(checkLine(null), '');
});

test('after the upload: waiting, imported as an issue, or not imported with why', () => {
    assert.equal(statusText({ status: 'imported', status_line: 'Imported: #1 of Dune' }), 'Imported: #1 of Dune');
    assert.equal(statusText({ status: 'waiting' }), 'Uploaded: waiting for the comics scan');
    assert.equal(statusText({ status: 'failed' }), 'Not imported');
    assert.equal(statusText(null), '');
    assert.equal(isSettled('imported'), true);
    assert.equal(isSettled('failed'), true);
    assert.equal(isSettled('waiting'), false);
    assert.equal(pollDelay(0), 4000);
    assert.equal(pollDelay(100), 20000);
    assert.ok(MAX_POLLS * 15000 >= 5 * 60000, 'followed for minutes, not forever');
});

test('the chunks are the audiobook upload\'s', () => {
    const chunks = planChunks(2500, 1000);
    assert.deepEqual(chunks.map((c) => [c.start, c.end]), [[0, 1000], [1000, 2000], [2000, 2500]]);
    assert.equal(contentRange(chunks[2], 2500), 'bytes 2000-2499/2500');
});
