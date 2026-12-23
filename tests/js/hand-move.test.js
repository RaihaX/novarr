// A look-up is marked read only after the reader has moved by their own hand
// (resources/js/reader/hand-move.js, automark.js, manga-reader/progress.js) — `yarn test:js`.
import { test, afterEach, mock } from 'node:test';
import assert from 'node:assert/strict';
import { createHandMoves, watchHandMoves, isScrollKey, HAND_SCROLL_MS } from '../../resources/js/reader/hand-move.js';
import { initAutoMark } from '../../resources/js/reader/automark.js';
import { createProgress } from '../../resources/js/manga-reader/progress.js';

const fire = (target, type, props = {}) => {
    const e = new Event(type);
    for (const [k, value] of Object.entries(props)) Object.defineProperty(e, k, { value });
    target.dispatchEvent(e);
};

afterEach(() => {
    mock.timers.reset();
    delete globalThis.document;
});

test('a scroll counts only shortly after the reader\'s own input', () => {
    let t = 0;
    const hand = createHandMoves(() => t);
    hand.scrolled();
    assert.equal(hand.moved, false, 'the page scrolled itself');
    hand.input();
    assert.equal(hand.moved, false, 'input that moved nothing');
    t = HAND_SCROLL_MS + 1;
    hand.scrolled();
    assert.equal(hand.moved, false, 'too long after');
    hand.input();
    t += HAND_SCROLL_MS;
    hand.scrolled();
    assert.equal(hand.moved, true);
    t += 60000;
    assert.equal(hand.moved, true, 'and it stays so');
});

test('a page turn counts at once', () => {
    const hand = createHandMoves(() => 0);
    hand.note();
    assert.equal(hand.moved, true);
});

test('scrolling keys: not while typing, nor Space on a button', () => {
    const on = (selector) => ({ closest: (s) => (s.split(', ').includes(selector) ? {} : null) });
    assert.equal(isScrollKey({ key: 'PageDown', target: on('p') }), true);
    assert.equal(isScrollKey({ key: ' ', target: on('p') }), true);
    assert.equal(isScrollKey({ key: 'a', target: on('p') }), false);
    assert.equal(isScrollKey({ key: 'ArrowDown', target: on('textarea') }), false);
    assert.equal(isScrollKey({ key: ' ', target: on('button') }), false);
});

test('the scrollbar counts, a tap on the page does not', () => {
    const stage = new EventTarget();
    stage.clientWidth = 300;
    stage.getBoundingClientRect = () => ({ left: 10 });
    const hand = createHandMoves();
    watchHandMoves(stage, hand, { signal: new AbortController().signal });
    fire(stage, 'pointerdown', { clientX: 200 });
    fire(stage, 'scroll');
    assert.equal(hand.moved, false);
    fire(stage, 'pointerdown', { clientX: 312 });
    assert.equal(hand.moved, true);
});

/** The text reader's automatic mark on a short chapter whose end is on screen. */
function reader(lookup) {
    mock.timers.enable({ apis: ['setTimeout', 'Date'] });
    const doc = new EventTarget();
    doc.visibilityState = 'visible';
    doc.documentElement = {};
    globalThis.document = doc;
    const sent = [];
    const ctx = {
        state: { id: 5, lookup }, signal: new AbortController().signal, currentIdx: 0,
        sections: [{ id: 5, words: 50, hasContent: true }, { id: 6, words: 50, hasContent: true }],
        currentProgressPct: () => 100,
        readFetch: (url, body) => { sent.push({ url, body }); return Promise.resolve({}); },
        setSectionRead: () => {},
    };
    initAutoMark(ctx);
    ctx.checkAutoMark();
    return { doc, ctx, sent };
}
const MARK = [{ url: '/chapters/5/progress', body: { read: true, lookup: true } }];

test('text: a look-up at its end is marked only after the reader scrolls', () => {
    const { doc, ctx, sent } = reader(true);
    fire(doc, 'scroll');           // the page going to the passage
    ctx.checkAutoMark();
    mock.timers.tick(60000);
    ctx.checkAutoMark();
    assert.deepEqual(sent, [], 'merely opened');

    fire(doc, 'wheel');
    fire(doc, 'scroll');
    ctx.checkAutoMark();
    assert.deepEqual(sent, MARK);
});

test('text: a page turn in pages mode counts, and the minimum time still holds', () => {
    const { ctx, sent } = reader(true);
    ctx.notePageTurn();
    ctx.checkAutoMark();
    assert.deepEqual(sent, [], 'too early');
    mock.timers.tick(5000);
    assert.deepEqual(sent, MARK);
});

test('text: a normal open, and the chapter after a look-up, need no move', () => {
    const normal = reader(false);
    mock.timers.tick(5000);
    assert.deepEqual(normal.sent, [{ url: '/chapters/5/progress', body: { read: true } }]);
    mock.timers.reset();

    const { ctx, sent } = reader(true);
    ctx.currentIdx = 1;
    ctx.checkAutoMark();
    mock.timers.tick(5000);
    assert.deepEqual(sent, [{ url: '/chapters/6/progress', body: { read: true } }]);
});

test('manga: a look-up that opens on the last page is marked only after a move', (t) => {
    const sent = [];
    globalThis.window = { Novarr: { queuedFetch: (url, o) => { sent.push(o.body); return Promise.resolve({}); } } };
    t.after(() => { delete globalThis.window; });
    let moved = false;
    const p = createProgress({
        chapterId: 5, url: '/p', stored: null, read: false, count: 1, signal: new AbortController().signal,
        storage: null, lookup: true, moved: () => moved,
    });
    p.pageShown(1);
    p.markRead();
    assert.deepEqual(sent, [], 'merely opened');
    moved = true;
    p.pageShown(1);
    assert.deepEqual(sent, [{ read: true, lookup: true }]);
});
