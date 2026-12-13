// "Latest position" prompt — the pure pieces shared by the text reader and
// the manga reader (unit-tested in tests/js/latest-position.test.js).
//
// When a chapter is opened and ANOTHER device has read this series more
// recently somewhere else, the reader offers "Chapter 124 · 40% was read on
// Kindle 2 hours ago. Go there?". The server hands the reader that position
// as `latest_position` (see the shared contract); everything here decides
// whether to offer it and remembers the answer, per series, locally.

/** Same chapter: only offer when the positions are this many points apart. */
export const SAME_CHAPTER_POINTS = 5;

/** Date.now() of this browser's last progress write for a series. */
export const lastWriteKey = (novelId) => 'reader_last_write_' + novelId;
/** The `at` of the position the reader already answered (declined or accepted). */
export const declinedKey = (novelId) => 'reader_declined_pos_' + novelId;
/** sessionStorage: the reader is moving to the next / previous chapter itself. */
export const NAV_KEY = 'novarr_reader_nav';
/** sessionStorage: "Go to latest" to another chapter — the position to open at. */
export const ACCEPT_KEY = 'novarr_latest_accept';
/** sessionStorage: "Jump to latest" to another chapter — the message to show there. */
export const NOTICE_KEY = 'novarr_latest_notice';
/** An in-reader navigation marker older than this is ignored. */
const MARKER_TTL_MS = 5 * 60 * 1000;

const num = (v) => (v === null || v === undefined || v === '' || Number.isNaN(Number(v)) ? null : Number(v));

/**
 * Should the reader offer to jump to `position`? The contract's client rule:
 *  1. there is a position, from a known device that is not this one;
 *  2. this browser has no progress for the series newer than it —
 *     `localWriteAgeMs` (ms since our last write) against the position's age
 *     (`age_seconds` when the page was served + `elapsedMs` since then);
 *     relative ages only, never another device's clock;
 *  3. it is somewhere else: another chapter, or this one >= 5 points away
 *     from `localProgress` (this device's position here; none = 0);
 *  4. this exact position (its `at`) was not already declined/answered;
 *  5. its chapter can be opened (downloaded, and the caller says reachable).
 */
export function shouldOffer({
    position,
    deviceId,
    chapterId,
    localProgress = null,
    localWriteAgeMs = null,
    elapsedMs = 0,
    declinedAt = null,
    canOpen = true,
} = {}) {
    if (!position || typeof position !== 'object') return false;
    // 1
    if (!position.device_id || !deviceId || position.device_id === deviceId) return false;
    if (position.chapter_id === null || position.chapter_id === undefined) return false;
    // 5
    if (!canOpen || position.downloaded === false) return false;
    // 4
    if (declinedAt && position.at && String(declinedAt) === String(position.at)) return false;
    // 2
    const writeAge = num(localWriteAgeMs);
    if (writeAge !== null) {
        const positionAgeMs = Math.max(0, num(position.age_seconds) ?? 0) * 1000 + Math.max(0, num(elapsedMs) ?? 0);
        if (writeAge < positionAgeMs) return false;
    }
    // 3
    if (String(position.chapter_id) !== String(chapterId)) return true;
    const theirs = num(position.progress) ?? 0;
    const mine = num(localProgress) ?? 0;
    return Math.abs(theirs - mine) >= SAME_CHAPTER_POINTS;
}

/** "Jump to latest": the same chapter within this many points is already there. */
export const MANUAL_SAME_POINTS = 1;

/**
 * "Jump to latest" (asked for, not offered): where to go, from the
 * server's `position` (the series' latest) and `other` (the place another
 * device left, sent only when `position` is this device's; it carries
 * `ahead`: further on in the series). Returns { decision, target }:
 * `target` is the position the message names and a go goes to (null for
 * 'none' / 'own'). Decisions:
 *  - 'none': no saved position for the series;
 *  - 'go' / 'same' / 'unavailable' for another device's latest position,
 *    when this browser has no newer reading of its own (shouldOffer's rule
 *    2): same = the chapter being read here within MANUAL_SAME_POINTS,
 *    unavailable = its chapter is not downloaded;
 *  - otherwise (the latest is this browser's, or it read more recently)
 *    `other`: in the chapter being read here, go only when it is more than
 *    MANUAL_SAME_POINTS further in; in another chapter, go when it is
 *    ahead (unavailable when not downloaded); else (or no `other`) 'own'.
 * Unlike shouldOffer() it ignores an earlier "Stay here" (the reader is
 * asking now) and the 5-point gap, and a position from an unnamed device is
 * still somewhere to go. `localProgress` is where the reader is now in
 * `chapterId` (none = 0).
 */
export function manualDecision({
    position,
    other = null,
    deviceId,
    chapterId,
    localProgress = null,
    localWriteAgeMs = null,
    elapsedMs = 0,
} = {}) {
    const none = { decision: 'none', target: null };
    const own = { decision: 'own', target: null };
    if (!position || typeof position !== 'object') return none;
    if (position.chapter_id === null || position.chapter_id === undefined) return none;
    const here = (p) => String(p.chapter_id) === String(chapterId);
    const mine = num(localProgress) ?? 0;

    // The latest is this browser's own, or this browser read after it.
    let ours = !!(position.device_id && deviceId && position.device_id === deviceId);
    const writeAge = num(localWriteAgeMs);
    if (!ours && writeAge !== null) {
        const positionAgeMs = Math.max(0, num(position.age_seconds) ?? 0) * 1000 + Math.max(0, num(elapsedMs) ?? 0);
        ours = writeAge < positionAgeMs;
    }

    if (!ours) {
        if (here(position)) {
            const theirs = num(position.progress) ?? 0;
            return { decision: Math.abs(theirs - mine) <= MANUAL_SAME_POINTS ? 'same' : 'go', target: position };
        }
        return { decision: position.downloaded === false ? 'unavailable' : 'go', target: position };
    }

    // Ours: the place another device left, when it is further on.
    if (!other || typeof other !== 'object' || other.chapter_id === null || other.chapter_id === undefined) return own;
    if (here(other)) {
        const theirs = num(other.progress);
        return theirs !== null && theirs - mine > MANUAL_SAME_POINTS ? { decision: 'go', target: other } : own;
    }
    if (other.ahead !== true) return own;
    return { decision: other.downloaded === false ? 'unavailable' : 'go', target: other };
}

/**
 * The "furthest" rules (servers that send `furthest`: the furthest place any
 * OTHER device reached, with `ahead` = further on than where this reader
 * is). Who wrote last no longer matters: a device that only opened an old
 * chapter never sends the others back there, and nothing is offered or
 * jumped to that is behind this reader.
 *
 * "Jump to latest": 'none' (no saved place at all), 'own' (no other device
 * is further on), 'go' / 'unavailable' (its chapter is not downloaded). In
 * this chapter the server's `ahead` is re-checked against `localProgress`
 * (where the reader is now) with MANUAL_SAME_POINTS.
 */
export function furthestManualDecision({ furthest = null, position = null, chapterId, localProgress = null } = {}) {
    const valid = (p) => p && typeof p === 'object' && p.chapter_id !== null && p.chapter_id !== undefined;
    if (!valid(furthest)) return { decision: valid(position) ? 'own' : 'none', target: null };
    if (furthest.ahead !== true) return { decision: 'own', target: null };
    if (String(furthest.chapter_id) === String(chapterId)) {
        const theirs = num(furthest.progress);
        const mine = num(localProgress) ?? 0;
        return theirs !== null && theirs - mine > MANUAL_SAME_POINTS ? { decision: 'go', target: furthest } : { decision: 'own', target: null };
    }
    return { decision: furthest.downloaded === false ? 'unavailable' : 'go', target: furthest };
}

/**
 * The automatic bar, for `furthest`: from a known device that is not this
 * one, ahead, another chapter or >= SAME_CHAPTER_POINTS further in this one,
 * not already answered (its `at`), and openable.
 */
export function shouldOfferFurthest({
    furthest, deviceId, chapterId, localProgress = null, declinedAt = null, canOpen = true,
} = {}) {
    if (!furthest || typeof furthest !== 'object' || furthest.ahead !== true) return false;
    if (!furthest.device_id || !deviceId || furthest.device_id === deviceId) return false;
    if (furthest.chapter_id === null || furthest.chapter_id === undefined) return false;
    if (!canOpen || furthest.downloaded === false) return false;
    if (declinedAt && furthest.at && String(declinedAt) === String(furthest.at)) return false;
    if (String(furthest.chapter_id) !== String(chapterId)) return true;
    const theirs = num(furthest.progress);
    return theirs !== null && theirs - (num(localProgress) ?? 0) >= SAME_CHAPTER_POINTS;
}

/** The message after a check failed (offline, an error, no answer in time). */
export const CHECK_FAILED_MESSAGE = "Couldn't reach the server to check.";

/**
 * The toast / screen-reader message for a "Jump to latest" `decision`
 * (manualDecision(), or 'error'). `ageSeconds` is the position's age now.
 */
export function manualMessage(decision, position, ageSeconds = position?.age_seconds) {
    const device = position?.device_name ? String(position.device_name) : 'another device';
    switch (decision) {
        case 'go': {
            const pct = num(position?.progress);
            const where = positionLabel(position) + (pct !== null ? ` · ${Math.round(pct)}%` : '');
            return `Moved to ${where}, from ${device}, ${relativeTime(ageSeconds)}.`;
        }
        case 'own': return "You're already at the furthest place you've read.";
        case 'same': return `Already there. Last read on ${device}, ${relativeTime(ageSeconds)}.`;
        case 'none': return 'No saved place for this book yet.';
        case 'unavailable': return `The latest place is in ${positionLabel(position)}, which isn't downloaded yet.`;
        default: return CHECK_FAILED_MESSAGE;
    }
}

/** The web reader's URL of a position's chapter (the API's position has none). */
export function withChapterUrl(position) {
    if (!position || position.url || position.chapter_id === null || position.chapter_id === undefined) return position;
    return { ...position, url: '/chapters/' + encodeURIComponent(String(position.chapter_id)) };
}

/** "just now", "5 minutes ago", "2 hours ago", "yesterday", "3 days ago"… */
export function relativeTime(ageSeconds) {
    const s = Math.max(0, num(ageSeconds) ?? 0);
    const plural = (n, unit) => `${n} ${unit}${n === 1 ? '' : 's'} ago`;
    if (s < 60) return 'just now';
    if (s < 3600) return plural(Math.floor(s / 60), 'minute');
    if (s < 86400) return plural(Math.floor(s / 3600), 'hour');
    const days = Math.floor(s / 86400);
    if (days === 1) return 'yesterday';
    if (days < 60) return plural(days, 'day');
    if (days < 365) return plural(Math.floor(days / 30), 'month');
    return plural(Math.floor(days / 365), 'year');
}

/** The chapter as the prompt names it: its label, else "Chapter N". */
export function positionLabel(position) {
    const label = position?.chapter_label ? String(position.chapter_label).trim() : '';
    if (label) return label;
    const n = position?.chapter_number;
    return n === null || n === undefined || n === '' ? 'Another chapter' : 'Chapter ' + n;
}

/**
 * "{label}{ · NN% if 1–99} was read on {device or 'another device'}
 * {relative time}. Go there?" — `ageSeconds` is the position's age now.
 */
export function promptText(position, ageSeconds = position?.age_seconds) {
    const pct = num(position?.progress);
    const where = positionLabel(position) + (pct !== null && pct >= 1 && pct <= 99 ? ` · ${Math.round(pct)}%` : '');
    const device = position?.device_name ? String(position.device_name) : 'another device';
    return `${where} was read on ${device} ${relativeTime(ageSeconds)}. Go there?`;
}

/** The chapter id in a /chapters/{id} URL (absolute or relative), or null. */
export function chapterIdFromUrl(url) {
    const m = String(url ?? '').match(/\/chapters\/(\d+)(?:[/?#]|$)/);
    return m ? parseInt(m[1], 10) : null;
}

// ---- Storage helpers (all guarded: blocked storage throws) ----

function get(storage, key) {
    try { return storage?.getItem(key) ?? null; } catch (e) { return null; }
}
function set(storage, key, value) {
    try { storage?.setItem(key, String(value)); } catch (e) { /* storage blocked */ }
}
function remove(storage, key) {
    try { storage?.removeItem(key); } catch (e) { /* storage blocked */ }
}

/**
 * Whether chapter `id` is the one this page opened as a look-up (`?lookup=1`:
 * a Highlights entry or a full-text search hit; the server sets
 * `state.lookup`). Checking a passage is not reading there, so the reader
 * posts no scroll position for it and does not count it as a local write;
 * any other chapter on the page (appended inline by continuous reading) is
 * tracked as usual.
 */
export function isLookupChapter(state, id) {
    return !!state?.lookup && id !== null && id !== undefined && String(id) === String(state.id);
}

/** Remember that this browser just wrote progress for the series. */
export function markLocalWrite(storage, novelId, now = Date.now()) {
    if (novelId === null || novelId === undefined) return;
    set(storage, lastWriteKey(novelId), now);
}

/** ms since this browser's last progress write for the series, or null. */
export function localWriteAge(storage, novelId, now = Date.now()) {
    const t = num(get(storage, lastWriteKey(novelId)));
    return t === null ? null : now - t;
}

export const readDeclined = (storage, novelId) => get(storage, declinedKey(novelId));
export function rememberAnswered(storage, novelId, position) {
    if (position?.at) set(storage, declinedKey(novelId), position.at);
}

/** The reader is about to open `url` as its own next / previous chapter. */
export function markInReaderNav(session, url, now = Date.now()) {
    const id = chapterIdFromUrl(url);
    if (id === null) return;
    set(session, NAV_KEY, JSON.stringify({ id, t: now }));
}

/**
 * Was this chapter reached by the reader's own next / previous navigation?
 * Reads and clears the marker (one use).
 */
export function consumeInReaderNav(session, chapterId, now = Date.now()) {
    const raw = get(session, NAV_KEY);
    if (raw === null) return false;
    remove(session, NAV_KEY);
    try {
        const v = JSON.parse(raw);
        return String(v?.id) === String(chapterId) && now - Number(v.t) >= 0 && now - Number(v.t) < MARKER_TTL_MS;
    } catch (e) {
        return false;
    }
}

/** "Go to latest" to another chapter: open it at `progress`. */
export function markAccepted(session, position, now = Date.now()) {
    set(session, ACCEPT_KEY, JSON.stringify({ id: position.chapter_id, progress: num(position.progress) ?? 0, t: now }));
}

/**
 * The progress this chapter must open at because "Go to latest" brought us
 * here, or null. Reads and clears the marker (one use).
 */
export function consumeAccepted(session, chapterId, now = Date.now()) {
    const raw = get(session, ACCEPT_KEY);
    if (raw === null) return null;
    remove(session, ACCEPT_KEY);
    try {
        const v = JSON.parse(raw);
        if (String(v?.id) !== String(chapterId) || !(now - Number(v.t) >= 0 && now - Number(v.t) < MARKER_TTL_MS)) return null;
        return Math.max(0, Math.min(100, num(v.progress) ?? 0));
    } catch (e) {
        return null;
    }
}

/**
 * "Jump to latest" to another chapter: the message to show once that
 * chapter has opened (this page, and its toast, are gone by then).
 */
export function markNotice(session, chapterId, text, now = Date.now()) {
    set(session, NOTICE_KEY, JSON.stringify({ id: chapterId, text: String(text), t: now }));
}

/** The message left by markNotice() for this chapter, or null. Reads and clears it (one use). */
export function consumeNotice(session, chapterId, now = Date.now()) {
    const raw = get(session, NOTICE_KEY);
    if (raw === null) return null;
    remove(session, NOTICE_KEY);
    try {
        const v = JSON.parse(raw);
        if (String(v?.id) !== String(chapterId) || !(now - Number(v.t) >= 0 && now - Number(v.t) < MARKER_TTL_MS)) return null;
        return typeof v.text === 'string' ? v.text : null;
    } catch (e) {
        return null;
    }
}

/**
 * The whole decision for one reader open. `accepted` (from consumeAccepted)
 * and `inReaderNav` (consumeInReaderNav) are what the caller already read
 * for this open. Returns { offer, sameChapter }.
 */
export function planLatest({
    position, device, chapterId, novelId, storage,
    localProgress = null, elapsedMs = 0, accepted = null, inReaderNav = false, online = true,
    now = Date.now(), furthest = undefined,
}) {
    // `furthest` given (null included): the page came from a server that
    // sends it, and the bar offers that instead (shouldOfferFurthest); the
    // result then carries `target` (the place the bar would offer).
    const useFurthest = furthest !== undefined;
    const target = useFurthest ? furthest : position;
    const sameChapter = !!target && String(target.chapter_id) === String(chapterId);
    if (accepted !== null || inReaderNav || !online) return useFurthest ? { offer: false, sameChapter, target } : { offer: false, sameChapter };
    if (useFurthest) {
        const offer = shouldOfferFurthest({
            furthest,
            deviceId: device?.id,
            chapterId,
            localProgress,
            declinedAt: readDeclined(storage, novelId),
            canOpen: sameChapter || !!furthest?.url,
        });
        return { offer, sameChapter, target };
    }
    const offer = shouldOffer({
        position,
        deviceId: device?.id,
        chapterId,
        localProgress,
        localWriteAgeMs: localWriteAge(storage, novelId, now),
        elapsedMs,
        declinedAt: readDeclined(storage, novelId),
        canOpen: sameChapter || !!position?.url,
    });
    return { offer, sameChapter };
}
