// Manga chapter reader (resources/views/chapters/manga.blade.php).
//
// Its own Vite entry, loaded with @vite from the manga view, mounted on each
// Turbo visit through the same install plumbing as the text reader
// (reader/install.js). Reuses the text reader's pieces where they fit: the
// reading theme (reader_theme + prefs.applyTheme), the chapter drawer
// (toc.js), dialog plumbing, the shortcut typing guard and the wake lock.
import { installReader } from '../reader/install.js';
import { createDialogs, reducedMotion } from '../reader/dialogs.js';
import { createPrefs, applyTheme } from '../reader/prefs.js';
import { isTypingTarget } from '../reader/shortcuts.js';
import { createWakeLock } from '../reader/wakelock.js';
import { initToc } from '../reader/toc.js';
import {
    FIT_LABELS, MODE_LABELS, normaliseMode, nextMode, nextFit, defaultFit,
    resumePage, keyAction, pageToSlider, sliderToPage, pageLabel, percentToPage,
    nextSide, pageStepState, pageToPercent,
} from './logic.js';
import { getDevice } from '../device.js';
import { api } from '../api.js';
import { readerStorage } from '../reader-storage.js';
import {
    planLatest, consumeAccepted, consumeInReaderNav, markInReaderNav, markAccepted,
    rememberAnswered, markLocalWrite, promptText, markNotice, consumeNotice,
} from '../reader/latest-position.js';
import { showLatestPrompt } from '../reader/latest-prompt.js';
import { createLatestCheck, fetchLatestPosition } from '../reader/latest-check.js';
import { createProgress, readLocalPosition, isMangaLookup } from './progress.js';
import { createHandMoves, watchHandMoves } from '../reader/hand-move.js';
import { createPagedView } from './paged.js';
import { createVerticalView } from './vertical.js';
import { chapterUrl } from './endcard.js';

const FIT_KEY = 'manga_fit';
/** A non-admin's reading mode for one series, in this browser (overrides the series default). */
export const modeOverrideKey = (novelId) => 'manga_mode_' + novelId;

/** The stored override for a series, or null (none / unreadable / not a mode). */
export function readModeOverride(storage, novelId) {
    let v = null;
    try { v = storage.getItem(modeOverrideKey(novelId)); } catch (e) { return null; }
    return ['rtl', 'ltr', 'vertical'].includes(v) ? v : null;
}
const THEMES = ['dark', 'sepia', 'light'];
const THEME_LABELS = { dark: 'Dark', sepia: 'Sepia', light: 'Light' };
const WAKE_IDLE_MS = 10 * 60 * 1000;

/** localStorage, or an in-memory stand-in when site data is blocked. */
function safeStorage() {
    try {
        const s = window.localStorage;
        s.getItem('novarr');
        return s;
    } catch (e) {
        const m = new Map();
        return {
            getItem: (k) => (m.has(k) ? m.get(k) : null),
            setItem: (k, v) => { m.set(k, String(v)); },
            removeItem: (k) => { m.delete(k); },
        };
    }
}

/** sessionStorage, or null when site data is blocked. */
function safeSession() {
    try {
        const s = window.sessionStorage;
        s.getItem('novarr');
        return s;
    } catch (e) {
        return null;
    }
}

/**
 * The page a "Go to latest" percent opens at: 0 → the first page, 100 →
 * the last (finished), else the page the percent stands for.
 */
export function pageForLatest(pct, count) {
    if (!(count > 0)) return 1;
    if (pct >= 100) return count;
    if (!(pct > 0)) return 1;
    return percentToPage(pct, count);
}

export function mount(root) {
    const pageAbort = new AbortController();
    const signal = pageAbort.signal;
    const ds = root.dataset;
    const chapterId = parseInt(ds.chapterId, 10);
    // The series' unit word ("chapter", or "issue" on a comic), from the page.
    const unit = ds.unit || 'chapter';
    const novelId = parseInt(ds.novelId, 10);
    const storage = safeStorage();
    // This reader's places in this browser; `storage` itself holds the
    // preferences, which the device's readers share.
    const places = readerStorage(storage);
    const session = safeSession();

    // "Latest position" prompt: read this open's one-use markers now, before
    // the pages load. `accepted`: "Go to latest" on another page brought us
    // here (open at that percent). `inReaderNav`: the reader's own next /
    // previous chapter navigation (never prompts).
    const openedAt = Date.now();
    const latestAccepted = consumeAccepted(session, chapterId, openedAt);
    const latestInReaderNav = consumeInReaderNav(session, chapterId, openedAt);

    const $ = (id) => document.getElementById(id);
    const stage = $('mrStage');
    const statusEl = $('mrStatus');
    const slider = $('mrSlider');
    const counter = $('mrCounter');
    const fitBtn = $('mrFit');
    const fsBtn = $('mrFullscreen');
    const themeBtn = $('mrTheme');
    const themeLabel = $('mrThemeLabel');
    const announce = $('mrAnnounce');
    const labelEl = $('mrChapterLabel');
    const modeBtns = [...root.querySelectorAll('.mr-modes [data-mode]')];
    const modeReset = $('mrModeReset');
    const prevChBtn = $('mrPrevChapter');
    const nextChBtn = $('mrNextChapter');
    const pagePrevBtn = $('mrPagePrev');
    const pageNextBtn = $('mrPageNext');
    // The admin saves the series default; anyone else keeps a per-series
    // choice in this browser.
    const modeIsLocal = !ds.modeUrl;
    // Opened as a look-up (?lookup=1): no page progress for this chapter.
    const lookup = isMangaLookup({ lookup: ds.lookup, id: chapterId }, chapterId);
    const retryIcon = $('mrIconRetry');
    // ... and it is marked read at its end only once the reader has moved by
    // their own hand (scrolling the stage, or a page turn).
    const hand = createHandMoves();
    const markIfAtEnd = () => { if (view?.lastOnScreen) progress?.markRead(); };
    if (lookup) watchHandMoves(stage, hand, { signal, onMove: markIfAtEnd });

    document.body.classList.add('mr-open');

    // ---- Reading theme: the text reader's setting (dark / sepia / light) ----
    const store = createPrefs(storage, novelId);
    function paintTheme() {
        applyTheme(store.prefs.theme);
        const t = THEMES.includes(store.prefs.theme) ? store.prefs.theme : 'dark';
        const nextT = THEMES[(THEMES.indexOf(t) + 1) % THEMES.length];
        themeLabel.textContent = THEME_LABELS[t];
        themeBtn.setAttribute('aria-label', `Reading theme: ${THEME_LABELS[t]}. Switch to ${THEME_LABELS[nextT]}`);
        themeBtn.title = `Theme: ${THEME_LABELS[t]}`;
    }
    paintTheme();
    themeBtn.addEventListener('click', () => {
        const t = THEMES.includes(store.prefs.theme) ? store.prefs.theme : 'dark';
        try { store.persist('theme', THEMES[(THEMES.indexOf(t) + 1) % THEMES.length]); } catch (e) { /* storage blocked */ }
        paintTheme();
    }, { signal });

    // ---- State ----
    let data = null;
    let count = 0;
    let mode = 'ltr';
    let seriesMode = 'ltr';   // the series default (pages.json reading_mode)
    let fit = null;
    let view = null;
    let progress = null;
    let reportedOnce = false;

    try { fit = storage.getItem(FIT_KEY); } catch (e) { fit = null; }
    if (!['width', 'height', 'original'].includes(fit)) fit = null;
    const effectiveFit = () => fit || defaultFit(window.innerWidth, window.innerHeight);

    // ---- Chrome (top + bottom bars), auto-hiding like the text reader ----
    const tocPanel = $('tocPanel');
    function setChromeHidden(hidden) {
        if (hidden && (tocPanel?.classList.contains('show') || root.querySelector('.mr-chrome:focus-within'))) hidden = false;
        root.classList.toggle('is-chrome-hidden', hidden);
    }
    const chromeHidden = () => root.classList.contains('is-chrome-hidden');

    // Fit height fits the page between the bars while they show: their
    // heights (they wrap on narrow screens) as CSS variables for the stage.
    let barsObserver = null;
    if (typeof ResizeObserver !== 'undefined') {
        barsObserver = new ResizeObserver(() => {
            root.style.setProperty('--mr-top-h', $('mrTop').offsetHeight + 'px');
            root.style.setProperty('--mr-bottom-h', $('mrBottom').offsetHeight + 'px');
        });
        barsObserver.observe($('mrTop'));
        barsObserver.observe($('mrBottom'));
    }

    function visit(url) {
        if (!url) return;
        if (window.Turbo) window.Turbo.visit(url);
        else window.location.href = url;
    }
    // Next / previous chapter from inside the reader: the destination does
    // not offer the latest-position prompt.
    function visitAdjacent(url) {
        if (!url) return;
        markInReaderNav(session, url);
        visit(url);
    }
    document.addEventListener('click', (e) => {
        const a = e.target.closest?.('a[data-end-next], a[data-reader-nav]');
        if (a?.href) markInReaderNav(session, a.href);
    }, { capture: true, signal });

    // ---- Wake lock: held while reading, dropped after a long idle ----
    const wake = createWakeLock();
    let idleTimer = null;
    function poke() {
        wake.set(true);
        clearTimeout(idleTimer);
        idleTimer = setTimeout(() => wake.set(false), WAKE_IDLE_MS);
    }
    document.addEventListener('visibilitychange', () => wake.visibilityChanged(), { signal });
    for (const type of ['pointerdown', 'keydown', 'wheel']) {
        document.addEventListener(type, poke, { passive: true, signal });
    }

    // ---- Status overlay: loading, errors, empty chapter ----
    function showStatus(build) {
        statusEl.replaceChildren();
        build(statusEl);
        statusEl.hidden = false;
    }
    function hideStatus() {
        statusEl.hidden = true;
        statusEl.replaceChildren();
    }
    function link(href, text, cls = 'btn btn-secondary', readerNav = false) {
        const a = document.createElement('a');
        if (readerNav) a.dataset.readerNav = '';
        a.href = href;
        a.className = cls;
        a.textContent = text;
        return a;
    }
    function para(text, cls) {
        const p = document.createElement('p');
        if (cls) p.className = cls;
        p.textContent = text;
        return p;
    }

    // ---- Page UI: slider, counter, announcer ----
    function paintPage(p) {
        slider.max = String(Math.max(1, count));
        slider.value = String(pageToSlider(p, count, mode));
        slider.setAttribute('aria-valuetext', pageLabel(p, count));
        counter.textContent = `${p} / ${count}`;
    }

    function paintSteps(p, atEnd = false) {
        const s = pageStepState(p, atEnd);
        pagePrevBtn.disabled = s.prevDisabled;
        pageNextBtn.disabled = s.nextDisabled;
    }

    function onPage(p, { user = false } = {}) {
        paintPage(p);
        paintSteps(p);
        if (mode !== 'vertical') announce.textContent = pageLabel(p, count);
        if (user && mode !== 'vertical') hand.note();   // vertical: onUserMove, or the scroll itself
        // Progress: the page on open, then only pages the reader moved to (a
        // layout settling in vertical mode is not a move).
        if (!reportedOnce || user) {
            reportedOnce = true;
            progress?.pageShown(p, { readAtEnd: mode !== 'vertical' });
        }
    }

    // ---- Actions (keys, taps, swipes, buttons) ----
    function run(action) {
        if (!view) {
            if (action === 'showChrome' || action === 'chrome') setChromeHidden(action === 'chrome' ? !chromeHidden() : false);
            return;
        }
        switch (action) {
            case 'next': view.next(); if (mode !== 'vertical') setChromeHidden(true); break;
            case 'prev': view.prev(); if (mode !== 'vertical') setChromeHidden(true); break;
            case 'first': view.first(); break;
            case 'last': view.last(); break;
            case 'screenDown': view.screen(1); break;
            case 'screenUp': view.screen(-1); break;
            case 'prevChapter': if (data?.prev) visitAdjacent(chapterUrl(data.prev.id)); break;
            case 'nextChapter': if (data?.next) visitAdjacent(chapterUrl(data.next.id)); break;
            case 'fullscreen': toggleFullscreen(); break;
            case 'mode': setMode(nextMode(mode)); break;
            case 'showChrome': setChromeHidden(false); break;
            case 'chrome': setChromeHidden(!chromeHidden()); break;
            default: break;
        }
    }

    document.addEventListener('keydown', (e) => {
        if (e.defaultPrevented || e.altKey || e.ctrlKey || e.metaKey) return;
        if (document.querySelector('.offcanvas.show, .modal.show')) return;
        if (isTypingTarget(e.target)) return;   // incl. the page slider
        if ((e.key === ' ' || e.key === 'Enter') && e.target.closest?.('a, button')) return;
        const action = keyAction(e, mode);
        if (!action) return;
        e.preventDefault();
        run(action);
    }, { signal });

    slider.addEventListener('input', () => {
        const p = sliderToPage(slider.value, count, mode);
        counter.textContent = `${p} / ${count}`;
        slider.setAttribute('aria-valuetext', pageLabel(p, count));
    }, { signal });
    // The page steps beside the slider: pages only, never a chapter (and
    // they leave the bars up, unlike a tap on the page).
    pagePrevBtn.addEventListener('click', () => { if (view && (view.atEnd || view.current() > 1)) view.prev(); }, { signal });
    pageNextBtn.addEventListener('click', () => { if (view && !view.atEnd) view.next(); }, { signal });

    slider.addEventListener('change', () => {
        if (!view) return;
        view.show(sliderToPage(slider.value, count, mode), { user: true });
    }, { signal });

    // ---- Reading mode (per series, saved on the server) ----
    function paintModes() {
        modeBtns.forEach((b) => {
            const on = b.dataset.mode === mode;
            b.classList.toggle('is-active', on);
            b.setAttribute('aria-pressed', on ? 'true' : 'false');
        });
        root.dataset.mode = mode;
        // Mirrors the slider's row and the chapter buttons (CSS).
        root.dataset.nextSide = nextSide(mode);
        fitBtn.hidden = mode === 'vertical';
        if (modeReset) modeReset.hidden = !(modeIsLocal && readModeOverride(storage, novelId));
    }

    function saveMode(m) {
        // No URL: not the admin (the series default is the admin's to
        // change) — the choice is kept for this series in this browser.
        if (modeIsLocal) {
            try {
                if (m === seriesMode) storage.removeItem(modeOverrideKey(novelId));
                else storage.setItem(modeOverrideKey(novelId), m);
            } catch (e) { /* storage blocked: this visit only */ }
            paintModes();
            return;
        }
        api('POST', ds.modeUrl, { mode: m }).then((r) => {
            if (!r.ok) throw new Error('HTTP ' + r.status);
        }).catch(() => {
            window.Novarr?.showToast?.('Could not save the reading mode — it applies to this visit only.', 'warning');
        });
    }

    function setMode(m, { persist = true } = {}) {
        m = normaliseMode(m);
        if (m === mode && view) return;
        const keep = view ? view.current() : 1;
        mode = m;
        paintModes();
        if (data && count > 0) render(keep);
        if (persist) {
            saveMode(m);
            announce.textContent = MODE_LABELS[m];
        }
    }
    modeBtns.forEach((b) => b.addEventListener('click', () => setMode(b.dataset.mode), { signal }));
    modeReset?.addEventListener('click', () => {
        try { storage.removeItem(modeOverrideKey(novelId)); } catch (e) { /* storage blocked */ }
        setMode(seriesMode, { persist: false });
        paintModes();
        announce.textContent = MODE_LABELS[seriesMode];
    }, { signal });

    // ---- Previous / next chapter buttons (bottom bar) ----
    function paintChapterNav() {
        prevChBtn.disabled = !data?.prev;
        nextChBtn.disabled = !data?.next;
        if (data?.prev) prevChBtn.title = `Previous: ${data.prev.label} ( [ )`;
        if (data?.next) nextChBtn.title = `Next: ${data.next.label} ( ] )`;
    }
    prevChBtn.addEventListener('click', () => { if (data?.prev) visitAdjacent(chapterUrl(data.prev.id)); }, { signal });
    nextChBtn.addEventListener('click', () => { if (data?.next) visitAdjacent(chapterUrl(data.next.id)); }, { signal });

    // ---- Fit (per device) ----
    function paintFit() {
        const f = effectiveFit();
        fitBtn.textContent = FIT_LABELS[f];
        fitBtn.setAttribute('aria-label', `Page fit: ${FIT_LABELS[f].toLowerCase()}. Switch to ${FIT_LABELS[nextFit(f)].toLowerCase()}`);
    }
    fitBtn.addEventListener('click', () => {
        fit = nextFit(effectiveFit());
        try { storage.setItem(FIT_KEY, fit); } catch (e) { /* storage blocked */ }
        paintFit();
        view?.setFit(fit);
    }, { signal });
    paintFit();

    // ---- Fullscreen ----
    const fsSupported = !!(document.fullscreenEnabled && document.documentElement.requestFullscreen);
    fsBtn.hidden = !fsSupported;
    function toggleFullscreen() {
        if (!fsSupported) return;
        if (document.fullscreenElement) document.exitFullscreen?.().catch(() => {});
        else document.documentElement.requestFullscreen().catch(() => {});
    }
    fsBtn.addEventListener('click', toggleFullscreen, { signal });
    document.addEventListener('fullscreenchange', () => {
        fsBtn.setAttribute('aria-pressed', document.fullscreenElement ? 'true' : 'false');
        fsBtn.classList.toggle('is-active', !!document.fullscreenElement);
    }, { signal });

    // ---- Views ----
    function render(startPage) {
        view?.destroy();
        const common = {
            stage, pages: data.pages, chapter: data.chapter, next: data.next,
            novelUrl: ds.novelUrl, novelName: ds.novelName, retryIcon, reducedMotion,
            onPage, onAction: run,
            onEnd: () => {
                paintSteps(count, true);
                // Turned past the last page: for a look-up that opened on it, the first move.
                hand.note();
                if (lookup) progress?.markRead();
            },
        };
        if (mode === 'vertical') {
            view = createVerticalView({
                ...common,
                onLastSeen: () => progress?.markRead(),
                onUserMove: () => hand.note(),
                onScrollDir: (dir) => setChromeHidden(dir === 'down'),
            });
            view.show(startPage);
            view.focus();
        } else {
            view = createPagedView({
                ...common,
                mode,
                fit: effectiveFit(),
                onBeforeFirst: () => { if (data.prev) visitAdjacent(chapterUrl(data.prev.id, '?page=last')); },
            });
            view.show(startPage);
            root.focus({ preventScroll: true });
        }
    }

    function setup(json) {
        data = json;
        count = Array.isArray(json.pages) ? json.pages.length : 0;
        if (json.chapter?.label) labelEl.textContent = json.chapter.label;
        seriesMode = normaliseMode(json.reading_mode);
        mode = (modeIsLocal && readModeOverride(storage, novelId)) || seriesMode;
        paintModes();
        paintChapterNav();

        if (count === 0) {
            root.classList.add('is-empty');
            setChromeHidden(false);
            showStatus((box) => {
                box.append(para(`This ${unit}'s pages haven't been downloaded yet.`, 'mr-status-title'));
                box.append(para('They download in the background; check back soon, or read another chapter.', 'mr-status-sub'));
                const actions = document.createElement('div');
                actions.className = 'mr-status-actions';
                actions.append(link(ds.novelUrl, 'Back to ' + (ds.novelName || 'the series'), 'btn btn-primary'));
                if (json.prev) actions.append(link(chapterUrl(json.prev.id), 'Previous: ' + json.prev.label, undefined, true));
                if (json.next) actions.append(link(chapterUrl(json.next.id), 'Next: ' + json.next.label, undefined, true));
                box.append(actions);
            });
            return;
        }
        root.classList.remove('is-empty');
        hideStatus();

        // ?page=N / ?page=last wins once, then leaves the address bar so a
        // reload resumes from the saved position instead.
        const url = new URL(window.location.href);
        const query = url.searchParams.get('page');
        if (query !== null) {
            url.searchParams.delete('page');
            history.replaceState(history.state, '', url.pathname + url.search + url.hash);
        }
        const local = readLocalPosition(places, chapterId);

        // The series' latest position rides in pages.json (just fetched).
        const positionAt = Date.now();
        const plan = planLatest({
            position: json.latest_position ?? null,
            // Present (null included) from servers that know it: offered instead.
            furthest: 'furthest_position' in json ? (json.furthest_position ?? null) : undefined,
            device: getDevice(),
            chapterId,
            novelId,
            storage: places,
            localProgress: local && local.pct !== undefined ? Number(local.pct) : null,
            elapsedMs: Date.now() - positionAt,
            accepted: latestAccepted,
            // An explicit ?page= link is a deliberate place: no prompt.
            inReaderNav: latestInReaderNav || query !== null,
            online: navigator.onLine !== false,
        });

        let start;
        if (latestAccepted !== null) {
            start = pageForLatest(latestAccepted, count);
        } else if (plan.offer && plan.sameChapter) {
            // Offering another device's place in this chapter: don't also
            // jump there unasked — this device's own page, else page 1.
            start = resumePage({ query, progress: local?.pct ?? null, read: json.chapter.read, count, local });
        } else {
            start = resumePage({ query, progress: json.chapter.progress, read: json.chapter.read, count, local });
        }

        progress = createProgress({
            chapterId, url: ds.progressUrl, stored: json.chapter.progress, read: json.chapter.read,
            count, signal, storage: places, lookup, moved: () => hand.moved,
            onWrite: () => markLocalWrite(places, novelId),
        });
        render(start);
        // Chrome starts visible; the first page turn hides it.
        setChromeHidden(false);

        if (plan.offer) offerLatest(plan.target ?? json.latest_position, positionAt);
    }

    function notify(text, type = 'info') {
        window.Novarr?.showToast?.(text, type);
        announce.textContent = text;
    }

    // The one way to another device's place, for the bar's "Go to latest"
    // and for "Jump to latest". Remembers the position as answered (the bar
    // does not ask about it again). This chapter: show that page (the page
    // then saves itself, from the new place). Another chapter: open it at
    // that percent; this page writes no page percent of its own on the way
    // out (its hold is never released: the teardown flush is skipped).
    function goToPosition(position, { notice = null } = {}) {
        rememberAnswered(places, novelId, position);
        const pct = Math.max(0, Math.min(100, Number(position.progress) || 0));
        if (String(position.chapter_id) === String(chapterId) && view) {
            // A percent still waiting from the old page is not sent.
            progress?.cancel();
            progress?.allowLower();
            view.show(pageForLatest(pct, count), { user: true });
            if (notice) notify(notice, 'success');
            return;
        }
        progress?.hold();
        markAccepted(session, position);
        if (notice) markNotice(session, position.chapter_id, notice);
        visit(position.url);
    }

    let bar = null;
    const barOpen = () => !!bar?.el?.isConnected;
    function offerLatest(position, positionAt) {
        if (barOpen()) return;
        const sameChapter = String(position.chapter_id) === String(chapterId);
        const ageNow = (Number(position.age_seconds) || 0) + (Date.now() - positionAt) / 1000;
        bar = showLatestPrompt({
            host: root,
            text: promptText(position, ageNow),
            signal,
            announcer: announce,
            escBlocked: () => !!document.querySelector('.offcanvas.show, .modal.show'),
            onStay: () => {
                rememberAnswered(places, novelId, position);
                // Reading on here should make this device the latest, even
                // short of the other device's (higher) percent.
                if (sameChapter) progress?.allowLower();
            },
            onGo: () => goToPosition(position),
        });
    }

    // ---- "Jump to latest", and the automatic check again on coming back ----
    const latestBtn = $('mrLatest');
    const latestCheck = createLatestCheck({
        novelId,
        storage: places,
        signal,
        deviceId: () => getDevice()?.id ?? null,
        current: () => ({
            chapterId,
            progress: view && count > 0 ? pageToPercent(view.current(), count) : null,
        }),
        hold: () => progress?.hold() ?? (() => {}),
        goTo: (position, opts) => {
            bar?.close();
            goToPosition(position, opts);
        },
        offer: (position) => offerLatest(position, Date.now()),
        barOpen,
        notify,
        fetchPosition: (opts) => fetchLatestPosition(api, novelId, opts),
        online: () => navigator.onLine !== false,
        button: latestBtn,
    });
    latestBtn?.addEventListener('click', () => latestCheck.checkLatestNow({ manual: true }), { signal });
    latestCheck.watch(document, window);
    // "Jump to latest" brought us here from another chapter.
    const latestNotice = consumeNotice(session, chapterId);
    if (latestNotice) notify(latestNotice, 'success');

    async function load() {
        showStatus((box) => {
            const sp = document.createElement('span');
            sp.className = 'spinner-border spinner-border-sm';
            sp.setAttribute('aria-hidden', 'true');
            box.append(sp, document.createTextNode(' Loading pages…'));
        });
        try {
            const res = await fetch(ds.pagesUrl, { headers: { Accept: 'application/json' }, signal });
            if (!res.ok) throw new Error('HTTP ' + res.status);
            const json = await res.json();
            if (signal.aborted) return;
            setup(json);
        } catch (err) {
            if (signal.aborted) return;
            setChromeHidden(false);
            showStatus((box) => {
                box.append(para(`Couldn't load this ${unit}'s pages.`, 'mr-status-title'));
                box.append(para(navigator.onLine === false ? "You're offline." : 'The server did not answer as expected.', 'mr-status-sub'));
                const actions = document.createElement('div');
                actions.className = 'mr-status-actions';
                const retry = document.createElement('button');
                retry.type = 'button';
                retry.className = 'btn btn-primary';
                retry.textContent = 'Retry';
                retry.addEventListener('click', load, { signal });
                actions.append(retry, link(ds.novelUrl, 'Back to ' + (ds.novelName || 'the series')));
                box.append(actions);
                retry.focus({ preventScroll: true });
            });
        }
    }

    // ---- Chapter drawer: the text reader's toc.js ----
    const tocCleanup = initToc({
        state: { novelId },
        signal,
        sections: [{ id: chapterId }],
        currentIdx: 0,
        root,
        dialogs: createDialogs(),
        toggleSettings: () => {},
    });

    // ---- Progress delivery when the page goes away ----
    window.addEventListener('pagehide', () => progress?.flush(true), { signal });
    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'hidden') progress?.flush(true);
    }, { signal });

    poke();
    load();

    // ---- Teardown: leaving via Turbo (turbo:before-render) ----
    return function teardown() {
        if (signal.aborted) return;
        try { progress?.flush(); } catch (e) { /* best effort */ }
        view?.destroy();
        view = null;
        barsObserver?.disconnect();
        tocCleanup();
        clearTimeout(idleTimer);
        wake.release();
        try { window.bootstrap?.Offcanvas.getInstance(tocPanel)?.dispose(); } catch (e) { /* best effort */ }
        document.querySelectorAll('.offcanvas-backdrop').forEach((n) => n.remove());
        document.body.classList.remove('mr-open');
        document.body.style.removeProperty('overflow');
        document.body.style.removeProperty('padding-right');
        if (document.fullscreenElement) document.exitFullscreen?.().catch(() => {});
        pageAbort.abort();
    };
}

/** Exported for tests: mount #manga-reader on each Turbo visit. */
export function installMangaReader(doc, win, mountFn = mount) {
    return installReader(doc, win, mountFn, {
        selector: '#manga-reader',
        ownerKey: '__novarrMangaReaderOwner',
        claimEvent: 'novarr:manga-reader-claimed',
    });
}

if (typeof document !== 'undefined' && typeof window !== 'undefined') {
    installMangaReader(document, window);
}

