// Text reader: the "latest position" prompt ("Chapter 124 · 40% was read on
// Kindle 2 hours ago. Go there?") and "Jump to latest". The decisions are in
// latest-position.js, the checks in latest-check.js; this is the reader glue.
//
// planLatest() runs before initProgress (its restore reads ctx.latestPlan);
// initLatest() runs after it and shows the banner. Only for a real open of
// the page: the continuous reader appending the next chapter never mounts
// the reader again, and next / previous navigation inside the reader leaves
// a one-use sessionStorage marker (markInReaderNav) that suppresses it.
import { getDevice } from '../device.js';
import { api } from '../api.js';
import {
    planLatest as decide, consumeAccepted, consumeInReaderNav, markInReaderNav,
    markAccepted, rememberAnswered, markLocalWrite, promptText, markNotice, consumeNotice,
} from './latest-position.js';
import { showLatestPrompt } from './latest-prompt.js';
import { createLatestCheck, fetchLatestPosition } from './latest-check.js';

const posKey = (id) => 'reader_pos_' + id;

function storageOf(name) {
    try {
        const s = window[name];
        s.getItem('novarr');
        return s;
    } catch (e) {
        return null;
    }
}

export function planLatest(ctx) {
    const { state } = ctx;
    const storage = storageOf('localStorage');
    const session = storageOf('sessionStorage');
    const loadedAt = Date.now();
    const position = state.latest_position ?? null;

    const accepted = consumeAccepted(session, state.id, loadedAt);
    const inReaderNav = consumeInReaderNav(session, state.id, loadedAt);
    let local = null;
    try { local = parseInt(storage?.getItem(posKey(state.id)) || '', 10); } catch (e) { local = null; }

    const { offer, sameChapter, target } = decide({
        position,
        // Present (null included) on pages from servers that know it.
        furthest: 'furthest_position' in state ? (state.furthest_position ?? null) : undefined,
        device: getDevice(),
        chapterId: state.id,
        novelId: state.novelId,
        storage,
        localProgress: Number.isNaN(local) ? null : local,
        accepted,
        inReaderNav,
        online: navigator.onLine !== false,
        now: loadedAt,
    });
    // `position`: what the bar offers (the furthest place, else the latest).
    ctx.latestPlan = { offer, sameChapter, accepted, position: target !== undefined ? target : position, loadedAt, storage, session };
    return ctx.latestPlan;
}

export function initLatest(ctx) {
    const { root, signal, state } = ctx;
    const plan = ctx.latestPlan || {};
    const storage = plan.storage ?? storageOf('localStorage');
    const session = plan.session ?? storageOf('sessionStorage');
    const announcer = document.getElementById('readerAnnounce');

    // The footer's previous / next links and "Mark read & continue" are
    // in-reader navigation too (keys and swipes go through ctx.visitAdjacent).
    document.addEventListener('click', (e) => {
        const a = e.target.closest?.('a#navPrev, a#navNext, a#nextChapterCta');
        if (a?.href) {
            try { markInReaderNav(sessionStorage, a.href); } catch (err) { /* storage blocked */ }
        }
    }, { capture: true, signal });

    function notify(text, type = 'info') {
        window.Novarr?.showToast?.(text, type);
        if (announcer) {
            // Cleared first, so the same message twice is announced twice.
            announcer.textContent = '';
            requestAnimationFrame(() => { announcer.textContent = text; });
        }
    }

    // The one way to another device's place, for the bar's "Go to latest"
    // and for "Jump to latest". Remembers the position as answered (the bar
    // does not ask about it again). A chapter on this page is scrolled to
    // (the scroll then saves the new place, updateProgress); another one is
    // opened at that position, and this page writes nothing more of its
    // own on the way out (its teardown flush is held).
    function goToPosition(position, { notice = null } = {}) {
        rememberAnswered(storage, state.novelId, position);
        const pct = Math.max(0, Math.min(100, Number(position.progress) || 0));
        const release = ctx.holdSync?.() ?? (() => {});
        try {
            if (pct >= 98) storage?.removeItem(posKey(position.chapter_id));
            else storage?.setItem(posKey(position.chapter_id), String(pct));
        } catch (e) { /* storage blocked */ }

        const section = ctx.sections?.find((s) => String(s.id) === String(position.chapter_id));
        if (section) {
            ctx.scrollToProgress(pct, section);
            markLocalWrite(storage, state.novelId);
            if (notice) notify(notice, 'success');
            requestAnimationFrame(() => release());
            return;
        }
        // Another chapter: its page must open at the other device's
        // position even if this browser has an older one saved there.
        markAccepted(session, position);
        if (notice) markNotice(session, position.chapter_id, notice);
        ctx.visit(position.url);
    }
    ctx.goToPosition = goToPosition;

    let bar = null;
    const barOpen = () => !!bar?.el?.isConnected;
    function showBar(position, receivedAt, ageAtReceipt = Number(position.age_seconds) || 0) {
        if (barOpen()) return;
        const ageNow = ageAtReceipt + (Date.now() - receivedAt) / 1000;
        bar = showLatestPrompt({
            host: root,
            text: promptText(position, ageNow),
            signal,
            announcer,
            escBlocked: () => ctx.dialogs.holds.size > 0 || !!document.querySelector('.offcanvas.show, .modal.show'),
            onStay: () => rememberAnswered(storage, state.novelId, position),
            onGo: () => goToPosition(position),
        });
    }

    const button = document.getElementById('readerLatestBtn');
    const check = createLatestCheck({
        novelId: state.novelId,
        storage,
        signal,
        deviceId: () => getDevice()?.id ?? null,
        current: () => ({
            chapterId: ctx.sections?.[ctx.currentIdx]?.id ?? state.id,
            progress: ctx.currentProgressPct?.() ?? null,
        }),
        hold: () => ctx.holdSync?.() ?? (() => {}),
        goTo: (position, opts) => {
            bar?.close();
            goToPosition(position, opts);
        },
        offer: (position) => showBar(position, Date.now()),
        barOpen,
        notify,
        fetchPosition: (opts) => fetchLatestPosition(api, state.novelId, opts),
        online: () => navigator.onLine !== false,
        button,
    });
    button?.addEventListener('click', () => check.checkLatestNow({ manual: true }), { signal });
    check.watch(document, window);

    // "Jump to latest" brought us here from another chapter.
    const notice = consumeNotice(session, state.id);
    if (notice) notify(notice, 'success');

    if (plan.offer) showBar(plan.position, plan.loadedAt);
}
