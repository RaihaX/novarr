/**
 * The web audiobook player (resources/views/audiobooks/show.blade.php) —
 * the DOM glue; every decision is in ./audiobook-player-logic.js.
 *
 * One <audio> element plays the book's parts one after another; the
 * scrubber, the chapters and the saved position are whole-book positions,
 * so a book in 40 mp3s plays like one file. Progress is saved through
 * PUT /api/v1/audiobooks/{id}/progress (the web session) every 15 s while
 * playing, on pause, on seeking and when the page is left (fetch keepalive);
 * this browser also keeps its last position locally, and resume starts from
 * whichever of the two is newer. Bookmarks: POST / DELETE …/bookmarks.
 *
 * A save goes out only when the server has not acknowledged what it says,
 * and carries the time the place was reached, not the time it is sent
 * (saveTime()): an idle tab never overwrites what another device saved
 * since. Shown again while paused, the page asks for the saved progress and
 * moves to a newer place (checkLatest()).
 *
 * Each save also carries played_ms: how long the audio actually played
 * (not paused, buffering or seeking; isActuallyPlaying()) and is not yet
 * acknowledged. A 2xx answer drops what that save carried; a failed one
 * leaves it for the next save. The leave-the-page save (keepalive) carries
 * it too, and drops it if its answer still arrives. Kept in memory only:
 * a page closed while the last save fails loses that much.
 *
 * "Mark as unread" / "Mark as finished" (markOffered(), markBody()): the
 * player stops first, saves are held while the write is out (so neither a
 * pause save nor the leave-the-page keepalive can follow it with the old
 * place), and once it is answered the page forgets what it had not sent
 * (position, played time) and shows the new state: unread back at 0, not
 * finished, nothing saved until the reader plays or moves again.
 *
 * Media Session API (lock screen / OS media keys, artwork, chapters as
 * previous / next track), sleep timer (minutes or end of chapter), speed
 * (remembered per browser), keyboard: space, ←/→ (shift: 30 s).
 *
 * Bound per Turbo visit (turbo:load) when the page has #audiobookPlayer;
 * leaving the page saves, stops the audio and unbinds everything.
 */
import { api, messageOf, networkMessage } from './api';
import { confirmDialog } from './confirm';
import { deviceHeaders } from './device';
import { readerStorage } from './reader-storage';
import {
    SPEEDS, SLEEP_END_OF_CHAPTER, totalDuration, clampPosition, partAt, positionOf, chapterAt,
    previousChapterTarget, nextChapterTarget, chapterSkipEnabled, skip, normalizeSpeed, startSleepTimer, sleepTimerDue,
    sleepRemaining, formatTime, resumePlace, resumePosition, progressBody, saveDue, sortBookmarks, bookmarkLabel, keyAction,
    playedClock, isActuallyPlaying, playedUpdate, playedTake, playedSettled,
    SAME_PLACE_MS, placeReached, placePaused, saveLog, saveSent, saveAcked, placeUnsaved, saveTime, serverPlaceNewer,
    MARK_UNREAD, MARK_FINISHED, markOffered, markBody, markUnreadNeedsConfirm, saveStreak, SAVE_FAILED_NOTICE,
} from './audiobook-player-logic';

const toast = (msg, type = 'info') => window.Novarr?.showToast?.(msg, type);
const SPEED_KEY = 'novarr_audiobook_speed';
const localKey = (id) => `novarr_audiobook_pos_${id}`;

function storageGet(key) {
    try { return window.localStorage.getItem(key); } catch { return null; }
}
function storageSet(key, value) {
    try { window.localStorage.setItem(key, value); } catch { /* private window: fine */ }
}

/** This reader's places in this browser (null: storage blocked). */
function placesStorage() {
    try { return readerStorage(window.localStorage); } catch { return null; }
}

let active = null;

export function initAudiobookPlayer() {
    const root = document.getElementById('audiobookPlayer');
    if (!root || root.dataset.bound) return;
    root.dataset.bound = '1';
    const dataEl = document.getElementById('audiobookData');
    let book;
    try { book = JSON.parse(dataEl?.textContent || '{}'); } catch { book = null; }
    if (!book || !Array.isArray(book.parts) || book.parts.length === 0) return;
    active = createPlayer(root, book);
}

/** Leaving the page (Turbo): save where we are, stop, unbind. */
export function teardownAudiobookPlayer() {
    if (active) {
        active.destroy();
        active = null;
    }
}

function createPlayer(root, book) {
    const parts = [...book.parts].sort((a, b) => a.start_ms - b.start_ms);
    const chapters = [...(book.chapters || [])].sort((a, b) => a.start_ms - b.start_ms);
    const duration = totalDuration(parts) || book.duration_ms || 0;
    let bookmarks = sortBookmarks(book.bookmarks);
    // Taken once, now: the last save on the way out is still this reader's.
    const places = placesStorage();
    const rememberPlace = (value) => {
        try { places?.setItem(localKey(book.id), value); } catch { /* storage full: the server has it */ }
    };

    const $ = (sel) => root.querySelector(sel);
    const audio = $('[data-ab-audio]');
    const playBtn = $('[data-ab-play]');
    const scrubber = $('[data-ab-scrubber]');
    const elapsedEl = $('[data-ab-elapsed]');
    const remainingEl = $('[data-ab-remaining]');
    const chapterTitleEl = $('[data-ab-chapter-title]');
    const chapterList = $('[data-ab-chapters]');
    const speedSelect = $('[data-ab-speed]');
    const sleepSelect = $('[data-ab-sleep]');
    const sleepStatus = $('[data-ab-sleep-status]');
    const bookmarkList = $('[data-ab-bookmarks]');
    const bookmarkForm = $('[data-ab-bookmark-form]');
    const statusEl = $('[data-ab-status]');
    const markUnreadBtn = $(`[data-ab-mark="${MARK_UNREAD}"]`);
    const markFinishedBtn = $(`[data-ab-mark="${MARK_FINISHED}"]`);
    const markStateEl = $('[data-ab-mark-state]');

    let partIndex = -1;
    let pendingSeek = null;     // offset (ms) to apply once the part's metadata loads
    let wantPlay = false;
    let speed = normalizeSpeed(storageGet(SPEED_KEY) || 1);
    let sleepTimer = null;
    let lastSaved = { at: Date.now(), pos: -1 };
    let scrubbing = false;
    let finished = !!(book.progress && book.progress.finished);
    // Nothing is saved until the reader has played or moved: opening the
    // page and leaving it must never overwrite the place saved elsewhere.
    let touched = false;
    // Time actually played and not yet acknowledged (played_ms).
    let played = playedClock();
    // Where the reader is and when they got there; what the server acknowledged (set at the start, below).
    let place = null;
    let log = null;
    // updated_at (ms) of the last progress loaded or applied: a later one is another device's.
    let knownAt = Date.parse(book.progress?.updated_at || '') || 0;
    let checking = false;
    let gone = false;
    // The place the server last answered with (a mark as finished keeps it).
    let storedPos = Math.max(0, Number(book.progress?.position_ms) || 0);
    // A mark's write is out: no save may go (it could land after it with the old place).
    let marking = false;
    // Whether the last answered save was refused (the reader is told once per streak).
    let saveFailing = false;
    let inflightSave = null;
    let inflightKeepalive = null;
    const listeners = [];

    const on = (target, type, fn, opts) => {
        target.addEventListener(type, fn, opts);
        listeners.push([target, type, fn, opts]);
    };
    const say = (text) => {
        if (!statusEl) return;
        statusEl.textContent = '';
        requestAnimationFrame(() => { statusEl.textContent = text; });
    };

    // --- Position ----------------------------------------------------------

    // Until a part's metadata has loaded, its pending seek is where we are
    // (currentTime still reads 0 then: saving that would lose the place).
    const position = () => (partIndex < 0 ? 0 : positionOf(parts, partIndex, pendingSeek !== null ? pendingSeek : (audio.currentTime || 0) * 1000));

    // Start or stop the played clock from the element's state (stop: end the stretch whatever the state).
    function syncPlayed(stop = false) {
        played = playedUpdate(played, !stop && isActuallyPlaying(audio), Date.now(), position(), speed);
    }

    const reached = (pos = position()) => { place = placeReached(place, pos, Date.now()); };

    function loadPart(index, offsetMs, play) {
        // A jump or a new part: what played until now ends here.
        syncPlayed(true);
        wantPlay = play;
        if (index === partIndex && audio.readyState >= 1) {
            audio.currentTime = offsetMs / 1000;
            if (play) audio.play().catch(() => {});
            return;
        }
        partIndex = index;
        pendingSeek = offsetMs;
        audio.src = parts[index].url;
        audio.playbackRate = speed;
        audio.load();
    }

    function seekTo(positionMs, play = !audio.paused) {
        if (marking) return;
        touched = true;
        const target = partAt(parts, clampPosition(positionMs, duration));
        if (!target) return;
        loadPart(target.index, target.offsetMs, play);
        const pos = positionOf(parts, target.index, target.offsetMs);
        reached(pos);
        render(pos);
    }

    // --- Rendering ---------------------------------------------------------

    let renderedChapter = -2;
    function render(pos = position()) {
        if (!scrubbing) scrubber.value = String(Math.round(pos));
        elapsedEl.textContent = formatTime(pos);
        remainingEl.textContent = '-' + formatTime(duration - pos);
        scrubber.setAttribute('aria-valuetext', `${formatTime(pos)} of ${formatTime(duration)}`);
        const ci = chapterAt(chapters, pos);
        if (ci !== renderedChapter) {
            renderedChapter = ci;
            chapterTitleEl.textContent = ci >= 0 ? chapters[ci].title : '';
            chapterList?.querySelectorAll('[data-ab-chapter]').forEach((li) => {
                const current = Number(li.dataset.abChapter) === ci;
                li.classList.toggle('is-current', current);
                const btn = li.querySelector('button');
                if (current) btn?.setAttribute('aria-current', 'true'); else btn?.removeAttribute('aria-current');
            });
            updateMediaMetadata(ci);
        }
        if (sleepTimer && sleepTimer.kind === 'minutes' && sleepStatus) {
            const left = sleepRemaining(sleepTimer, Date.now());
            sleepStatus.textContent = left !== null ? `Stops in ${formatTime(left)}` : '';
        }
        updatePositionState(pos);
        renderMarks(pos);
    }

    function renderPlaying() {
        const playing = !audio.paused;
        playBtn.setAttribute('aria-pressed', playing ? 'true' : 'false');
        playBtn.setAttribute('aria-label', playing ? 'Pause' : 'Play');
        playBtn.classList.toggle('is-playing', playing);
        if ('mediaSession' in navigator) navigator.mediaSession.playbackState = playing ? 'playing' : 'paused';
    }

    function renderBookmarks() {
        if (!bookmarkList) return;
        bookmarkList.innerHTML = '';
        const empty = root.querySelector('[data-ab-bookmarks-empty]');
        if (empty) empty.hidden = bookmarks.length > 0;
        for (const b of bookmarks) {
            const li = document.createElement('li');
            li.className = 'ab-bookmark';
            const jump = document.createElement('button');
            jump.type = 'button';
            jump.className = 'ab-bookmark-jump';
            jump.innerHTML = '<span class="ab-bookmark-time mono-num"></span><span class="ab-bookmark-label"></span>';
            jump.querySelector('.ab-bookmark-time').textContent = formatTime(b.position_ms);
            jump.querySelector('.ab-bookmark-label').textContent = bookmarkLabel(b, chapters);
            jump.addEventListener('click', () => { seekTo(b.position_ms, true); save(); });
            const del = document.createElement('button');
            del.type = 'button';
            del.className = 'btn btn-sm btn-ghost ab-bookmark-delete';
            del.setAttribute('aria-label', `Delete bookmark at ${formatTime(b.position_ms)}`);
            del.textContent = 'Delete';
            del.addEventListener('click', () => deleteBookmark(b));
            li.append(jump, del);
            bookmarkList.append(li);
        }
    }

    // --- Saving ------------------------------------------------------------

    function save(opts = {}) {
        if (partIndex < 0 || !touched || marking) return Promise.resolve();
        const pos = position();
        const taken = playedTake(played, Date.now(), pos);
        const at = saveTime({ touched, log, state: { pos, finished, speed }, place, playedMs: taken.sent });
        if (at === null) return Promise.resolve();
        const p = sendSave(pos, at, taken, opts);
        if (!opts.keepalive) {
            inflightSave = p;
            p.finally(() => { if (inflightSave === p) inflightSave = null; });
        }
        return p;
    }

    async function sendSave(pos, at, taken, { keepalive = false, markFinished } = {}) {
        played = taken.clock;
        const sent = taken.sent;
        const body = progressBody(pos, speed, markFinished ?? (finished ? true : undefined), at, sent);
        if (markFinished === undefined && finished && pos < duration - 5000) {
            // Listening again after finishing: no longer finished.
            finished = false;
            body.finished = false;
        }
        lastSaved = { at: Date.now(), pos };
        rememberPlace(JSON.stringify({ position_ms: pos, at, finished }));
        log = saveSent(log);
        const id = log.sent;
        const state = { pos, finished, speed };
        try {
            if (keepalive) {
                inflightKeepalive = fetch(`/api/v1/audiobooks/${book.id}/progress`, {
                    method: 'PUT',
                    keepalive: true,
                    credentials: 'same-origin',
                    headers: {
                        'Content-Type': 'application/json',
                        Accept: 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
                        ...deviceHeaders(),
                    },
                    body: JSON.stringify(body),
                }).then(async (res) => {
                    played = playedSettled(played, sent, res.ok);
                    if (res.ok) noteSaved(id, state, await res.json().catch(() => null));
                }, () => { played = playedSettled(played, sent, false); });
                return;
            }
            const r = await putProgress(body);
            played = playedSettled(played, sent, r.ok);
            if (r.ok) noteSaved(id, state, r.data);
            noteSaveAnswer(r.status);
        } catch {
            // Offline: the local save keeps the place; the next save catches up (played_ms too).
            played = playedSettled(played, sent, false);
        }
    }

    // A save was accepted. `stale`: another device has a newer place; knownAt
    // stays, so checkLatest() still sees that place as new.
    function noteSaved(id, state, data) {
        if (id <= log.acked) return; // a later save's answer, a mark or a newer place came first
        log = saveAcked(log, id, state);
        if (!data?.progress) return;
        storedPos = Math.max(0, Number(data.progress.position_ms) || 0);
        if (!data.stale) knownAt = Math.max(knownAt, Date.parse(data.progress.updated_at || '') || 0);
    }

    // A refused save (signed out, page expired, server trouble) is said out
    // loud: listening on would otherwise lose the place without a word. The
    // toast is an alert, so screen readers hear it too.
    function noteSaveAnswer(status) {
        const next = saveStreak(saveFailing, status);
        saveFailing = next.failing;
        if (next.notify) toast(SAVE_FAILED_NOTICE, 'danger');
    }

    const putProgress = (body) => api('PUT', `/api/v1/audiobooks/${book.id}/progress`, body, undefined, deviceHeaders());

    // --- A newer place from another device ----------------------------------

    // Playing, or about to once the next part has loaded.
    const isBusy = () => gone || marking || scrubbing || !audio.paused || (wantPlay && pendingSeek !== null);

    // The page is shown again: when paused, go to a place another device saved since.
    async function checkLatest() {
        if (checking || isBusy()) return;
        checking = true;
        try {
            // Our own save may still be out: let it land first.
            await Promise.all([inflightSave, inflightKeepalive].map((p) => (p ? p.catch(() => {}) : null)));
            const r = await api('GET', `/api/v1/audiobooks/${book.id}`);
            // Asked while paused, but the reader may have pressed play since: never move then.
            if (r.ok && !isBusy()) applyLatest(r.data?.audiobook?.progress);
        } catch { /* offline: stay here */ } finally {
            checking = false;
        }
    }

    function applyLatest(progress) {
        const unsaved = placeUnsaved(log, { pos: position(), finished, speed });
        if (!serverPlaceNewer(progress, { knownAt, unsaved, placeAt: place.at })) return;
        const { pos, at } = resumePlace(progress, null, duration);
        const moved = Math.abs(pos - position()) >= SAME_PLACE_MS;
        const nowFinished = !!progress.finished && !finished;
        finished = !!progress.finished;
        storedPos = Math.max(0, Number(progress.position_ms) || 0);
        knownAt = at;
        if (moved) {
            const target = partAt(parts, pos);
            loadPart(target.index, target.offsetMs, false);
        }
        // As on opening the page: nothing to save until the reader plays or moves.
        touched = false;
        place = { pos, at };
        log = saveLog({ pos, finished, speed }, log);
        lastSaved = { at: Date.now(), pos };
        rememberPlace(JSON.stringify({ position_ms: storedPos, at, finished }));
        render(pos);
        if (!moved && !nowFinished) return;
        const text = nowFinished ? 'Finished on another device.' : `Moved to your latest place, ${formatTime(pos)}.`;
        toast(text);
        say(text);
    }

    // --- Mark as unread / finished -----------------------------------------

    function renderMarks(pos = position()) {
        const offer = markOffered({ position_ms: Math.max(storedPos, pos), finished });
        if (markUnreadBtn) markUnreadBtn.hidden = !offer.includes(MARK_UNREAD);
        if (markFinishedBtn) markFinishedBtn.hidden = !offer.includes(MARK_FINISHED);
        if (markStateEl) markStateEl.hidden = !finished;
    }

    async function mark(kind) {
        if (marking) return;
        if (kind === MARK_UNREAD && markUnreadNeedsConfirm(Math.max(storedPos, position()))) {
            const ok = await confirmDialog('Forget where you are in this audiobook? It starts again from the beginning and is no longer in progress. Time already listened stays in your stats.', {
                title: 'Mark as unread', confirmText: 'Mark as unread',
            });
            if (!ok) return;
        }
        // Stop first, hold every save, and let a save already out land before the mark.
        marking = true;
        for (const b of [markUnreadBtn, markFinishedBtn]) if (b) b.disabled = true;
        pause();
        syncPlayed(true);
        await Promise.all([inflightSave, inflightKeepalive].map((p) => (p ? p.catch(() => {}) : null)));
        const body = markBody(kind, kind === MARK_FINISHED ? storedPos : 0, speed);
        try {
            const r = await putProgress(body);
            if (!r.ok) {
                toast(messageOf(r, kind === MARK_UNREAD ? 'It could not be marked as unread' : 'It could not be marked as finished'), 'danger');
                return;
            }
            noteSaveAnswer(r.status);
            applyMark(kind, r.data?.progress);
            const text = kind === MARK_UNREAD ? 'Marked as unread: it starts from the beginning.' : 'Marked as finished.';
            toast(text, 'success');
            say(text);
        } catch (err) {
            toast(networkMessage(err, kind === MARK_UNREAD ? 'It could not be marked as unread' : 'It could not be marked as finished'), 'danger');
        } finally {
            marking = false;
            for (const b of [markUnreadBtn, markFinishedBtn]) if (b) b.disabled = false;
        }
    }

    // The page takes the mark's state and forgets what it had not sent.
    function applyMark(kind, progress) {
        const unread = kind === MARK_UNREAD;
        finished = !unread;
        storedPos = Math.max(0, Number(progress?.position_ms ?? (unread ? 0 : storedPos)) || 0);
        if (unread) {
            const start = partAt(parts, 0);
            if (start) loadPart(start.index, start.offsetMs, false);
        }
        played = playedClock();
        touched = false;
        const pos = unread ? 0 : position();
        lastSaved = { at: Date.now(), pos };
        const markedAt = Date.parse(progress?.updated_at || '') || 0;
        knownAt = Math.max(knownAt, markedAt);
        place = { pos, at: markedAt || Date.now() };
        log = saveLog({ pos, finished, speed }, log);
        rememberPlace(JSON.stringify({ position_ms: unread ? 0 : storedPos, at: Date.now(), finished }));
        render(pos);
        renderPlaying();
    }

    // --- Bookmarks ---------------------------------------------------------

    async function addBookmark(note) {
        const pos = position();
        try {
            const r = await api('POST', `/api/v1/audiobooks/${book.id}/bookmarks`, { position_ms: pos, note: note || null });
            if (!r.ok) { toast(messageOf(r, 'The bookmark could not be saved'), 'danger'); return; }
            bookmarks = sortBookmarks([...bookmarks, r.data.bookmark]);
            renderBookmarks();
            say(`Bookmark added at ${formatTime(pos)}.`);
        } catch (err) {
            toast(networkMessage(err, 'The bookmark could not be saved'), 'danger');
        }
    }

    async function deleteBookmark(b) {
        try {
            const r = await api('DELETE', `/api/v1/audiobooks/${book.id}/bookmarks/${b.id}`);
            if (!r.ok && r.status !== 404) { toast(messageOf(r, 'The bookmark could not be deleted'), 'danger'); return; }
            bookmarks = bookmarks.filter((x) => x.id !== b.id);
            renderBookmarks();
            say('Bookmark deleted.');
        } catch (err) {
            toast(networkMessage(err, 'The bookmark could not be deleted'), 'danger');
        }
    }

    // --- Media Session -----------------------------------------------------

    function updateMediaMetadata(ci) {
        if (!('mediaSession' in navigator) || typeof window.MediaMetadata !== 'function') return;
        const artwork = book.cover_url ? [{ src: book.cover_url, sizes: '480x720', type: 'image/jpeg' }] : [];
        navigator.mediaSession.metadata = new window.MediaMetadata({
            title: ci >= 0 ? chapters[ci].title : book.title,
            artist: book.author || book.narrator || '',
            album: book.title,
            artwork,
        });
    }

    function updatePositionState(pos) {
        if (!('mediaSession' in navigator) || typeof navigator.mediaSession.setPositionState !== 'function' || duration <= 0) return;
        try {
            navigator.mediaSession.setPositionState({ duration: duration / 1000, playbackRate: speed, position: Math.min(pos, duration) / 1000 });
        } catch { /* some browsers refuse while loading */ }
    }

    function bindMediaSession() {
        if (!('mediaSession' in navigator)) return;
        const ms = navigator.mediaSession;
        const handlers = {
            play: () => play(),
            pause: () => pause(),
            seekbackward: (d) => seekTo(skip(position(), -1000 * (d?.seekOffset || 15), duration)),
            seekforward: (d) => seekTo(skip(position(), 1000 * (d?.seekOffset || 30), duration)),
            seekto: (d) => { if (d && Number.isFinite(d.seekTime)) seekTo(d.seekTime * 1000); },
            previoustrack: () => previousChapter(),
            nexttrack: () => nextChapter(),
        };
        for (const [action, fn] of Object.entries(handlers)) {
            try { ms.setActionHandler(action, fn); } catch { /* not supported here */ }
        }
    }

    function unbindMediaSession() {
        if (!('mediaSession' in navigator)) return;
        for (const action of ['play', 'pause', 'seekbackward', 'seekforward', 'seekto', 'previoustrack', 'nexttrack']) {
            try { navigator.mediaSession.setActionHandler(action, null); } catch { /* fine */ }
        }
    }

    // --- Controls ----------------------------------------------------------

    function play() {
        if (marking) return;
        touched = true;
        wantPlay = true;
        audio.play().catch(() => {});
    }

    function pause() {
        wantPlay = false;
        audio.pause();
    }

    function setSpeed(value) {
        syncPlayed(true);
        speed = normalizeSpeed(value);
        audio.playbackRate = speed;
        storageSet(SPEED_KEY, String(speed));
        if (speedSelect) speedSelect.value = String(speed);
        syncPlayed();
    }

    function setSleep(choice) {
        sleepTimer = choice ? startSleepTimer(choice, Date.now(), chapters, position()) : null;
        if (sleepStatus) {
            sleepStatus.textContent = !sleepTimer ? '' : sleepTimer.kind === 'chapter' ? `Stops at the end of this ${root.dataset.abTrack === 'part' ? 'part' : 'chapter'}` : `Stops in ${formatTime(sleepRemaining(sleepTimer, Date.now()))}`;
        }
        say(sleepTimer ? sleepStatus.textContent : 'Sleep timer off.');
    }

    // Speed options (the select is rendered empty; SPEEDS is the one list).
    if (speedSelect) {
        speedSelect.innerHTML = '';
        for (const s of SPEEDS) {
            const opt = document.createElement('option');
            opt.value = String(s);
            opt.textContent = `${s}×`;
            speedSelect.append(opt);
        }
        if (!SPEEDS.includes(speed)) speed = 1;
        speedSelect.value = String(speed);
        on(speedSelect, 'change', () => setSpeed(speedSelect.value));
    }

    on(playBtn, 'click', () => (audio.paused ? play() : pause()));
    root.querySelectorAll('[data-ab-skip]').forEach((btn) => {
        on(btn, 'click', () => seekTo(skip(position(), Number(btn.dataset.abSkip) * 1000, duration)));
    });
    // One track (or none): previous / next have nothing to go to.
    const canSkipChapters = chapterSkipEnabled(chapters);
    function previousChapter() {
        if (canSkipChapters) seekTo(previousChapterTarget(chapters, position()));
    }
    function nextChapter() {
        if (!canSkipChapters) return;
        const t = nextChapterTarget(chapters, position());
        if (t !== null) seekTo(t);
    }
    ['[data-ab-prev-chapter]', '[data-ab-next-chapter]'].forEach((sel) => {
        const btn = $(sel);
        if (!btn) return;
        btn.disabled = !canSkipChapters;
        if (canSkipChapters) btn.removeAttribute('aria-disabled');
        else btn.setAttribute('aria-disabled', 'true');
    });
    on($('[data-ab-prev-chapter]'), 'click', previousChapter);
    on($('[data-ab-next-chapter]'), 'click', nextChapter);
    chapterList?.querySelectorAll('[data-ab-chapter] button').forEach((btn) => {
        on(btn, 'click', () => {
            const ch = chapters[Number(btn.closest('[data-ab-chapter]').dataset.abChapter)];
            if (ch) { seekTo(ch.start_ms, true); save(); }
        });
    });

    scrubber.max = String(Math.max(1, duration));
    on(scrubber, 'input', () => {
        scrubbing = true;
        elapsedEl.textContent = formatTime(Number(scrubber.value));
        remainingEl.textContent = '-' + formatTime(duration - Number(scrubber.value));
    });
    on(scrubber, 'change', () => {
        scrubbing = false;
        seekTo(Number(scrubber.value));
        save();
    });

    if (markUnreadBtn) on(markUnreadBtn, 'click', () => mark(MARK_UNREAD));
    if (markFinishedBtn) on(markFinishedBtn, 'click', () => mark(MARK_FINISHED));

    if (sleepSelect) on(sleepSelect, 'change', () => setSleep(sleepSelect.value === '' ? null : (sleepSelect.value === SLEEP_END_OF_CHAPTER ? SLEEP_END_OF_CHAPTER : Number(sleepSelect.value))));

    if (bookmarkForm) {
        on(bookmarkForm, 'submit', (e) => {
            e.preventDefault();
            const input = bookmarkForm.querySelector('input[name="note"]');
            addBookmark(input ? input.value.trim() : '');
            if (input) input.value = '';
        });
    }

    on(document, 'keydown', (e) => {
        const tag = (e.target && e.target.tagName) || '';
        if (e.defaultPrevented || e.metaKey || e.ctrlKey || e.altKey || /^(INPUT|TEXTAREA|SELECT|BUTTON)$/.test(tag) || e.target?.isContentEditable) return;
        const act = keyAction(e.key, e.shiftKey);
        if (!act) return;
        e.preventDefault();
        if (act.action === 'toggle') { if (audio.paused) play(); else pause(); }
        if (act.action === 'skip') seekTo(skip(position(), act.deltaMs, duration));
    });

    // --- Audio events ------------------------------------------------------

    on(audio, 'loadedmetadata', () => {
        audio.playbackRate = speed;
        if (pendingSeek !== null) {
            audio.currentTime = pendingSeek / 1000;
            pendingSeek = null;
        }
        if (wantPlay) audio.play().catch(() => {});
    });
    on(audio, 'play', renderPlaying);
    on(audio, 'pause', () => { renderPlaying(); syncPlayed(); place = placePaused(place, position(), Date.now()); save(); });
    // The played clock runs only while the audio really plays.
    for (const type of ['playing', 'waiting', 'stalled', 'seeking', 'seeked', 'ended', 'emptied', 'canplay']) {
        on(audio, type, () => syncPlayed());
    }
    on(audio, 'ratechange', () => { if (Math.abs(audio.playbackRate - speed) > 0.001) audio.playbackRate = speed; });
    on(audio, 'timeupdate', () => {
        const pos = position();
        syncPlayed();
        if (isActuallyPlaying(audio)) reached(pos);
        render(pos);
        if (sleepTimerDue(sleepTimer, Date.now(), pos)) {
            sleepTimer = null;
            if (sleepSelect) sleepSelect.value = '';
            if (sleepStatus) sleepStatus.textContent = '';
            pause();
            say('Sleep timer: paused.');
            return;
        }
        if (!audio.paused && saveDue(lastSaved.at, Date.now(), lastSaved.pos, pos)) save();
    });
    on(audio, 'ended', () => {
        if (partIndex < parts.length - 1) {
            loadPart(partIndex + 1, 0, true);
            return;
        }
        finished = true;
        reached();
        renderPlaying();
        renderMarks();
        save({ markFinished: true });
        say('Finished.');
    });
    on(audio, 'error', () => {
        if (!audio.src) return;
        say('This part could not be played. Reload the page to try again.');
        toast('The audio could not be loaded (the link may have expired: reload the page).', 'danger');
    });

    on(document, 'visibilitychange', () => {
        if (document.visibilityState === 'hidden') save({ keepalive: true });
        else checkLatest();
    });
    on(window, 'pagehide', () => save({ keepalive: true }));

    // --- Start -------------------------------------------------------------

    let local = null;
    try { local = JSON.parse(places?.getItem(localKey(book.id)) || 'null'); } catch { local = null; }
    place = resumePlace(book.progress, local, duration);
    const resumeAt = place.pos;
    // What the server has, as the page would show it: this browser's own newer place is not saved yet.
    log = saveLog({ pos: resumePosition(book.progress, null, duration), finished, speed });
    const startAt = partAt(parts, resumeAt);
    partIndex = startAt.index;
    pendingSeek = startAt.offsetMs;
    audio.preload = 'metadata';
    audio.src = parts[startAt.index].url;
    audio.playbackRate = speed;
    lastSaved = { at: Date.now(), pos: resumeAt };
    render(resumeAt);
    renderPlaying();
    renderBookmarks();
    bindMediaSession();
    if (resumeAt > 0) say(`Resuming at ${formatTime(resumeAt)}.`);

    return {
        destroy() {
            syncPlayed(true);
            save({ keepalive: true });
            gone = true;
            audio.pause();
            unbindMediaSession();
            for (const [target, type, fn, opts] of listeners) target.removeEventListener(type, fn, opts);
            audio.removeAttribute('src');
            audio.load();
        },
    };
}
