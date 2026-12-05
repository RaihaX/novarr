// "Jump to latest" and the automatic re-check, shared by the text reader
// (reader/latest.js) and the manga reader (manga-reader/index.js).
//
// The automatic bar is decided once, at page load, from the position
// embedded in the page; it sometimes does not appear (the page was served
// before the other device's write, or came back from a tab left in the
// background). So the reader can ask on demand ("Jump to latest", always a
// fresh answer from GET /api/v1/novels/{id}/position), and the automatic
// check runs again with fresh data when the page comes back after a while.
//
// Everything that touches the page is passed in, so this is unit-tested with
// fakes (tests/js/latest-check.test.js).
import {
    manualDecision, manualMessage, shouldOffer, localWriteAge, readDeclined,
    withChapterUrl, CHECK_FAILED_MESSAGE,
} from './latest-position.js';

/** How long a check waits for the server. */
export const CHECK_TIMEOUT_MS = 8000;
/** Hidden at least this long, the page asks again when it is shown. */
export const RECHECK_AFTER_HIDDEN_MS = 60 * 1000;

/**
 * GET the series' latest position: {ok: true, position, other} (null =
 * none; `other` is the place another device left, sent only when
 * `position` is this browser's), or {ok: false} when offline, on an error
 * or after `timeoutMs`.
 * `api` is resources/js/api.js's api() (the web session signs it in).
 */
export async function fetchLatestPosition(api, novelId, { timeoutMs = CHECK_TIMEOUT_MS, signal = null, online = true } = {}) {
    if (!online) return { ok: false };
    const ctl = new AbortController();
    const timer = setTimeout(() => ctl.abort(), timeoutMs);
    const onAbort = () => ctl.abort();
    signal?.addEventListener('abort', onAbort, { once: true });
    try {
        const r = await api('GET', `/api/v1/novels/${encodeURIComponent(String(novelId))}/position`, undefined, ctl.signal);
        if (!r?.ok || !r.data || typeof r.data !== 'object' || !('position' in r.data)) return { ok: false };
        return { ok: true, position: withChapterUrl(r.data.position ?? null), other: withChapterUrl(r.data.other ?? null) };
    } catch (e) {
        return { ok: false };
    } finally {
        clearTimeout(timer);
        signal?.removeEventListener('abort', onAbort);
    }
}

/**
 * @param {object} o
 * @param {number|string} o.novelId
 * @param {Storage|null} o.storage        localStorage (last write, answered positions)
 * @param {AbortSignal} o.signal          this visit's lifetime
 * @param {() => string|null} o.deviceId  this browser's device id
 * @param {() => {chapterId: *, progress: number|null}} o.current  where the reader is now
 * @param {() => (resume?: boolean) => void} o.hold  stop this tab's own position
 *        writes; returns the release (resume = schedule the usual write again)
 * @param {(position: object) => void} o.goTo        the reader's goToPosition()
 * @param {(position: object) => void} o.offer       show the automatic bar
 * @param {() => boolean} o.barOpen       the automatic bar is showing
 * @param {(text: string, type: string) => void} o.notify  toast + live region
 * @param {(opts: object) => Promise<{ok: boolean, position?: object|null}>} o.fetchPosition
 * @param {() => boolean} [o.online]
 * @param {HTMLButtonElement|null} [o.button]  "Jump to latest", disabled while a check runs
 * @param {() => number} [o.now]
 */
export function createLatestCheck({
    novelId, storage, signal, deviceId, current, hold, goTo, offer, barOpen, notify, fetchPosition,
    online = () => true, button = null, now = () => Date.now(),
}) {
    let manualRunning = false;
    let autoRunning = false;

    function setBusy(busy) {
        if (!button) return;
        button.disabled = busy;
        button.setAttribute('aria-busy', busy ? 'true' : 'false');
    }

    async function manual() {
        if (manualRunning || signal?.aborted) return null;
        manualRunning = true;
        setBusy(true);
        // From asking to going, this tab must not write its own place: the
        // server would answer with (or the go would be overtaken by) it.
        const release = hold();
        let decision = 'error';
        try {
            const res = await fetchPosition({ signal, online: online() });
            if (signal?.aborted) return null;
            if (!res.ok) {
                notify(CHECK_FAILED_MESSAGE, 'warning');
                return decision;
            }
            const here = current();
            const plan = manualDecision({
                position: res.position,
                other: res.other ?? null,
                deviceId: deviceId(),
                chapterId: here.chapterId,
                localProgress: here.progress,
                localWriteAgeMs: localWriteAge(storage, novelId, now()),
            });
            decision = plan.decision;
            const text = manualMessage(decision, plan.target);
            if (decision === 'go') {
                // goTo() remembers the target (`position` or `other`) as
                // answered, so the bar does not ask about it again, and holds
                // writes itself until it has moved; it shows `text` where the
                // reader lands.
                goTo(plan.target, { notice: text });
            } else {
                notify(text, decision === 'unavailable' ? 'warning' : 'info');
            }
            return decision;
        } finally {
            release();
            manualRunning = false;
            if (!signal?.aborted) setBusy(false);
        }
    }

    async function automatic() {
        if (manualRunning || autoRunning || signal?.aborted || barOpen() || !online()) return false;
        autoRunning = true;
        try {
            const res = await fetchPosition({ signal, online: online() });
            // A manual check started meanwhile answers instead.
            if (signal?.aborted || manualRunning || barOpen() || !res.ok) return false;
            const position = res.position;
            const here = current();
            const ok = shouldOffer({
                position,
                deviceId: deviceId(),
                chapterId: here.chapterId,
                localProgress: here.progress,
                localWriteAgeMs: localWriteAge(storage, novelId, now()),
                declinedAt: readDeclined(storage, novelId),
                canOpen: !!position?.url,
            });
            if (ok) offer(position);
            return ok;
        } finally {
            autoRunning = false;
        }
    }

    /** `{manual: true}`: "Jump to latest"; otherwise the automatic check (bar, not toast). */
    function checkLatestNow({ manual: isManual = false } = {}) {
        return isManual ? manual() : automatic();
    }

    /**
     * Run the automatic check again when the page is shown after at least
     * RECHECK_AFTER_HIDDEN_MS hidden, and when it comes back from the
     * back-forward cache.
     */
    function watch(doc, win) {
        let hiddenAt = doc.visibilityState === 'hidden' ? now() : null;
        doc.addEventListener('visibilitychange', () => {
            if (doc.visibilityState === 'hidden') {
                hiddenAt = now();
                return;
            }
            const was = hiddenAt;
            hiddenAt = null;
            if (was !== null && now() - was >= RECHECK_AFTER_HIDDEN_MS) automatic();
        }, { signal });
        win.addEventListener('pageshow', (e) => {
            if (e.persisted) automatic();
        }, { signal });
    }

    return { checkLatestNow, watch, get busy() { return manualRunning; } };
}
