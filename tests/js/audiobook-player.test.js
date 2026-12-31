// The web audiobook player's decisions (resources/js/audiobook-player-logic.js) — `yarn test:js`.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
    SPEEDS, totalDuration, clampPosition, partAt, positionOf, chapterAt, previousChapterTarget, nextChapterTarget,
    skip, nextSpeed, normalizeSpeed, startSleepTimer, sleepTimerDue, sleepRemaining, formatTime, humanDuration,
    humanLength, chapterSkipEnabled,
    resumePosition, progressBody, saveDue, sortBookmarks, bookmarkLabel, keyAction, SLEEP_END_OF_CHAPTER,
    playedClock, isActuallyPlaying, playedUpdate, playedTake, playedSettled, MAX_PLAYED_MS, PLAYED_TOLERANCE_MS,
    resumePlace, placeReached, placePaused, saveLog, saveSent, saveAcked, placeUnsaved, saveTime, serverPlaceNewer,
    MARK_UNREAD, MARK_FINISHED, MARK_UNREAD_CONFIRM_MS, markOffered, markBody, markUnreadNeedsConfirm,
} from '../../resources/js/audiobook-player-logic.js';

// Three parts: 0–60 s, 60–150 s, 150–180 s.
const parts = [
    { index: 0, start_ms: 0, duration_ms: 60000 },
    { index: 1, start_ms: 60000, duration_ms: 90000 },
    { index: 2, start_ms: 150000, duration_ms: 30000 },
];
const chapters = [
    { index: 0, title: 'Opening', start_ms: 0, end_ms: 45000 },
    { index: 1, title: 'Middle', start_ms: 45000, end_ms: 120000 },
    { index: 2, title: 'End', start_ms: 120000, end_ms: 180000 },
];

test('the whole book is the end of its last part', () => {
    assert.equal(totalDuration(parts), 180000);
    assert.equal(totalDuration([]), 0);
    assert.equal(totalDuration(undefined), 0);
    assert.equal(clampPosition(-5, 1000), 0);
    assert.equal(clampPosition(5000, 1000), 1000);
});

test('a whole-book position maps to its part and back', () => {
    assert.deepEqual(partAt(parts, 0), { index: 0, offsetMs: 0 });
    assert.deepEqual(partAt(parts, 59999), { index: 0, offsetMs: 59999 });
    assert.deepEqual(partAt(parts, 60000), { index: 1, offsetMs: 0 });
    assert.deepEqual(partAt(parts, 100000), { index: 1, offsetMs: 40000 });
    assert.deepEqual(partAt(parts, 170000), { index: 2, offsetMs: 20000 });
    // The very end (and past it) belongs to the last part.
    assert.deepEqual(partAt(parts, 180000), { index: 2, offsetMs: 30000 });
    assert.deepEqual(partAt(parts, 999999), { index: 2, offsetMs: 30000 });
    assert.deepEqual(partAt(parts, -10), { index: 0, offsetMs: 0 });
    assert.equal(partAt([], 10), null);

    assert.equal(positionOf(parts, 1, 40000), 100000);
    assert.equal(positionOf(parts, 2, 99999), 180000); // offset kept within the part
    assert.equal(positionOf(parts, 7, 10), 0);
    for (const pos of [0, 1, 59999, 60000, 123456, 179999]) {
        const p = partAt(parts, pos);
        assert.equal(positionOf(parts, p.index, p.offsetMs), pos, `round trip ${pos}`);
    }
});

test('parts are taken in start order whatever order they come in', () => {
    const shuffled = [parts[2], parts[0], parts[1]];
    assert.deepEqual(partAt(shuffled, 100000), { index: 1, offsetMs: 40000 });
});

test('the chapter at a position, previous and next chapter', () => {
    assert.equal(chapterAt(chapters, 0), 0);
    assert.equal(chapterAt(chapters, 44999), 0);
    assert.equal(chapterAt(chapters, 45000), 1);
    assert.equal(chapterAt(chapters, 179999), 2);
    assert.equal(chapterAt(chapters, 500000), 2);
    assert.equal(chapterAt([], 10), -1);

    // More than 3 s into a chapter: back to its start; within 3 s: the one before.
    assert.equal(previousChapterTarget(chapters, 60000), 45000);
    assert.equal(previousChapterTarget(chapters, 46000), 0);
    assert.equal(previousChapterTarget(chapters, 1000), 0);
    assert.equal(nextChapterTarget(chapters, 10000), 45000);
    assert.equal(nextChapterTarget(chapters, 130000), null);
    assert.equal(nextChapterTarget([], 0), null);
});

test('skips stay within the book', () => {
    assert.equal(skip(10000, -15000, 180000), 0);
    assert.equal(skip(10000, 30000, 180000), 40000);
    assert.equal(skip(170000, 30000, 180000), 180000);
});

test('speeds cycle and are kept within what the API accepts', () => {
    assert.equal(nextSpeed(1), 1.25);
    assert.equal(nextSpeed(3), SPEEDS[0]);
    assert.equal(nextSpeed(1.1), SPEEDS[0]);
    assert.equal(normalizeSpeed('1.5'), 1.5);
    assert.equal(normalizeSpeed(9), 3);
    assert.equal(normalizeSpeed(0.1), 0.5);
    assert.equal(normalizeSpeed('fast'), 1);
    assert.equal(normalizeSpeed(1.234), 1.23);
});

test('the sleep timer: minutes on the clock, or the end of the chapter', () => {
    const now = 1_000_000;
    const t = startSleepTimer(15, now, chapters, 0);
    assert.deepEqual(t, { kind: 'minutes', endsAt: now + 15 * 60000 });
    assert.equal(sleepTimerDue(t, now + 15 * 60000 - 1, 0), false);
    assert.equal(sleepTimerDue(t, now + 15 * 60000, 0), true);
    assert.equal(sleepRemaining(t, now + 60000), 14 * 60000);
    assert.equal(sleepRemaining(t, now + 99 * 60000), 0);

    const c = startSleepTimer(SLEEP_END_OF_CHAPTER, now, chapters, 50000);
    assert.deepEqual(c, { kind: 'chapter', stopAtMs: 120000 });
    assert.equal(sleepTimerDue(c, now, 100000), false);
    assert.equal(sleepTimerDue(c, now, 119800), true);
    assert.equal(sleepRemaining(c, now), null);

    assert.equal(startSleepTimer(null, now, chapters, 0), null);
    assert.equal(startSleepTimer(0, now, chapters, 0), null);
    assert.equal(startSleepTimer(SLEEP_END_OF_CHAPTER, now, [], 0), null);
    assert.equal(sleepTimerDue(null, now, 0), false);
});

test('times read like a player shows them', () => {
    assert.equal(formatTime(0), '0:00');
    assert.equal(formatTime(65000), '1:05');
    assert.equal(formatTime(3723000), '1:02:03');
    assert.equal(formatTime(-5), '0:00');
    assert.equal(humanDuration(41234000), '11 h 27 min');
    assert.equal(humanDuration(3600000), '1 h');
    assert.equal(humanDuration(1620000), '27 min');
    assert.equal(humanDuration(45000), '45 s');
    assert.equal(humanDuration(95000), '1 min', 'time left rounds down');
});

test('the header length rounds to the nearest minute, seconds under a minute', () => {
    assert.equal(humanLength(95000), '2 min');
    assert.equal(humanLength(90000), '2 min');
    assert.equal(humanLength(89000), '1 min');
    assert.equal(humanLength(60000), '1 min');
    assert.equal(humanLength(59999), '59 s');
    assert.equal(humanLength(45000), '45 s');
    assert.equal(humanLength(3570000), '1 h');
    assert.equal(humanLength(41234000), '11 h 27 min');
    assert.equal(humanLength(41250000), '11 h 28 min');
    assert.equal(humanLength(-5), '0 s');
    assert.equal(humanLength('nope'), '0 s');
});

test('previous / next chapter only with two tracks or more', () => {
    assert.equal(chapterSkipEnabled([{ start_ms: 0, end_ms: 45000 }]), false, 'one track: nothing to skip to');
    assert.equal(chapterSkipEnabled([]), false);
    assert.equal(chapterSkipEnabled(null), false);
    assert.equal(chapterSkipEnabled(undefined), false);
    assert.equal(chapterSkipEnabled([{ start_ms: 0 }, { start_ms: 40000 }]), true);
});

test('resume picks the newer of the server and this browser, from the start when finished', () => {
    const server = { position_ms: 50000, finished: false, updated_at: '2026-11-27T10:00:00Z' };
    const older = { position_ms: 90000, at: Date.parse('2026-11-27T09:00:00Z') };
    const newer = { position_ms: 90000, at: Date.parse('2026-11-27T11:00:00Z') };
    assert.equal(resumePosition(server, older, 180000), 50000);
    assert.equal(resumePosition(server, newer, 180000), 90000);
    assert.equal(resumePosition(null, newer, 180000), 90000);
    assert.equal(resumePosition(server, null, 180000), 50000);
    assert.equal(resumePosition(null, null, 180000), 0);
    assert.equal(resumePosition({ ...server, finished: true }, null, 180000), 0);
    // Within 5 s of the end: start again.
    assert.equal(resumePosition({ ...server, position_ms: 177000 }, null, 180000), 0);
    assert.equal(resumePosition({ ...server, position_ms: 990000 }, null, 1000000), 990000);
});

test('the progress body the API expects', () => {
    assert.deepEqual(progressBody(1234.6, 1.5), { position_ms: 1235, speed: 1.5 });
    assert.deepEqual(progressBody(-3, 7, true), { position_ms: 0, speed: 3, finished: true });
    const at = Date.parse('2026-11-27T10:00:00Z');
    assert.deepEqual(progressBody(10, 1, false, at), { position_ms: 10, speed: 1, finished: false, recorded_at: '2026-11-27T10:00:00.000Z' });
});

test('a periodic save is due after 15 s of listening', () => {
    assert.equal(saveDue(0, 15000, 0, 15000), true);
    assert.equal(saveDue(0, 14999, 0, 15000), false);
    assert.equal(saveDue(0, 60000, 5000, 5500), false); // has not moved
});

test('bookmarks: in position order, labelled by note or chapter', () => {
    const sorted = sortBookmarks([{ id: 2, position_ms: 900 }, { id: 1, position_ms: 100 }, { id: 3, position_ms: 100 }]);
    assert.deepEqual(sorted.map((b) => b.id), [1, 3, 2]);
    assert.deepEqual(sortBookmarks(undefined), []);
    assert.equal(bookmarkLabel({ position_ms: 50000, note: '  The duel ' }, chapters), 'The duel');
    assert.equal(bookmarkLabel({ position_ms: 50000, note: null }, chapters), 'Middle · 0:50');
    assert.equal(bookmarkLabel({ position_ms: 50000, note: '' }, []), '0:50');
});

test('keyboard: space plays / pauses, arrows skip (shift: further)', () => {
    assert.deepEqual(keyAction(' '), { action: 'toggle' });
    assert.deepEqual(keyAction('ArrowLeft'), { action: 'skip', deltaMs: -15000 });
    assert.deepEqual(keyAction('ArrowRight', true), { action: 'skip', deltaMs: 30000 });
    assert.equal(keyAction('x'), null);
});

test('the progress body carries played_ms when given, within the API bounds', () => {
    assert.deepEqual(progressBody(10, 1, undefined, undefined, 15000.7), { position_ms: 10, speed: 1, played_ms: 15000 });
    assert.deepEqual(progressBody(10, 1, undefined, undefined, 0), { position_ms: 10, speed: 1, played_ms: 0 });
    assert.deepEqual(progressBody(10, 1, undefined, undefined, -5), { position_ms: 10, speed: 1, played_ms: 0 });
    assert.equal(progressBody(10, 1, undefined, undefined, MAX_PLAYED_MS * 2).played_ms, MAX_PLAYED_MS);
    assert.equal('played_ms' in progressBody(10, 1), false);
    assert.equal('played_ms' in progressBody(10, 1, undefined, undefined, null), false);
});

test('actually playing: not paused, ended or seeking, and with data to play', () => {
    const base = { paused: false, ended: false, seeking: false, readyState: 4 };
    assert.equal(isActuallyPlaying(base), true);
    assert.equal(isActuallyPlaying({ ...base, readyState: 3 }), true);
    assert.equal(isActuallyPlaying({ ...base, readyState: 2 }), false); // buffering (waiting)
    assert.equal(isActuallyPlaying({ ...base, paused: true }), false);
    assert.equal(isActuallyPlaying({ ...base, ended: true }), false);
    assert.equal(isActuallyPlaying({ ...base, seeking: true }), false);
    assert.equal(isActuallyPlaying(null), false);
});

test('the played clock counts only stretches of playing', () => {
    let c = playedClock();
    c = playedUpdate(c, true, 1000, 0, 1);          // starts
    c = playedUpdate(c, true, 5000, 4000, 1);       // still playing: nothing folded yet
    assert.equal(c.pending, 0);
    c = playedUpdate(c, false, 11000, 10000, 1);    // paused after 10 s
    assert.equal(c.pending, 10000);
    assert.equal(c.run, null);
    c = playedUpdate(c, false, 60000, 10000, 1);    // paused a while: nothing
    assert.equal(c.pending, 10000);
    // At 2x, 5 s of wall clock moves 10 s of the book: 5 s played.
    c = playedUpdate(c, true, 60000, 10000, 2);
    c = playedUpdate(c, false, 65000, 20000, 2);
    assert.equal(c.pending, 15000);
});

test('a stretch never counts more than the book moved (a sleeping laptop), nor a move backwards', () => {
    let c = playedUpdate(playedClock(), true, 0, 0, 1);
    // An hour of wall clock, 30 s of the book: 30 s + the tolerance.
    c = playedUpdate(c, false, 3_600_000, 30000, 1);
    assert.equal(c.pending, 30000 + PLAYED_TOLERANCE_MS);
    let d = playedUpdate(playedClock(), true, 0, 50000, 1);
    d = playedUpdate(d, false, 10000, 40000, 1);
    assert.equal(d.pending, 0);
});

test('a speed change ends the stretch at the old speed and starts one at the new', () => {
    let c = playedUpdate(playedClock(), true, 0, 0, 1);
    c = playedUpdate(c, true, 10000, 10000, 2);     // 10 s at 1x, then 2x
    assert.equal(c.pending, 10000);
    assert.deepEqual(c.run, { since: 10000, pos: 10000, speed: 2 });
    c = playedUpdate(c, false, 20000, 30000, 2);
    assert.equal(c.pending, 20000);
});

test('a PUT carries what is unacknowledged; 2xx drops it, a failure keeps it for the next', () => {
    let c = playedUpdate(playedClock(), true, 0, 0, 1);
    // The periodic save while playing: folds the stretch and restarts it.
    let t = playedTake(c, 15000, 15000);
    assert.equal(t.sent, 15000);
    assert.deepEqual(t.clock.run, { since: 15000, pos: 15000, speed: 1 });
    c = playedSettled(t.clock, t.sent, false);      // failed: still pending
    assert.equal(c.pending, 15000);
    assert.equal(c.inFlight, 0);
    t = playedTake(c, 30000, 30000);                 // the next one carries both
    assert.equal(t.sent, 30000);
    c = playedSettled(t.clock, t.sent, true);
    assert.equal(c.pending, 0);
    assert.equal(c.inFlight, 0);
    // Nothing played since: 0 is sent.
    c = playedUpdate(c, false, 30000, 30000, 1);
    assert.equal(playedTake(c, 40000, 30000).sent, 0);
});

test('two PUTs in flight never carry the same time twice', () => {
    let c = playedUpdate(playedClock(), true, 0, 0, 1);
    const a = playedTake(c, 15000, 15000);           // carries 15 s
    const b = playedTake(a.clock, 20000, 20000);     // only the 5 s since
    assert.equal(a.sent, 15000);
    assert.equal(b.sent, 5000);
    // A answers after B was sent: failed; B succeeded. A's 15 s goes with the next.
    c = playedSettled(b.clock, b.sent, true);
    c = playedSettled(c, a.sent, false);
    assert.equal(c.pending, 15000);
    assert.equal(c.inFlight, 0);
    assert.equal(playedTake(playedUpdate(c, false, 20000, 20000, 1), 20000, 20000).sent, 15000);
});

test('one PUT carries at most a day; the rest waits for the next', () => {
    const c = { pending: MAX_PLAYED_MS + 5000, inFlight: 0, run: null };
    const t = playedTake(c, 0, 0);
    assert.equal(t.sent, MAX_PLAYED_MS);
    assert.equal(playedTake(playedSettled(t.clock, t.sent, true), 0, 0).sent, 5000);
});

// --- Mark as unread / Mark as finished -------------------------------------

test('marks offered: not started finished; in progress finished and unread; finished unread', () => {
    // Only what changes something, the main one first.
    assert.deepEqual(markOffered(null), [MARK_FINISHED]);
    assert.deepEqual(markOffered({ position_ms: 0, finished: false }), [MARK_FINISHED]);
    assert.deepEqual(markOffered({ position_ms: 60000, finished: false }), [MARK_FINISHED, MARK_UNREAD]);
    assert.deepEqual(markOffered({ position_ms: 0, finished: true }), [MARK_UNREAD]);
    assert.deepEqual(markOffered({ position_ms: 9000000, finished: true }), [MARK_UNREAD]);
});

test('the mark bodies are the shared contract: played_ms 0, unread at 0, finished at the stored place', () => {
    assert.deepEqual(markBody(MARK_UNREAD, 3600000, 1.5), { position_ms: 0, speed: 1.5, finished: false, played_ms: 0 });
    assert.deepEqual(markBody(MARK_FINISHED, 3600000, 1.5), { position_ms: 3600000, speed: 1.5, finished: true, played_ms: 0 });
    // No stored place: 0; no speed: 1.
    assert.deepEqual(markBody(MARK_FINISHED, undefined, undefined), { position_ms: 0, speed: 1, finished: true, played_ms: 0 });
    assert.deepEqual(markBody(MARK_UNREAD, null, 'x'), { position_ms: 0, speed: 1, finished: false, played_ms: 0 });
    assert.equal(markBody('other', 0, 1), null);
    // Never a recorded_at: the server's own time orders it after anything this page sent.
    assert.equal('recorded_at' in markBody(MARK_UNREAD, 0, 1), false);
});

test('mark as unread asks first only past five minutes in', () => {
    assert.equal(MARK_UNREAD_CONFIRM_MS, 300000);
    assert.equal(markUnreadNeedsConfirm(60000), false);     // the reader's "1 min of 12 h": just do it
    assert.equal(markUnreadNeedsConfirm(300000), false);
    assert.equal(markUnreadNeedsConfirm(300001), true);
    assert.equal(markUnreadNeedsConfirm(undefined), false);
});

// --- What to save, and with what time --------------------------------------

const MIN = 60000;
const T0 = Date.parse('2026-12-31T10:00:00Z');

/** The server's rule (App\Audiobooks\ListeningProgress::record()): whole seconds, never later than now, an older write is stale. */
function fakeServer(row = null) {
    const s = {
        row,
        put(body, now) {
            const at = Math.floor(Math.min(Date.parse(body.recorded_at), now) / 1000) * 1000;
            const stale = s.row !== null && at < s.row.at;
            if (!stale) s.row = { pos: body.position_ms, at, finished: body.finished ?? s.row?.finished ?? false };
            return { progress: s.progress(), stale };
        },
        progress: () => s.row && { position_ms: s.row.pos, finished: s.row.finished, updated_at: new Date(s.row.at).toISOString() },
    };
    return s;
}

/** A tab, wired to the logic as audiobook-player.js wires it. */
function fakeTab(server) {
    const progress = server.progress();
    const t = {
        place: resumePlace(progress, null, 10 * 60 * MIN), touched: false, finished: false, speed: 1, played: playedClock(),
        knownAt: Date.parse(progress?.updated_at || '') || 0, online: true, sent: [],
        state: () => ({ pos: t.place.pos, finished: t.finished, speed: t.speed }),
        seek(pos, now) { t.touched = true; t.place = placeReached(t.place, pos, now); },
        play(now) { t.touched = true; t.played = playedUpdate(t.played, true, now, t.place.pos, t.speed); },
        /** The audio plays on to `now` (at 1x), then pauses; the pause saves. */
        pause(now) {
            const pos = t.played.run.pos + now - t.played.run.since;
            t.place = placeReached(t.place, pos, now);
            t.played = playedUpdate(t.played, false, now, pos, t.speed);
            t.place = placePaused(t.place, pos, now);
            t.save(now);
        },
        /** Hiding the tab, a pause: whatever saves. The body sent, or null. */
        save(now) {
            const taken = playedTake(t.played, now, t.place.pos);
            const at = saveTime({ touched: t.touched, log: t.log, state: t.state(), place: t.place, playedMs: taken.sent });
            if (at === null) return null;
            const body = progressBody(t.place.pos, t.speed, undefined, at, taken.sent);
            t.log = saveSent(t.log);
            t.sent.push(body);
            const answer = t.online ? server.put(body, now) : null;
            t.played = playedSettled(taken.clock, taken.sent, t.online);
            if (answer) {
                t.log = saveAcked(t.log, t.log.sent, t.state());
                if (!answer.stale) t.knownAt = Math.max(t.knownAt, Date.parse(answer.progress.updated_at));
            }
            return body;
        },
        /** The tab is shown again while paused: whether it moved to the server's place. */
        show() {
            const p = server.progress();
            if (!serverPlaceNewer(p, { knownAt: t.knownAt, unsaved: placeUnsaved(t.log, t.state()), placeAt: t.place.at })) return false;
            t.place = resumePlace(p, null, 10 * 60 * MIN);
            t.knownAt = t.place.at;
            t.touched = false;
            t.log = saveLog(t.state(), t.log);
            return true;
        },
    };
    t.log = saveLog(t.state());
    return t;
}

test('an idle hidden tab sends nothing, however often it is hidden', () => {
    const server = fakeServer({ pos: 30 * MIN, at: T0, finished: false });
    const tab = fakeTab(server);
    assert.equal(tab.save(T0 + MIN), null, 'opened and left');
    tab.play(T0 + MIN);
    tab.pause(T0 + 2 * MIN);
    assert.equal(tab.sent.length, 1);
    for (const m of [3, 10, 60]) {
        assert.equal(tab.save(T0 + m * MIN), null);
        assert.equal(tab.show(), false, 'its own save is not a newer place');
    }
    assert.equal(tab.sent.length, 1);
});

test('a seek while paused, then hidden: one save, with the time of the seek', () => {
    const server = fakeServer({ pos: 30 * MIN, at: T0, finished: false });
    const tab = fakeTab(server);
    tab.seek(45 * MIN, T0 + 5 * MIN);
    const body = tab.save(T0 + 90 * MIN);
    assert.equal(body.position_ms, 45 * MIN);
    assert.equal(body.recorded_at, new Date(T0 + 5 * MIN).toISOString());
    assert.equal(tab.save(T0 + 91 * MIN), null);
});

test('play, pause (its save fails), wait, hide: the pause place with the time of the pause', () => {
    const server = fakeServer();
    const tab = fakeTab(server);
    tab.play(T0);
    tab.online = false;
    tab.pause(T0 + 10 * MIN);
    tab.online = true;
    const body = tab.save(T0 + 70 * MIN);
    assert.equal(body.position_ms, 10 * MIN);
    assert.equal(body.recorded_at, new Date(T0 + 10 * MIN).toISOString());
    assert.equal(body.played_ms, 10 * MIN);
    assert.equal(tab.save(T0 + 71 * MIN), null);
});

test('a pause heard of late (the laptop slept) keeps the time the audio last moved', () => {
    const place = placeReached(null, 60000, T0);
    assert.equal(placePaused(place, 60200, T0 + 180 * MIN).at, T0);
    // Moved on well past the last known place: that was reached now.
    assert.deepEqual(placePaused(place, 65000, T0 + 5000), { pos: 65000, at: T0 + 5000 });
    assert.equal(placeReached(place, 60000, T0 + MIN), place, 'not moved');
});

test('played time not acknowledged forces a save, at the time of the place', () => {
    const state = { pos: 60000, finished: false, speed: 1 };
    const args = { touched: true, log: saveLog(state), state, place: { pos: 60000, at: T0 } };
    assert.equal(saveTime({ ...args, playedMs: 0 }), null);
    assert.equal(saveTime({ ...args, playedMs: 4000 }), T0);
    assert.equal(saveTime({ ...args, playedMs: 4000, touched: false }), null, 'never before the reader played or moved');
    assert.equal(saveTime({ ...args, playedMs: 4000, place: { pos: 0, at: 0 } }), null, 'nowhere reached yet');
});

test('a change of finished or speed is saved, without making the place newer', () => {
    const state = { pos: 60000, finished: false, speed: 1 };
    const args = { touched: true, log: saveLog(state), place: { pos: 60000, at: T0 } };
    assert.equal(saveTime({ ...args, state: { ...state, finished: true } }), T0);
    assert.equal(saveTime({ ...args, state: { ...state, speed: 1.5 } }), T0);
    assert.equal(saveTime({ ...args, state: { ...state, pos: 60400 } }), null, 'under a second is the same place');
});

test('a save with no answer yet is not taken as saved, not even back at the saved place', () => {
    const at = (pos) => ({ pos, finished: false, speed: 1 });
    let log = saveSent(saveLog(at(60000)));             // 1: moved to 2:00, no answer
    assert.equal(placeUnsaved(log, at(120000)), true);
    assert.equal(placeUnsaved(log, at(60000)), true, 'the server may have 2:00 by now');
    log = saveSent(log);                                 // 2: back at 1:00
    log = saveAcked(log, 2, at(60000));
    assert.equal(placeUnsaved(log, at(60000)), false);
    assert.equal(saveAcked(log, 1, at(120000)), log, 'an older answer arriving late changes nothing');
    // A mark or a newer place starts over: answers still out no longer count.
    const fresh = saveLog(at(0), saveSent(log));
    assert.equal(placeUnsaved(fresh, at(0)), false);
    assert.equal(saveAcked(fresh, 3, at(60000)), fresh);
});

test('two devices: the paused laptop never takes the phone\'s place back, and moves to it when shown', () => {
    const server = fakeServer();
    const laptop = fakeTab(server);
    laptop.play(T0);
    laptop.pause(T0 + 60 * MIN);                         // laptop: 1:00:00
    assert.equal(server.row.pos, 60 * MIN);
    server.put({ position_ms: 120 * MIN, recorded_at: new Date(T0 + 180 * MIN).toISOString() }, T0 + 180 * MIN);  // phone: 2:00:00
    assert.equal(laptop.save(T0 + 200 * MIN), null);     // laptop tab switched away from
    assert.equal(server.row.pos, 120 * MIN);
    assert.equal(laptop.show(), true);
    assert.equal(laptop.place.pos, 120 * MIN);
    assert.equal(laptop.save(T0 + 201 * MIN), null);
    // Playing on from there is the newest place again.
    laptop.play(T0 + 210 * MIN);
    laptop.pause(T0 + 220 * MIN);
    assert.equal(server.row.pos, 130 * MIN);
    assert.equal(laptop.show(), false);
});

test('two devices, the laptop\'s pause never reached the server: sent late it is stale, and the phone\'s place stays', () => {
    const server = fakeServer();
    const laptop = fakeTab(server);
    laptop.play(T0);
    laptop.online = false;
    laptop.pause(T0 + 60 * MIN);
    server.put({ position_ms: 120 * MIN, recorded_at: new Date(T0 + 180 * MIN).toISOString() }, T0 + 180 * MIN);
    laptop.online = true;
    assert.equal(laptop.save(T0 + 200 * MIN).position_ms, 60 * MIN);
    assert.equal(server.row.pos, 120 * MIN);
    assert.equal(laptop.save(T0 + 201 * MIN), null, 'a stale answer settles it');
    assert.equal(laptop.show(), true, 'the stale answer did not hide the newer place');
    assert.equal(laptop.place.pos, 120 * MIN);
});

test('the server place is newer only when saved after what this page knows and has not saved', () => {
    const p = { position_ms: 1, finished: false, updated_at: new Date(T0).toISOString() };
    assert.equal(serverPlaceNewer(p, { knownAt: T0 - 1000, unsaved: false, placeAt: T0 + MIN }), true, 'this clock running fast does not matter');
    assert.equal(serverPlaceNewer(p, { knownAt: T0, unsaved: false, placeAt: 0 }), false);
    assert.equal(serverPlaceNewer(p, { knownAt: 0, unsaved: true, placeAt: T0 + 1 }), false, 'our unsaved place is the newer one');
    assert.equal(serverPlaceNewer(p, { knownAt: 0, unsaved: true, placeAt: T0 - 1 }), true);
    assert.equal(serverPlaceNewer(null, { knownAt: 0, unsaved: false, placeAt: 0 }), false);
});

test('the resume place carries the time it was reached', () => {
    const server = { position_ms: 50000, finished: false, updated_at: new Date(T0).toISOString() };
    assert.deepEqual(resumePlace(server, null, 180000), { pos: 50000, at: T0 });
    assert.deepEqual(resumePlace(server, { position_ms: 90000, at: T0 + 5 }, 180000), { pos: 90000, at: T0 + 5 });
    assert.deepEqual(resumePlace({ ...server, finished: true }, null, 180000), { pos: 0, at: T0 });
    assert.deepEqual(resumePlace(null, null, 180000), { pos: 0, at: 0 });
});
