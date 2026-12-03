/**
 * The reader's automatic read mark — the pure decisions, no DOM:
 * `yarn test:js` (tests/js/read-mark-logic.test.js). The DOM glue is
 * resources/js/reader/automark.js.
 *
 * A chapter is marked read by itself only once its end has been reached AND
 * it has been the chapter on screen, with the page visible, for at least the
 * time a very fast reader would need for it. Jumping to the end (End key, a
 * contents link, a short chapter that fits on the screen) is not reading it.
 * Explicit marks ("Mark read", "Mark to here"…) never go through this.
 */

/** A very fast reading pace: the minimum time is the chapter read at this speed. */
export const FAST_WPM = 1500;
/** Bounds of the minimum time, in seconds. */
export const MIN_READ_SECONDS = 4;
export const MAX_READ_SECONDS = 30;
/** A position at or past this (0–100) is the chapter's end (App\Services\ReadState::FINISHED_PROGRESS). */
export const END_PCT = 98;

/** Seconds a chapter of `words` words must be on screen before it can be marked read. */
export function minReadSeconds(words) {
    const n = Number(words);
    const secs = Number.isFinite(n) && n > 0 ? (n / FAST_WPM) * 60 : 0;
    return Math.min(MAX_READ_SECONDS, Math.max(MIN_READ_SECONDS, secs));
}

/** Is a position (0–100 through the chapter) its end? */
export const endReached = (pct) => Number(pct) >= END_PCT;

/**
 * Whether to mark the chapter read now: its end is reached and it has been
 * on screen (visible) for at least minReadSeconds(words).
 */
export function shouldAutoMark({ words, visibleSeconds, endReached: atEnd }) {
    return !!atEnd && Number(visibleSeconds) >= minReadSeconds(words);
}

/** Seconds still needed before the chapter may be marked (0 when the time is up). */
export function secondsLeft(words, visibleSeconds) {
    return Math.max(0, minReadSeconds(words) - (Number(visibleSeconds) || 0));
}

/**
 * Per-chapter clocks of visible time. Only the current chapter's clock runs,
 * and only while the page is visible. `now` returns milliseconds.
 */
export function createReadClock(now = () => Date.now(), visible = true) {
    const spent = new Map();   // chapter id -> ms counted so far
    let current = null;
    let since = visible ? now() : null;   // when counting (re)started; null = paused

    function settle() {
        if (current !== null && since !== null) {
            const t = now();
            spent.set(current, (spent.get(current) || 0) + (t - since));
            since = t;
        }
    }

    return {
        /** Chapter `id` becomes the one on screen: its own clock runs from here. */
        focus(id) {
            if (id === current) return;
            settle();
            current = id;
            if (since !== null) since = now();
        },
        /** The page became visible / hidden: hidden time is not counted. */
        setVisible(isVisible) {
            settle();
            since = isVisible ? (since ?? now()) : null;
        },
        /** Visible seconds counted for chapter `id`. */
        seconds(id) {
            settle();
            return (spent.get(id) || 0) / 1000;
        },
        get current() { return current; },
    };
}
