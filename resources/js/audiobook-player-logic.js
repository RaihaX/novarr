/**
 * The web audiobook player's pure decisions, no DOM: `yarn test:js`
 * (tests/js/audiobook-player.test.js). The DOM glue is
 * resources/js/audiobook-player.js; the data is GET /api/v1/audiobooks/{id}
 * (App\Http\Controllers\Api\V1\AudiobookPresenter).
 *
 * Positions are milliseconds in the WHOLE book. A book is one or more parts
 * ({index, start_ms, duration_ms}) played one after another; chapters
 * ({index, title, start_ms, end_ms}) are whole-book spans.
 */

/** Speeds offered (the API accepts 0.5–3.0). */
export const SPEEDS = [0.75, 1, 1.25, 1.5, 1.75, 2, 2.5, 3];
export const MIN_SPEED = 0.5;
export const MAX_SPEED = 3;

/** Sleep timer choices, in minutes; 'chapter' stops at the end of the current chapter. */
export const SLEEP_CHOICES = [15, 30, 45, 60];
export const SLEEP_END_OF_CHAPTER = 'chapter';

/** Progress is saved this often while playing (and on pause / leaving). */
export const SAVE_INTERVAL_MS = 15000;

/** "Previous chapter" within this far into a chapter goes to the one before; later, to its start. */
export const RESTART_THRESHOLD_MS = 3000;

/** Within this much of the end, a resume starts the book again. */
export const NEAR_END_MS = 5000;

const num = (v) => (Number.isFinite(Number(v)) ? Number(v) : 0);

/** The whole book's length: the end of its last part. */
export function totalDuration(parts) {
    if (!Array.isArray(parts) || parts.length === 0) return 0;
    return parts.reduce((end, p) => Math.max(end, num(p.start_ms) + num(p.duration_ms)), 0);
}

/** A position kept within the book. */
export function clampPosition(positionMs, durationMs) {
    const p = Math.round(num(positionMs));
    return Math.max(0, Math.min(p, Math.max(0, num(durationMs))));
}

/**
 * The part a whole-book position falls in and how far into it:
 * {index, offsetMs} (index into `parts`, sorted by start). The very end
 * belongs to the last part. null without parts.
 */
export function partAt(parts, positionMs) {
    if (!Array.isArray(parts) || parts.length === 0) return null;
    const sorted = [...parts].sort((a, b) => num(a.start_ms) - num(b.start_ms));
    const pos = clampPosition(positionMs, totalDuration(sorted));
    for (let i = 0; i < sorted.length; i++) {
        const start = num(sorted[i].start_ms);
        const end = start + num(sorted[i].duration_ms);
        if (pos < end || i === sorted.length - 1) {
            return { index: i, offsetMs: Math.max(0, Math.min(pos - start, num(sorted[i].duration_ms))) };
        }
    }
    return { index: sorted.length - 1, offsetMs: 0 };
}

/** The whole-book position of $offsetMs into part $index. */
export function positionOf(parts, index, offsetMs) {
    if (!Array.isArray(parts) || !parts[index]) return 0;
    const sorted = [...parts].sort((a, b) => num(a.start_ms) - num(b.start_ms));
    const part = sorted[index];
    return clampPosition(num(part.start_ms) + Math.max(0, Math.min(num(offsetMs), num(part.duration_ms))), totalDuration(sorted));
}

/** The chapter (index into `chapters`) playing at a position, or -1 (none / before the first). */
export function chapterAt(chapters, positionMs) {
    if (!Array.isArray(chapters) || chapters.length === 0) return -1;
    const pos = num(positionMs);
    let found = -1;
    for (let i = 0; i < chapters.length; i++) {
        if (pos >= num(chapters[i].start_ms)) found = i;
        else break;
    }
    // Past the last chapter's end: still the last one.
    return found;
}

/**
 * "Previous chapter": the current chapter's start when more than
 * RESTART_THRESHOLD_MS into it, else the previous chapter's start (the
 * first chapter's start at the beginning).
 */
export function previousChapterTarget(chapters, positionMs, threshold = RESTART_THRESHOLD_MS) {
    const i = chapterAt(chapters, positionMs);
    if (i < 0) return 0;
    const start = num(chapters[i].start_ms);
    if (num(positionMs) - start > threshold || i === 0) return start;
    return num(chapters[i - 1].start_ms);
}

/** Whether previous / next chapter can do anything: only with two chapters or more. */
export function chapterSkipEnabled(chapters) {
    return Array.isArray(chapters) && chapters.length > 1;
}

/** "Next chapter": the next chapter's start, or null in the last one. */
export function nextChapterTarget(chapters, positionMs) {
    if (!Array.isArray(chapters) || chapters.length === 0) return null;
    const i = chapterAt(chapters, positionMs);
    const next = chapters[i + 1];
    return next ? num(next.start_ms) : null;
}

/** Skip by deltaMs (negative = back), kept within the book. */
export function skip(positionMs, deltaMs, durationMs) {
    return clampPosition(num(positionMs) + num(deltaMs), durationMs);
}

/** The speed after $current in SPEEDS (wrapping), for a one-button cycle. */
export function nextSpeed(current) {
    const i = SPEEDS.findIndex((s) => Math.abs(s - num(current)) < 0.001);
    return SPEEDS[(i + 1) % SPEEDS.length];
}

/** A speed the API accepts (0.5–3, two decimals), 1 for nonsense. */
export function normalizeSpeed(speed) {
    const s = Number(speed);
    if (!Number.isFinite(s) || s <= 0) return 1;
    return Math.round(Math.max(MIN_SPEED, Math.min(MAX_SPEED, s)) * 100) / 100;
}

/**
 * A sleep timer: {kind: 'minutes', endsAt} (wall clock, ms) or
 * {kind: 'chapter', stopAtMs} (the current chapter's end, whole-book), or
 * null for "off".
 */
export function startSleepTimer(choice, nowMs, chapters, positionMs) {
    if (choice === SLEEP_END_OF_CHAPTER) {
        const i = chapterAt(chapters, positionMs);
        if (i < 0) return null;
        return { kind: 'chapter', stopAtMs: num(chapters[i].end_ms) };
    }
    const minutes = Number(choice);
    if (!Number.isFinite(minutes) || minutes <= 0) return null;
    return { kind: 'minutes', endsAt: num(nowMs) + minutes * 60000 };
}

/** Whether the timer says stop now. */
export function sleepTimerDue(timer, nowMs, positionMs) {
    if (!timer) return false;
    if (timer.kind === 'minutes') return num(nowMs) >= timer.endsAt;
    if (timer.kind === 'chapter') return num(positionMs) >= timer.stopAtMs - 250;
    return false;
}

/** Milliseconds left on a minutes timer (0 when due), or null for other kinds / off. */
export function sleepRemaining(timer, nowMs) {
    if (!timer || timer.kind !== 'minutes') return null;
    return Math.max(0, timer.endsAt - num(nowMs));
}

/** "1:02:03" past an hour, else "2:03" (negative reads as 0). */
export function formatTime(ms) {
    const total = Math.max(0, Math.floor(num(ms) / 1000));
    const h = Math.floor(total / 3600);
    const m = Math.floor((total % 3600) / 60);
    const s = total % 60;
    const ss = String(s).padStart(2, '0');
    return h > 0 ? `${h}:${String(m).padStart(2, '0')}:${ss}` : `${m}:${ss}`;
}

/** "11 h 27 min" / "27 min" / "45 s" — App\Audiobooks\AudiobookLibrary::humanDuration(). */
export function humanDuration(ms) {
    const seconds = Math.max(0, Math.floor(num(ms) / 1000));
    const h = Math.floor(seconds / 3600);
    const m = Math.floor((seconds % 3600) / 60);
    if (h > 0) return m > 0 ? `${h} h ${m} min` : `${h} h`;
    if (m > 0) return `${m} min`;
    return `${seconds % 60} s`;
}

/**
 * A whole book's length, rounded to the NEAREST minute ("2 min" for 95 s;
 * "45 s" under a minute; "1 h 2 min"): the player's header, next to a
 * slider that shows the seconds — App\Audiobooks\AudiobookLibrary::humanLength().
 * humanDuration() rounds down, as time left should.
 */
export function humanLength(ms) {
    const seconds = Math.max(0, Math.floor(num(ms) / 1000));
    if (seconds < 60) return `${seconds} s`;
    const total = Math.round(seconds / 60);
    const h = Math.floor(total / 60);
    const m = total % 60;
    if (h > 0) return m > 0 ? `${h} h ${m} min` : `${h} h`;
    return `${m} min`;
}

/**
 * Where to start playing: the newer of the server's progress
 * ({position_ms, finished, updated_at}) and this browser's own last save
 * ({position_ms, at}, at in ms), from the start when that one is finished
 * or (almost) at the end.
 */
export function resumePosition(serverProgress, localSave, durationMs) {
    return resumePlace(serverProgress, localSave, durationMs).pos;
}

/** resumePosition() with the time that place was reached: {pos, at} (at in ms, 0 when nothing is saved). */
export function resumePlace(serverProgress, localSave, durationMs) {
    const server = serverProgress && Number.isFinite(Number(serverProgress.position_ms))
        ? { pos: num(serverProgress.position_ms), at: Date.parse(serverProgress.updated_at || '') || 0, finished: !!serverProgress.finished }
        : null;
    const local = localSave && Number.isFinite(Number(localSave.position_ms))
        ? { pos: num(localSave.position_ms), at: num(localSave.at), finished: !!localSave.finished }
        : null;
    let pick = server;
    if (local && (!server || local.at > server.at)) pick = local;
    if (!pick) return { pos: 0, at: 0 };
    const pos = clampPosition(pick.pos, durationMs);
    const over = pick.finished || (num(durationMs) > 0 && num(durationMs) - pos <= NEAR_END_MS);
    return { pos: over ? 0 : pos, at: pick.at };
}

/** The PUT /api/v1/audiobooks/{id}/progress body (played_ms: playedTake()'s `sent`, left out when not given). */
export function progressBody(positionMs, speed, finished, recordedAt, playedMs) {
    const body = { position_ms: Math.max(0, Math.round(num(positionMs))), speed: normalizeSpeed(speed) };
    if (finished !== undefined && finished !== null) body.finished = !!finished;
    if (recordedAt) body.recorded_at = new Date(recordedAt).toISOString();
    if (playedMs !== undefined && playedMs !== null) body.played_ms = Math.max(0, Math.min(MAX_PLAYED_MS, Math.floor(num(playedMs))));
    return body;
}

// --- What to save, and with what time --------------------------------------
//
// The server keeps the place with the newest recorded_at, so a place must
// carry the time it was REACHED: a tab left paused for an hour and then
// hidden would otherwise beat what a phone saved in that hour. And nothing
// is sent unless there is something the server has not acknowledged.
//   place  {pos, at}: where the reader is and when they got there
//   log    {saved: {pos, finished, speed}, sent, acked}: what the server
//          last acknowledged, and the numbers of the last save sent and the
//          last one acknowledged. sent > acked: a save is out, failed, or
//          went with the page; its outcome is unknown, so it is sent again
//          (the same place at the same time: harmless when it had arrived).

/** Places closer than this are the same place. */
export const SAME_PLACE_MS = 1000;

/** The place after the reader got to $positionMs at $nowMs (playing on, a seek); not moved: the time stays. */
export function placeReached(place, positionMs, nowMs) {
    const pos = Math.round(num(positionMs));
    return place && place.pos === pos ? place : { pos, at: num(nowMs) };
}

/**
 * The place once a pause is heard of. Playing on has kept the place up to
 * date (timeupdate, about 4 times a second), so its time is when the audio
 * stopped, give or take that; a laptop that slept through the pause hears
 * of it hours later, and must not claim the place was reached then.
 */
export function placePaused(place, positionMs, nowMs) {
    return place && Math.abs(num(positionMs) - place.pos) < SAME_PLACE_MS ? place : placeReached(place, positionMs, nowMs);
}

/** A log whose $state ({pos, finished, speed}) is what the server has. $previous: the log it replaces, whose answers still out no longer count. */
export function saveLog(state, previous = null) {
    const sent = previous ? previous.sent : 0;
    return { saved: { ...state }, sent, acked: sent };
}

/** The log once one more save goes out; its number is the new log's `sent`. */
export function saveSent(log) {
    return { ...log, sent: log.sent + 1 };
}

/**
 * The log after save number $id, which carried $state, was answered 2xx
 * (`stale` included: the server has a newer place and this one is settled).
 * An answer older than one already in changes nothing. A failed or missing
 * answer is simply never passed here.
 */
export function saveAcked(log, id, state) {
    return id > log.acked ? { ...log, saved: { ...state }, acked: id } : log;
}

/** Whether $state ({pos, finished, speed}) holds anything the server has not acknowledged. */
export function placeUnsaved(log, state) {
    return log.sent > log.acked
        || Math.abs(num(state.pos) - num(log.saved.pos)) >= SAME_PLACE_MS
        || !!state.finished !== !!log.saved.finished
        || Math.abs(num(state.speed) - num(log.saved.speed)) > 0.001;
}

/**
 * The recorded_at (ms) to save $state with, or null: nothing to send.
 * $touched: the reader played or moved on this page. $playedMs: played time
 * not sent yet (playedTake()'s `sent`). The time is always the place's own,
 * also when only the speed changed: that must not make an old place new.
 */
export function saveTime({ touched, log, state, place, playedMs = 0 }) {
    if (!touched || !place || !place.at) return null;
    return placeUnsaved(log, state) || num(playedMs) > 0 ? place.at : null;
}

/**
 * Whether the server's progress is a newer place than this page's, saved by
 * another device. $knownAt: the updated_at (ms) of the last progress this
 * page loaded or had applied, in the server's time, so this device's clock
 * does not matter; a place of ours not saved yet must be older too.
 */
export function serverPlaceNewer(progress, { knownAt, unsaved, placeAt }) {
    const at = Date.parse(progress?.updated_at || '') || 0;
    return at > num(knownAt) && (!unsaved || at > num(placeAt));
}

/** Shown when the server refuses to save the place. */
export const SAVE_FAILED_NOTICE = "Your place isn't being saved. Reload the page to keep listening from here on your other devices.";

/**
 * A progress save was answered with `status`: {failing, notify}. `failing`
 * is the streak to pass in with the next answer; `notify` is true only for
 * the first refusal of a streak (a save goes out every 15 s). 422 is about
 * that one position, not about saving, so it changes nothing. Being offline
 * has no answer and never gets here: the next save catches up.
 */
export function saveStreak(failing, status) {
    if (status >= 200 && status < 300) return { failing: false, notify: false };
    if (status === 422) return { failing, notify: false };
    return { failing: true, notify: !failing };
}

// --- Mark as unread / Mark as finished -------------------------------------
//
// Both are an ordinary progress PUT (the contract the phone apps share):
// unread {position_ms: 0, speed, finished: false, played_ms: 0}; finished
// {position_ms: the stored position, speed, finished: true, played_ms: 0}.
// played_ms: 0 selects the played-time rule, so neither credits listening.

export const MARK_UNREAD = 'unread';
export const MARK_FINISHED = 'finished';

/** "Mark as unread" asks first past this far in (ms); before it, it just does it. */
export const MARK_UNREAD_CONFIRM_MS = 5 * 60 * 1000;

/**
 * The marks to offer for a progress ({position_ms, finished} or null), only
 * those that change something, the main one first: not started
 * [MARK_FINISHED]; in progress [MARK_FINISHED, MARK_UNREAD]; finished
 * [MARK_UNREAD]. Mirrored by App\Audiobooks\ListeningProgress::markOffered().
 */
export function markOffered(progress) {
    if (progress && progress.finished) return [MARK_UNREAD];
    return progress && num(progress.position_ms) > 0 ? [MARK_FINISHED, MARK_UNREAD] : [MARK_FINISHED];
}

/** The PUT body for a mark ($kind MARK_UNREAD / MARK_FINISHED; $storedPositionMs: the server's position, 0 if none). null for an unknown kind. */
export function markBody(kind, storedPositionMs, speed) {
    const s = normalizeSpeed(speed);
    if (kind === MARK_UNREAD) return { position_ms: 0, speed: s, finished: false, played_ms: 0 };
    if (kind === MARK_FINISHED) return { position_ms: Math.max(0, Math.round(num(storedPositionMs))), speed: s, finished: true, played_ms: 0 };
    return null;
}

/** Whether "Mark as unread" asks for a confirmation first: the place ($positionMs) is more than MARK_UNREAD_CONFIRM_MS in. */
export function markUnreadNeedsConfirm(positionMs) {
    return num(positionMs) > MARK_UNREAD_CONFIRM_MS;
}

// --- Time played (the progress PUT's played_ms) ---------------------------
//
// The server credits listening time from played_ms: the real milliseconds
// the audio actually played since this browser's last write it
// acknowledged (App\Audiobooks\ListeningTime). The clock is a plain object,
// never mutated (each function returns a new one):
//   pending   ms played and not yet acknowledged by a 2xx answer
//   inFlight  the part of pending carried by PUTs still waiting for an answer
//   run       the stretch playing now, {since, pos, speed}, or null
// A stretch counts its wall-clock time, but never more than the book moved
// in it at its speed (+ PLAYED_TOLERANCE_MS): a laptop asleep with the
// audio "playing" does not count. Seeks stop the clock first (the glue's
// seekTo()), so a stretch never spans a jump.

/** The API's ceiling for played_ms (a day); more waits for the next PUT. */
export const MAX_PLAYED_MS = 86_400_000;

/** Timer rounding allowed over what the book moved in a stretch. */
export const PLAYED_TOLERANCE_MS = 1000;

/** A clock with nothing played. */
export function playedClock() {
    return { pending: 0, inFlight: 0, run: null };
}

/**
 * Whether an <audio> element (or {paused, ended, seeking, readyState}) is
 * actually playing: not paused, not ended, not seeking, and with data to
 * play (HAVE_FUTURE_DATA or better; buffering drops below it).
 */
export function isActuallyPlaying(media) {
    if (!media) return false;
    return !media.paused && !media.ended && !media.seeking && num(media.readyState) >= 3;
}

/** The ms a finished stretch adds: its wall clock, at most what the book moved at its speed (+ tolerance). */
function stretchMs(run, nowMs, positionMs) {
    const wall = Math.max(0, num(nowMs) - run.since);
    const moved = num(positionMs) - run.pos;
    if (moved <= 0) return 0;
    return Math.max(0, Math.min(wall, moved / run.speed + PLAYED_TOLERANCE_MS));
}

/**
 * The clock after the player's state is known: `playing` starts a stretch
 * (when none runs), not playing ends it into pending. A speed change ends
 * the stretch and starts another at the new speed.
 */
export function playedUpdate(clock, playing, nowMs, positionMs, speed) {
    const c = clock || playedClock();
    const s = normalizeSpeed(speed);
    if (c.run && (!playing || Math.abs(c.run.speed - s) > 0.001)) {
        const ended = { ...c, pending: c.pending + stretchMs(c.run, nowMs, positionMs), run: null };
        return playing ? playedUpdate(ended, true, nowMs, positionMs, s) : ended;
    }
    if (playing && !c.run) return { ...c, run: { since: num(nowMs), pos: num(positionMs), speed: s } };
    return c;
}

/**
 * For a PUT: the running stretch folded into pending (and restarted from
 * now), and `sent`, the whole ms not yet acknowledged nor carried by a PUT
 * still in flight (at most MAX_PLAYED_MS). {clock, sent}; `sent` goes in the
 * body as played_ms and back to playedSettled() with the answer.
 */
export function playedTake(clock, nowMs, positionMs) {
    let c = clock || playedClock();
    if (c.run) {
        c = { ...c, pending: c.pending + stretchMs(c.run, nowMs, positionMs), run: { ...c.run, since: num(nowMs), pos: num(positionMs) } };
    }
    const sent = Math.max(0, Math.min(MAX_PLAYED_MS, Math.floor(c.pending - c.inFlight)));
    return { clock: { ...c, inFlight: c.inFlight + sent }, sent };
}

/** The clock after a PUT that carried `sent` was answered: ok (2xx) drops it, otherwise the next PUT carries it again. */
export function playedSettled(clock, sent, ok) {
    const c = clock || playedClock();
    const n = Math.max(0, num(sent));
    return {
        ...c,
        inFlight: Math.max(0, c.inFlight - n),
        pending: ok ? Math.max(0, c.pending - n) : c.pending,
    };
}

/** Whether a periodic save is due: playing, moved, and SAVE_INTERVAL_MS since the last one. */
export function saveDue(lastSavedAt, nowMs, lastSavedPos, positionMs, interval = SAVE_INTERVAL_MS) {
    if (Math.abs(num(positionMs) - num(lastSavedPos)) < 1000) return false;
    return num(nowMs) - num(lastSavedAt) >= interval;
}

/** Bookmarks sorted by position (then id), as the list shows them. */
export function sortBookmarks(bookmarks) {
    return [...(bookmarks || [])].sort((a, b) => num(a.position_ms) - num(b.position_ms) || num(a.id) - num(b.id));
}

/** A bookmark's label: its note, else the chapter it is in and the time. */
export function bookmarkLabel(bookmark, chapters) {
    const note = bookmark && typeof bookmark.note === 'string' ? bookmark.note.trim() : '';
    if (note) return note;
    const i = chapterAt(chapters, bookmark ? bookmark.position_ms : 0);
    const chapter = i >= 0 ? chapters[i].title : null;
    return chapter ? `${chapter} · ${formatTime(bookmark.position_ms)}` : formatTime(bookmark ? bookmark.position_ms : 0);
}

/** What a keyboard key does on the player page, or null: space, ←/→ (shift: 30 s), j/l. */
export function keyAction(key, shiftKey = false) {
    switch (key) {
        case ' ':
        case 'Spacebar':
        case 'k':
            return { action: 'toggle' };
        case 'ArrowLeft':
        case 'j':
            return { action: 'skip', deltaMs: shiftKey ? -30000 : -15000 };
        case 'ArrowRight':
        case 'l':
            return { action: 'skip', deltaMs: shiftKey ? 30000 : 15000 };
        default:
            return null;
    }
}
