// ---- Automatic read mark ----
// The server never marks a text chapter read for opening it; this does, once
// the rule in read-mark-logic.js holds: the chapter's end is reached and it
// has been the chapter on screen (page visible) for its minimum time. Every
// automatic mark goes through here — the opened chapter, chapters appended
// by continuous reading, Scroll and Pages modes alike. Explicit marks
// (readstate.js) do not wait. A chapter opened as a look-up also waits until
// the reader has scrolled or turned a page themselves (hand-move.js).
//
// The write is the progress endpoint's `read` flag through ctx.readFetch,
// which queues it offline. Position writes (progress.js) send `auto_read:
// false`, so the server does not mark a chapter finished from a 100%
// position by itself.
import { isLookupChapter } from './latest-position.js';
import { createHandMoves, watchHandMoves } from './hand-move.js';
import { createReadClock, shouldAutoMark, endReached, secondsLeft } from './read-mark-logic.js';

export function initAutoMark(ctx) {
    const { state, signal, sections } = ctx;
    const clock = createReadClock(() => Date.now(), document.visibilityState !== 'hidden');
    const marked = new Set();
    let timer = null;
    const hand = createHandMoves();
    if (state.lookup) watchHandMoves(document, hand, { signal });
    ctx.notePageTurn = () => hand.note();   // pages mode (pages.js)

    function markRead(id) {
        if (marked.has(id) || signal.aborted) return;
        marked.add(id);
        // A look-up chapter is marked read like any other, but `lookup` keeps
        // it from becoming the series' latest position
        // (NovelChapterController::progress).
        const body = isLookupChapter(state, id) ? { read: true, lookup: true } : { read: true };
        ctx.readFetch(`/chapters/${id}/progress`, body)
            .then((data) => { if (data?.success) ctx.setSectionRead(id, true); })
            .catch(() => marked.delete(id));
    }

    // Called on every progress update (scroll, page turn, resize) and when the
    // minimum time runs out: decides for the chapter on screen now.
    function check() {
        if (signal.aborted) return;
        clearTimeout(timer);
        timer = null;
        const cur = sections[ctx.currentIdx];
        if (!cur) return;
        clock.focus(cur.id);
        if (cur.read || marked.has(cur.id) || !cur.hasContent) return;
        if (document.visibilityState === 'hidden') return;
        // The scroll or page turn that moves the reader runs this again.
        if (isLookupChapter(state, cur.id) && !hand.moved) return;
        const atEnd = endReached(ctx.currentProgressPct());
        if (!atEnd) return;
        const seconds = clock.seconds(cur.id);
        if (shouldAutoMark({ words: cur.words, visibleSeconds: seconds, endReached: atEnd })) {
            markRead(cur.id);
            return;
        }
        // At the end too early: look again when the time is up. If another
        // chapter has become current by then, it stays unread.
        timer = setTimeout(check, Math.ceil(secondsLeft(cur.words, seconds) * 1000) + 50);
    }
    ctx.checkAutoMark = check;
    // A chapter the reader marked unread by hand is left alone for the rest
    // of this visit (readstate.js), or the next scroll would re-mark it.
    ctx.skipAutoMark = (id) => marked.add(id);

    document.addEventListener('visibilitychange', () => {
        clock.setVisible(document.visibilityState !== 'hidden');
        check();
    }, { signal });
    signal.addEventListener('abort', () => clearTimeout(timer));

    // The opened chapter's clock starts now; progress.js's first update runs
    // check() once the saved position is restored.
    clock.focus(sections[ctx.currentIdx].id);
}
