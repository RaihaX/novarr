/**
 * Reader requests page (resources/views/requests/index.blade.php): the DOM
 * glue. Every list and action goes through the JSON API with the web
 * session (App\Http\Middleware\IdentifyReader signs the call in, as for
 * /api/v1/novels/{id}/check); the decisions are in ./requests-logic.js.
 *
 * A and A2 (and D) are the Find panel, shared with Discover: ./requests-find.js.
 *
 *   A. search      POST /api/v1/requests/searches, then GET …/{id} every 1.5 s
 *                  request a result: POST /api/v1/requests {search_id, key, note}
 *                  (a book, when the server answers audiobook_requests: the
 *                  dialog offers Book and / or Audiobook, one POST per format,
 *                  the book first, format: 'audiobook' for the audiobook; one
 *                  combined message after; a book card already in the library
 *                  or requested offers "Ask for the audiobook")
 *                  "Me too" (someone else asked): the same POST, no note
 *                  → 200 {joined: true}
 *                  free text:        POST /api/v1/requests {title, medium, link, note}
 *   A2. shelf      GET /api/v1/requests/browse?medium=&list=&page= (Discover, the
 *                  picker's medium: books, novels or manga)
 *                  request / "Me too": POST /api/v1/requests {medium, list, page, key, note}
 *                  (the page the card came from); 410 browse_expired → reload the list
 *   B. mine        GET /api/v1/requests?scope=mine&page= (own and joined), shown
 *                  by state (In progress / Coming soon / Ready to read /
 *                  Declined / All; Coming soon, the requests not out yet,
 *                  soonest first and only shown while it holds any), ten
 *                  rows at a time; cancel / leave: DELETE …/{id}
 *   C. review      (only when the list answers can_decide) GET ?scope=all&status=pending;
 *                  the ones not out yet below the queue, under "Coming soon"
 *                  (soonest first); POST …/{id}/approve | decline | rerank;
 *                  decided: GET ?scope=all
 *                  an audiobook request: "Use one in the library" (a dialog
 *                  listing GET /api/v1/audiobooks?search=, those of its title
 *                  first) → POST …/{id}/approve {audiobook_id}
 *                  every pending row: "Release date" (a dialog) → PUT
 *                  …/{id}/release-date {release_date: day | null} | {automatic:
 *                  true}; the row moves between the queue and Coming soon
 *   Every list: a request not out yet (unreleased) has a "Not out yet · out
 *   12 Mar 2027" badge (nothing is searched for before that day); a request
 *   just made that is not out yet says so in its message (comingSoonNote()).
 *   D. categories  right-click / long-press a search or shelf card → "Add to
 *                  category" (./categories.js): in the library → PUT
 *                  /api/v1/lists/memberships; otherwise the request is made (or
 *                  joined) with {categories}, applied when it is available. A
 *                  taken card greys out with "In …" / "Requested · …".
 *
 * Tabs: Find (A, A2) / My requests (B) / To review (C, or the owner's
 *   explanation away from home): an ARIA tablist; which one opens is
 *   chooseTab()'s (./requests-logic.js); a choice is kept in ?tab= by
 *   history.replaceState. Every list loads as before, whatever tab shows.
 *
 * Errors show the API's `message` verbatim. Bound per Turbo visit; every
 * listener, timer and fetch is dropped when the page is left.
 */
import {
    api, messageOf, networkMessage, el, toast, fillCover, clampSynopsis, makeDialog, bindCounter, teardownOnLeave,
} from './requests-dom';
import {
    statusLabel,
    pendingUsedLine, showsReviewLink, libraryBookId, libraryBookBody, orderCandidates, defaultCandidate, selectable, candidateDetail,
    rankingInProgress, relativeTime, oldestFirst, decidedOnly,
    isFollower, mineAction, alsoWantedLine,
    openLink, reviewLabel, catalogueLinks, authorParts,
    MINE_PAGE, MINE_FILTERS, mineCounts, defaultMineFilter, mineFilterLabel, mineView, mineEmptyLine, cancelQuestion,
    unreleasedLine, audiobookChoices, preselectedAudiobook, audiobookApproveError,
    visibleMineFilters, reviewGroups, releaseDateSummary, canUseCatalogueDate,
    releaseDateBody, releaseDateSaved,
    PAGE_TABS, chooseTab, tabBadge, tabUrl,
} from './requests-logic';
import { tabKeyTarget } from './page-tabs-logic';
import { showFieldError, clearFieldError, fieldErrorFrom } from './field-error';
import { emptyStateElement } from './empty-state';
import { initFind } from './requests-find';

/** Ranking re-checks: every RANK_POLL_MS, for at most RANK_POLL_MAX tries. */
const RANK_POLL_MS = 5000;
const RANK_POLL_MAX = 120;

/** Pages of pending requests loaded for the review list (50 each). */
const REVIEW_PAGES = 4;

const MEDIUM_LABEL = { novel: 'Web Novel', manga: 'Manga', book: 'Book', comic: 'Comic', audiobook: 'Audiobook' };

export function initRequestsPage() {
    const root = document.querySelector('[data-requests-page]');
    if (!root || root.dataset.bound === '1') return;
    root.dataset.bound = '1';

    const ac = new AbortController();
    const { signal } = ac;
    teardownOnLeave(root, ac);

    // Audiobooks the reader uploaded (server-rendered): Cancel / Remove one.
    root.querySelector('#reqAudiobookUploads')?.addEventListener('click', async (e) => {
        const button = e.target.closest('[data-upload-cancel]');
        if (!button) return;
        const id = button.dataset.uploadCancel;
        const ask = window.Novarr?.confirmDialog
            ? window.Novarr.confirmDialog('Its files are deleted from the server.', { title: 'Cancel this upload?', confirmText: 'Cancel the upload', cancelText: 'Keep it', danger: true })
            : Promise.resolve(window.confirm('Cancel this upload? Its files are deleted.'));
        if (!(await ask)) return;
        button.disabled = true;
        let r;
        try {
            r = await api('DELETE', `/api/v1/audiobook-uploads/${id}`);
        } catch (err) {
            r = { ok: false, status: 0, data: { message: networkMessage(err, 'It could not be cancelled') } };
        }
        if (r.ok || r.status === 404) {
            button.closest('[data-upload-row]')?.remove();
        } else {
            button.disabled = false;
            window.Novarr?.showToast?.(messageOf(r, 'It could not be cancelled'), 'danger');
        }
    }, { signal });

    let sourceCounts = {};
    try { sourceCounts = JSON.parse(root.dataset.sourceCounts || '{}') || {}; } catch (_) { sourceCounts = {}; }

    const $ = (id) => document.getElementById(id);
    const rowTpl = $('reqRowTpl');

    // ============================================================================
    // The page's tabs (Find / My requests / To review)
    // ============================================================================
    // An ARIA tablist with roving tabindex: Left / Right / Home / End move
    // between the shown tabs and select. The server painted the first tab
    // (data-initial-tab); chooseTab() decides again once the lists answered
    // (the owner with requests waiting gets To review), unless the reader
    // clicked a tab or typed in the search meanwhile. A tab the reader picks
    // goes into the URL (?tab=, history.replaceState: no reload, no scroll).
    const pageTabs = [...root.querySelectorAll('#reqTabs [data-req-tab]')];
    const panelOf = (key) => root.querySelector(`[data-req-panel="${key}"]`);
    const tabBtnOf = (key) => pageTabs.find((b) => b.dataset.reqTab === key) || null;
    const pageQuery = new URLSearchParams(window.location.search);
    const urlTab = pageQuery.get('tab');
    const urlMedium = pageQuery.get('medium');
    const ownerAway = root.dataset.ownerAway === '1';
    // The owner (anywhere): told what happens for them, never "the owner will…".
    const viewerOwner = root.dataset.viewerOwner === '1';
    let currentTab = PAGE_TABS.includes(root.dataset.initialTab) ? root.dataset.initialTab : 'find';
    let tabInteracted = false; // the reader chose a tab or typed in the search
    let tabSettled = false;    // the after-load choice was made

    function selectTab(key, { user = false, focus = false } = {}) {
        const btn = tabBtnOf(key);
        if (!btn || btn.hidden) return;
        if (user) {
            tabInteracted = true;
            try {
                window.history.replaceState(window.history.state, '', tabUrl(window.location.href, key));
            } catch (_) { /* the URL is a convenience only */ }
        }
        const wasShown = key === currentTab && !panelOf(key)?.hidden;
        currentTab = key;
        pageTabs.forEach((b) => {
            const on = b === btn;
            b.classList.toggle('active', on);
            b.setAttribute('aria-selected', on ? 'true' : 'false');
            b.tabIndex = on ? 0 : -1;
        });
        PAGE_TABS.forEach((k) => {
            const panel = panelOf(k);
            if (panel) panel.hidden = k !== key;
        });
        if (focus) btn.focus();
        // What measures itself (the Discover rail's arrows, a synopsis's
        // More) does it now that the panel has a size.
        if (!wasShown) panelOf(key)?.dispatchEvent(new CustomEvent('req:shown'));
    }

    pageTabs.forEach((b) => b.addEventListener('click', () => selectTab(b.dataset.reqTab, { user: true }), { signal }));
    $('reqTabs')?.addEventListener('keydown', (e) => {
        const shown = pageTabs.filter((b) => !b.hidden);
        const i = shown.indexOf(e.target);
        if (i < 0) return;
        const to = tabKeyTarget(e.key, i, shown.length);
        if (to === null) return;
        const next = shown[to];
        e.preventDefault();
        selectTab(next.dataset.reqTab, { user: true, focus: true });
    }, { signal });

    /** A tab's count badge (0: none); its number goes into the tab's name in words. */
    function setTabBadge(key, n) {
        const btn = tabBtnOf(key);
        const badgeEl = btn?.querySelector('[data-req-tab-badge]');
        if (!btn || !badgeEl) return;
        const { badge, label } = tabBadge(key, n);
        badgeEl.textContent = badge;
        badgeEl.hidden = badge === '';
        if (badge) btn.setAttribute('aria-label', label);
        else btn.removeAttribute('aria-label');
    }

    /**
     * The lists answered: choose again, once (reviewAvailable: the page has a
     * To review tab; pendingReview: the requests waiting in it).
     */
    function settleTab(reviewAvailable, pendingReview = 0) {
        if (tabSettled) return;
        tabSettled = true;
        const key = chooseTab({ tab: urlTab, medium: urlMedium, reviewAvailable, pendingReview, interacted: tabInteracted });
        if (key && key !== currentTab) selectTab(key);
    }

    // At load: what the server painted, unless the URL says more than it knew.
    selectTab(chooseTab({ tab: urlTab, medium: urlMedium, reviewAvailable: ownerAway ? true : null }) || currentTab);

    // ---- Dialogs ---------------------------------------------------------------
    // Bootstrap modals (./requests-dom.js makeDialog()); the Find panel has its own two.
    const dialog = (id) => makeDialog($(id), signal);
    const declineDlg = dialog('reqDeclineDialog');
    const audiobookDlg = dialog('reqAudiobookDialog');
    const releaseDlg = dialog('reqReleaseDialog');
    const declineCount = bindCounter($('reqDeclineReason'), $('reqDeclineCount'), signal);

    // ============================================================================
    // A, A2 and D: the Find panel (./requests-find.js)
    // ============================================================================
    const findPanel = initFind({
        root,
        signal,
        sourceCounts,
        onChange: () => refreshAfterChange(),
        // The reader is busy here: a late tab choice must not move them away.
        onInteract: () => { tabInteracted = true; },
        owner: viewerOwner,
    });

    // ============================================================================
    // Request rows (shared by B and C)
    // ============================================================================
    /**
     * A request row. showWho: "Sam asked 3 days ago" (review lists). also:
     * the "Also wanted by …" line — 'names' (to review), 'count' (decided).
     */
    function baseRow(req, { showWho = false, also = null } = {}) {
        const row = rowTpl.content.firstElementChild.cloneNode(true);
        row.dataset.requestId = String(req.id);
        fillCover(row.querySelector('.cover'), { title: req.title, author: req.author, coverUrl: req.cover_url });

        const who = row.querySelector('.req-row-who');
        if (showWho) {
            const name = (req.requested_by && req.requested_by.name) || 'Someone';
            const when = relativeTime(req.created_at);
            who.textContent = `${name} asked${when ? ` ${when}` : ''}`;
            who.title = req.created_at ? new Date(req.created_at).toLocaleString() : '';
        } else {
            who.remove();
        }

        row.querySelector('.req-row-title').textContent = req.title;
        row.querySelector('.req-medium').textContent = MEDIUM_LABEL[req.medium] || req.medium;
        const status = statusLabel(req);
        const badge = row.querySelector('.req-status-badge');
        badge.textContent = status.label;
        badge.classList.add(`badge-${status.tone}`);
        // A pre-order: searched from its release day on.
        const notOut = unreleasedLine(req);
        if (notOut) badge.after(' ', el('span', 'badge badge-muted req-unreleased', notOut));

        const meta = row.querySelector('.req-row-meta');
        const parts = [];
        if (!showWho && req.created_at) parts.push(`Requested ${relativeTime(req.created_at)}`);
        if (req.status !== 'pending' && req.decided_at) parts.push(`decided ${relativeTime(req.decided_at)}`);
        const authors = authorParts(req);
        authors.forEach(({ text, href }, i) => {
            if (i > 0) meta.append(', ');
            if (!href) { meta.append(text); return; }
            const a = el('a', null, text);
            a.href = href;
            meta.append(a);
        });
        if (parts.length) meta.append(`${authors.length ? ' · ' : ''}${parts.join(' · ')}`);
        if (!authors.length && !parts.length) meta.remove();
        renderCatalogueLinks(row, req);

        const detail = row.querySelector('.req-row-detail');
        if (status.detail) detail.textContent = `Reason: ${status.detail}`;
        else detail.remove();

        const alsoEl = row.querySelector('.req-row-also');
        const alsoText = also ? alsoWantedLine(req, { names: also === 'names' }) : '';
        if (alsoText) alsoEl.textContent = alsoText;
        else alsoEl.remove();

        const joined = row.querySelector('.req-row-joined');
        if (!showWho && isFollower(req)) joined.textContent = 'You joined this request';
        else joined.remove();

        const note = row.querySelector('.req-row-note');
        // A joined request's note is the requester's, not the reader's.
        if (req.note && (showWho || !isFollower(req))) {
            note.append(el('span', 'req-row-label', showWho ? 'Note: ' : 'Your note: '), document.createTextNode(req.note));
        } else {
            note.remove();
        }
        return row;
    }

    // ============================================================================
    // B. My requests
    // ============================================================================
    const mineEl = $('reqMine');
    const mineStatus = $('reqMineStatus');
    const pendingUsedEl = $('reqPendingUsed');
    const mineMoreWrap = $('reqMineMoreWrap');
    const mineMore = $('reqMineMore');
    const mineOlder = $('reqMineOlder');
    const mineFilters = $('reqMineFilters');
    let mine = [];
    let minePage = 1;
    let mineHasMore = false;  // the server has another page
    let mineFilter = null;    // null until the first answer picks the default
    let mineChosen = false;   // the reader picked a filter: kept across reloads
    let mineLimit = MINE_PAGE;
    let mineShowOld = false;
    let pendingLimit = null;
    let canDecide = false;

    async function loadMine(page = 1) {
        if (page === 1) mineStatus.textContent = mine.length ? '' : 'Loading…';
        mineMore.disabled = true;
        try {
            const r = await api('GET', `/api/v1/requests?scope=mine&page=${page}`, undefined, signal);
            if (!r.ok) {
                mineStatus.textContent = '';
                showListError(mineEl, messageOf(r, 'Your requests could not be loaded'));
                return;
            }
            minePage = page;
            findPanel.noteAudiobooks(r.data);
            // A request can move to the next page while paging (new ones come first).
            const seen = new Set(page === 1 ? [] : mine.map((x) => x.id));
            const fresh = (r.data.requests || []).filter((x) => !seen.has(x.id));
            mine = page === 1 ? fresh : mine.concat(fresh);
            mineHasMore = Boolean(r.data.has_more);
            pendingLimit = r.data.pending_limit ?? null;
            mineStatus.textContent = '';
            renderMine();
            if (r.data.can_decide && !canDecide) {
                canDecide = true;
                showReview();
            } else if (!canDecide) {
                // No review here (the owner away has its explanation): choose now.
                settleTab(ownerAway, 0);
            }
        } catch (err) {
            if (signal.aborted) return;
            mineStatus.textContent = '';
            showListError(mineEl, networkMessage(err, 'Your requests could not be loaded'));
        } finally {
            if (!signal.aborted) mineMore.disabled = false;
        }
    }
    // Show more: the next ten already loaded, else the server's next page.
    mineMore.addEventListener('click', async () => {
        const shown = mineEl.querySelectorAll('.req-row').length;
        const view = mineView(mine, mineFilter, { limit: mineLimit, showOld: mineShowOld });
        if (!view.more && mineHasMore) await loadMine(minePage + 1);
        if (signal.aborted) return;
        mineLimit += MINE_PAGE;
        renderMine();
        // Carry on from the first new row.
        mineEl.querySelectorAll('.req-row')[shown]?.focus({ preventScroll: false });
    }, { signal });
    mineOlder.addEventListener('click', () => {
        const shown = mineEl.querySelectorAll('.req-row').length;
        mineShowOld = true;
        renderMine();
        mineEl.querySelectorAll('.req-row')[shown]?.focus();
    }, { signal });

    function showListError(list, msg) {
        list.innerHTML = '';
        const li = el('li', 'alert alert-danger req-list-error', msg);
        li.setAttribute('role', 'alert');
        list.append(li);
    }

    // The list pages' one empty state (components/empty.blade.php's markup).
    function emptyState(list, title, body) {
        list.append(emptyStateElement({ title, body, tag: 'li' }));
    }

    function renderMineFilters(counts) {
        mineFilters.hidden = counts.all === 0 && !mineHasMore;
        // Coming soon only while it holds something (or is the one chosen).
        mineFilters.replaceChildren(...visibleMineFilters(counts, mineFilter).map((f) => {
            const btn = el('button', `btn btn-secondary${f.id === mineFilter ? ' active' : ''}`,
                mineFilterLabel(f.id, counts, mineHasMore && f.id !== 'active'));
            btn.type = 'button';
            btn.dataset.mineFilter = f.id;
            btn.setAttribute('aria-pressed', f.id === mineFilter ? 'true' : 'false');
            btn.addEventListener('click', () => {
                if (mineFilter === f.id) return;
                mineFilter = f.id;
                mineChosen = true;
                mineLimit = MINE_PAGE;
                mineShowOld = false;
                renderMine();
                mineFilters.querySelector(`[data-mine-filter="${f.id}"]`)?.focus();
            }, { signal });
            return btn;
        }));
    }

    function renderMine() {
        mineEl.innerHTML = '';
        pendingUsedEl.textContent = pendingUsedLine(mine, pendingLimit);
        const counts = mineCounts(mine);
        if (!mineChosen || !mineFilter) mineFilter = defaultMineFilter(counts);
        renderMineFilters(counts);
        // The tab's badge: the In progress filter's number.
        setTabBadge('mine', counts.active);

        const view = mineView(mine, mineFilter, { limit: mineLimit, showOld: mineShowOld });
        if (!view.items.length) {
            const empty = mineEmptyLine(mineFilter, counts, viewerOwner);
            emptyState(mineEl, empty.title, empty.body);
        }
        view.items.forEach((req) => mineEl.append(mineRow(req)));

        // Show more: rows already loaded, or (only once those are shown) the server's next page.
        mineMore.hidden = !(view.more || mineHasMore);
        mineOlder.hidden = view.older === 0;
        mineOlder.textContent = `Show ${view.older} older`;
        mineMoreWrap.hidden = mineMore.hidden && mineOlder.hidden;
    }

    function mineRow(req) {
        const row = baseRow(req);
        row.classList.add('req-row-compact');
        // Focus target for "Show more" (not a tab stop).
        row.tabIndex = -1;
        row.querySelector('.req-row-synopsis').remove();
        row.querySelector('.req-row-link').remove();
        row.querySelector('.req-row-decide').remove();
        const actions = row.querySelector('.req-row-actions');
        // The owner's own book request: its review page (upload / match), as
        // in the review list; an audiobook request: its search.
        if (showsReviewLink(req) && req.status === 'pending') {
            const label = reviewLabel(req);
            const review = el('a', 'btn btn-sm btn-secondary', label);
            review.href = req.review_url;
            review.setAttribute('aria-label', `${label}: ${req.title}`);
            actions.append(review);
        }
        // Here: the series, or the audiobook (its book when it has none).
        const here = req.status === 'available' ? openLink(req) : null;
        if (here) {
            const open = el('a', 'btn btn-sm btn-primary', here.label);
            open.href = here.href;
            open.setAttribute('aria-label', `${here.label} ${req.title}`);
            actions.append(open);
        }
        const action = mineAction(req);
        if (action === 'cancel') {
            const cancel = el('button', 'btn btn-sm btn-ghost', 'Cancel');
            cancel.type = 'button';
            cancel.setAttribute('aria-label', `Cancel your request for ${req.title}`);
            cancel.addEventListener('click', () => cancelRequest(req, cancel), { signal });
            actions.append(cancel);
        } else if (action === 'leave') {
            const leave = el('button', 'btn btn-sm btn-ghost', 'Leave');
            leave.type = 'button';
            leave.setAttribute('aria-label', `Leave the request for ${req.title}`);
            leave.addEventListener('click', () => cancelRequest(req, leave), { signal });
            actions.append(leave);
        }
        if (!actions.children.length) actions.remove();
        else row.append(actions); // compact: beside the text, not under it
        return row;
    }

    /** Cancel one's own request, or leave one joined (both DELETE …/{id}). */
    async function cancelRequest(req, btn) {
        const leaving = isFollower(req);
        const others = Number(req.also_wanted_by) || 0;
        let question;
        if (leaving) {
            question = `Leave the request for “${req.title}”? It stays for whoever asked for it; you won’t hear about it any more.`;
        } else if (others > 0) {
            question = `Cancel your request for “${req.title}”? ${others === 1 ? 'Another reader wants' : `${others} other readers want`} it too, so the request stays for them.`;
        } else {
            question = cancelQuestion(req.title, viewerOwner);
        }
        const ok = await window.Novarr.confirmDialog(question, leaving
            ? { title: 'Leave request', confirmText: 'Leave', cancelText: 'Stay', danger: true }
            : { title: 'Cancel request', confirmText: 'Cancel request', cancelText: 'Keep it', danger: true });
        if (!ok || signal.aborted) return;
        btn.disabled = true;
        const failed = leaving ? 'You did not leave the request' : 'The request was not cancelled';
        try {
            const r = await api('DELETE', `/api/v1/requests/${req.id}`, undefined, signal);
            if (!r.ok) {
                toast(messageOf(r, failed), 'danger');
                btn.disabled = false;
                if (r.status === 409 || r.status === 404) loadMine(1);
                return;
            }
            mine = mine.filter((x) => x.id !== req.id);
            renderMine();
            // Every card of the same work in the Find panel: requestable again, or "Me too".
            findPanel.requestLeft(req);
            toast(leaving ? `You left the request for “${req.title}”.` : `Cancelled your request for “${req.title}”.`, 'success');
            if (canDecide) loadReview();
            mineEl.querySelector('button, a')?.focus({ preventScroll: true });
        } catch (err) {
            if (signal.aborted) return;
            btn.disabled = false;
            toast(networkMessage(err, failed), 'danger');
        }
    }

    function refreshAfterChange() {
        loadMine(1);
        if (canDecide) loadReview();
    }

    // ============================================================================
    // C. Requests to review (admin at home)
    // ============================================================================
    const reviewSec = $('reqReview');
    const reviewEl = $('reqReviewList');
    const reviewStatus = $('reqReviewStatus');
    const reviewCount = $('reqReviewCount');
    const reviewMoreWrap = $('reqReviewMoreWrap');
    const reviewMore = $('reqReviewMore');
    const tabBtns = [...root.querySelectorAll('#reqReviewTabs [data-review-tab]')];
    let tab = 'pending';
    let pending = [];
    let decided = [];
    let decidedPage = 1;
    let decidedHasMore = false;
    let decidedLimit = MINE_PAGE;
    const rankWatch = new Map(); // request id → timer

    function showReview() {
        reviewSec.hidden = false;
        const reviewTab = tabBtnOf('review');
        if (reviewTab) reviewTab.hidden = false;
        // Its first answer says how many wait: then the tab is chosen.
        loadReview().then(() => { if (!signal.aborted) settleTab(true, pending.length); });
    }

    tabBtns.forEach((btn) => btn.addEventListener('click', () => {
        tab = btn.dataset.reviewTab;
        tabBtns.forEach((b) => {
            const on = b === btn;
            b.classList.toggle('active', on);
            b.setAttribute('aria-pressed', on ? 'true' : 'false');
        });
        loadReview();
    }, { signal }));

    function setCount(n) {
        reviewCount.textContent = n > 0 ? `(${n})` : '';
        setTabBadge('review', n);
        // The nav badges (layout, tab bar's More sheet).
        document.querySelectorAll('[data-requests-badge]').forEach((b) => {
            if (b.classList.contains('nav-count')) {
                b.hidden = n <= 0;
                b.innerHTML = '';
                b.append(el('span', 'visually-hidden', ', '), document.createTextNode(String(n)), el('span', 'visually-hidden', ' pending'));
            } else {
                b.textContent = n > 0 ? `${n} pending` : '';
            }
        });
    }

    async function loadReview() {
        rankWatch.forEach((t) => clearTimeout(t));
        rankWatch.clear();
        reviewStatus.textContent = 'Loading…';
        reviewMoreWrap.hidden = true;
        try {
            if (tab === 'pending') {
                let all = [];
                for (let page = 1; page <= REVIEW_PAGES; page++) {
                    const r = await api('GET', `/api/v1/requests?scope=all&status=pending&page=${page}`, undefined, signal);
                    if (!r.ok) {
                        reviewStatus.textContent = '';
                        showListError(reviewEl, messageOf(r, 'Requests could not be loaded'));
                        return;
                    }
                    all = all.concat(r.data.requests);
                    if (!r.data.has_more) break;
                }
                if (tab !== 'pending') return;
                pending = oldestFirst(all);
                setCount(pending.length);
                reviewStatus.textContent = '';
                renderPending();
            } else {
                decidedPage = 1;
                decided = [];
                decidedLimit = MINE_PAGE;
                await loadDecided(1);
            }
        } catch (err) {
            if (signal.aborted) return;
            reviewStatus.textContent = '';
            showListError(reviewEl, networkMessage(err, 'Requests could not be loaded'));
        }
    }

    async function loadDecided(page) {
        reviewMore.disabled = true;
        const r = await api('GET', `/api/v1/requests?scope=all&page=${page}`, undefined, signal);
        reviewMore.disabled = false;
        if (tab !== 'decided') return;
        if (!r.ok) {
            reviewStatus.textContent = '';
            showListError(reviewEl, messageOf(r, 'Requests could not be loaded'));
            return;
        }
        decidedPage = page;
        const seen = new Set(decided.map((x) => x.id));
        decided = decided.concat(decidedOnly(r.data.requests).filter((x) => !seen.has(x.id)));
        decidedHasMore = Boolean(r.data.has_more);
        reviewStatus.textContent = '';
        renderDecided();
    }

    function renderDecided() {
        reviewMoreWrap.hidden = !(decided.length > decidedLimit || decidedHasMore);
        reviewEl.innerHTML = '';
        if (!decided.length) {
            emptyState(reviewEl, 'Nothing decided yet.', null);
            return;
        }
        decided.slice(0, decidedLimit).forEach((req) => {
            const row = baseRow(req, { showWho: true, also: 'count' });
            row.classList.add('req-row-compact');
            row.tabIndex = -1;
            row.querySelector('.req-row-synopsis').remove();
            row.querySelector('.req-row-decide').remove();
            renderLink(row, req);
            const actions = row.querySelector('.req-row-actions');
            const here = openLink(req);
            if (here) {
                const label = here.label === 'Listen' ? 'Open audiobook' : 'Open series';
                const open = el('a', 'btn btn-sm btn-secondary', label);
                open.href = here.href;
                open.setAttribute('aria-label', `${label}: ${req.title}`);
                actions.append(open);
                row.append(actions); // compact: beside the text
            } else {
                actions.remove();
            }
            reviewEl.append(row);
        });
    }
    // Show more: the next ten already loaded, else the server's next page.
    reviewMore.addEventListener('click', async () => {
        const shown = reviewEl.querySelectorAll('.req-row').length;
        try {
            if (decided.length <= decidedLimit && decidedHasMore) await loadDecided(decidedPage + 1);
        } catch (err) {
            if (!signal.aborted) toast(networkMessage(err, 'Requests could not be loaded'), 'danger');
            return;
        }
        if (signal.aborted || tab !== 'decided') return;
        decidedLimit += MINE_PAGE;
        renderDecided();
        reviewEl.querySelectorAll('.req-row')[shown]?.focus();
    }, { signal });

    /**
     * The queue (oldest first), then the requests not out yet under "Coming
     * soon" (soonest first). keep: the rows already on screen are moved,
     * not rebuilt (a choice or a pasted URL in one is kept), except
     * `rebuild` (a request id whose answer changed); a fresh load builds
     * every row.
     */
    function renderPending({ keep = false, rebuild = null } = {}) {
        const shown = keep ? new Map([...reviewEl.querySelectorAll(':scope > .req-row[data-request-id]')].map((r) => [r.dataset.requestId, r])) : new Map();
        reviewEl.innerHTML = '';
        if (!pending.length) {
            emptyState(reviewEl, 'Nothing to review.', 'New requests from readers appear here.');
            return;
        }
        const rowFor = (req) => (String(req.id) !== String(rebuild) && shown.get(String(req.id))) || reviewRow(req);
        const { queue, soon } = reviewGroups(pending);
        if (!queue.length) emptyState(reviewEl, 'Nothing to review now.', 'The requests below aren’t out yet.');
        queue.forEach((req) => reviewEl.append(rowFor(req)));
        if (soon.length) {
            const head = el('li', 'req-group-head');
            const title = el('h3', 'req-group-title', 'Coming soon ');
            title.id = 'reqReviewSoonTitle';
            title.append(el('span', 'req-tab-count', `(${soon.length})`));
            head.append(title, el('p', 'req-group-body', 'Not out yet: nothing is searched for or downloaded before the release day. You can still approve or decline them.'));
            reviewEl.append(head);
            soon.forEach((req) => reviewEl.append(rowFor(req)));
        }
    }

    /** "Details: Hardcover ↗ · …": the request's own catalogue pages, on every row kind; no line without any. */
    function renderCatalogueLinks(row, req) {
        const p = row.querySelector('.req-row-catalogue');
        const links = catalogueLinks(req);
        if (!links.length) { p.remove(); return; }
        p.append(el('span', 'req-row-label', 'Details: '));
        links.forEach(({ label, url }, i) => {
            if (i > 0) p.append(' · ');
            const a = el('a', 'req-open-link', `${label} ↗`);
            a.href = url;
            a.target = '_blank';
            a.rel = 'noopener noreferrer';
            a.setAttribute('referrerpolicy', 'no-referrer');
            a.setAttribute('aria-label', `${label}: ${req.title} (opens in a new tab)`);
            p.append(a);
        });
    }

    /** The reader's link: plain text, and an explicit "Open link" (new tab, no referrer). Never fetched. */
    function renderLink(row, req) {
        const p = row.querySelector('.req-row-link');
        if (!req.link) { p.remove(); return; }
        p.append(el('span', 'req-row-label', 'Link: '), el('span', 'req-link-text', req.link), ' ');
        let safe = false;
        try { safe = ['http:', 'https:'].includes(new URL(req.link).protocol); } catch (_) { safe = false; }
        if (safe) {
            const a = el('a', 'req-open-link', 'Open link');
            a.href = req.link;
            a.target = '_blank';
            a.rel = 'noopener noreferrer';
            a.setAttribute('referrerpolicy', 'no-referrer');
            a.setAttribute('aria-label', `Open link for ${req.title} in a new tab`);
            p.append(a);
        }
    }

    function reviewRow(req) {
        const row = baseRow(req, { showWho: true, also: 'names' });
        clampSynopsis(row.querySelector('.req-row-synopsis'), req.description, null);
        renderLink(row, req);
        const decide = row.querySelector('.req-row-decide');
        const actions = row.querySelector('.req-row-actions');
        const errorBox = el('div', 'alert alert-danger req-row-error', '');
        errorBox.setAttribute('role', 'alert');
        errorBox.hidden = true;

        // An uploaded book: matched and added on its own review page. A book
        // asked for by title has no file yet: the owner finds and uploads it.
        // An audiobook arrives by itself (a download, the inbox): its search
        // on the audiobooks page, no shortlist, no approve.
        if (req.review_url) {
            const label = reviewLabel(req);
            const review = el('a', 'btn btn-sm btn-primary', label);
            review.href = req.review_url;
            review.setAttribute('aria-label', `${label}: ${req.title}`);
            const decline = el('button', 'btn btn-sm btn-outline-danger req-decline-btn', 'Decline');
            decline.type = 'button';
            decline.setAttribute('aria-label', `Decline ${req.title}`);
            decline.addEventListener('click', () => openDecline(req, decline), { signal });
            // A wanted book the library already has: say so, and close the
            // request with that book in one click; its page (the upload) is
            // still there for a different book or edition.
            const bookId = libraryBookId(req);
            if (bookId !== null) {
                const have = el('p', 'req-row-inlibrary', '');
                const open = el('a', '', 'Open the book');
                open.href = `/novels/${bookId}`;
                open.setAttribute('aria-label', `Open the library's book for ${req.title}`);
                have.append(el('strong', '', 'Already in the library.'), ' ', open);
                decide.before(have);
                const ready = el('button', 'btn btn-sm btn-primary', 'It’s in the library: mark ready');
                ready.type = 'button';
                ready.setAttribute('aria-label', `${req.title} is in the library: mark the request ready`);
                ready.addEventListener('click', () => markInLibrary(req, row, ready, errorBox), { signal });
                actions.append(ready);
                review.className = 'btn btn-sm btn-secondary';
            }
            // (Not "Find the audiobook" under Coming soon: nothing is searched before its day.)
            if (showsReviewLink(req)) actions.append(review);
            // An audiobook request: or fulfil it with an audiobook already here.
            if (req.medium === 'audiobook') {
                const use = el('button', 'btn btn-sm btn-secondary', 'Use one in the library');
                use.type = 'button';
                use.setAttribute('aria-label', `Use an audiobook in the library for ${req.title}`);
                use.addEventListener('click', () => openAudiobookPicker(req, use), { signal });
                actions.append(use);
            }
            actions.append(releaseButton(req), decline);
            actions.after(errorBox);
            return row;
        }

        let chosen = () => ({});
        const cands = Array.isArray(req.candidates) ? req.candidates : [];
        if (cands.length) {
            chosen = renderCandidates(decide, req);
        } else {
            chosen = renderFreeTextApprove(decide, req);
        }

        const approve = el('button', 'btn btn-sm btn-primary', 'Approve');
        approve.type = 'button';
        approve.setAttribute('aria-label', `Approve ${req.title}`);
        const decline = el('button', 'btn btn-sm btn-outline-danger req-decline-btn', 'Decline');
        decline.type = 'button';
        decline.setAttribute('aria-label', `Decline ${req.title}`);
        approve.addEventListener('click', () => approveRequest(req, row, approve, chosen, errorBox, false), { signal });
        decline.addEventListener('click', () => openDecline(req, decline), { signal });
        actions.append(approve, releaseButton(req), decline);
        actions.after(errorBox);
        return row;
    }

    /** A pending row's "Release date" (the dialog below). */
    function releaseButton(req) {
        const btn = el('button', 'btn btn-sm btn-ghost req-release-btn', 'Release date');
        btn.type = 'button';
        btn.setAttribute('aria-label', `Release date of ${req.title}`);
        btn.addEventListener('click', () => openReleaseDate(req, btn), { signal });
        return btn;
    }

    /** The ranked shortlist as radios; returns the approve body for the choice. */
    function renderCandidates(box, req) {
        const fs = el('fieldset', 'req-cands');
        const legend = el('legend', 'req-cands-legend', 'Add it from');
        fs.append(legend);
        const ranking = rankingInProgress(req);
        if (ranking) {
            const note = el('p', 'req-ranking');
            note.innerHTML = '<span class="spinner-border spinner-border-sm" aria-hidden="true"></span>';
            note.append(el('span', null, 'Ranking in progress… the sources are being checked.'));
            note.setAttribute('role', 'status');
            fs.append(note);
            watchRanking(req);
        }
        const list = el('ul', 'req-cands-list');
        list.setAttribute('role', 'list');
        const ordered = orderCandidates(req.candidates);
        const preselect = defaultCandidate(req.candidates);
        const name = `cand-${req.id}`;
        ordered.forEach((c) => {
            const li = el('li', `req-cand${selectable(c) ? '' : ' is-disabled'}`);
            const label = el('label', 'req-cand-label');
            const input = document.createElement('input');
            input.type = 'radio';
            input.name = name;
            input.value = String(c.index);
            input.disabled = !selectable(c);
            input.checked = c.index === preselect;
            const text = el('span', 'req-cand-text');
            text.append(el('span', 'req-cand-name', c.source_name || c.source || 'Source'));
            if (c.reason) text.append(el('span', 'req-cand-reason', c.reason));
            // The server's reason line already carries the numbers; the
            // detail line only stands in when there is no reason.
            const detail = c.error || c.reason ? '' : candidateDetail(c);
            if (detail) text.append(el('span', 'req-cand-detail', detail));
            label.append(input, text);
            li.append(label);
            list.append(li);
        });
        fs.append(list);
        if (req.medium === 'manga') {
            const rerank = el('button', 'disc-more req-rerank', 'Refresh ranking');
            rerank.type = 'button';
            rerank.disabled = ranking;
            rerank.addEventListener('click', () => rerankRequest(req, rerank), { signal });
            fs.append(rerank);
        }
        box.append(fs);
        return () => {
            const picked = fs.querySelector(`input[name="${name}"]:checked`);
            if (!picked) return { error: 'Choose a source to add it from.' };
            return { candidate: Number(picked.value) };
        };
    }

    /**
     * A free-text request: paste the series page to add (url, optional title),
     * or link a series already in the library (looked up by name through the
     * palette's /palette?q= novel search).
     */
    function renderFreeTextApprove(box, req) {
        const fs = el('fieldset', 'req-cands req-free-approve');
        fs.append(el('legend', 'req-cands-legend', 'Add it from'));
        const name = `how-${req.id}`;
        const modeRow = el('div', 'req-radio-row');
        const mkRadio = (value, text, checked) => {
            const l = el('label', 'req-radio');
            const i = document.createElement('input');
            i.type = 'radio'; i.name = name; i.value = value; i.checked = checked;
            l.append(i, ` ${text}`);
            modeRow.append(l);
            return i;
        };
        const urlMode = mkRadio('url', 'A series page', true);
        mkRadio('library', 'It’s already in the library', false);
        fs.append(modeRow);

        const urlBox = el('div', 'req-free-fields');
        const urlId = `reqUrl${req.id}`;
        const urlLabel = el('label', 'form-label', 'Series page URL');
        urlLabel.htmlFor = urlId;
        const url = document.createElement('input');
        url.type = 'url'; url.id = urlId; url.className = 'form-control'; url.inputMode = 'url';
        url.placeholder = 'Paste the series page to add'; url.maxLength = 2048;
        const titleId = `reqUrlTitle${req.id}`;
        const titleLabel = el('label', 'form-label', 'Title (optional)');
        titleLabel.htmlFor = titleId;
        const title = document.createElement('input');
        title.type = 'text'; title.id = titleId; title.className = 'form-control'; title.maxLength = 255;
        title.placeholder = req.title;
        urlBox.append(urlLabel, url, titleLabel, title);

        const libBox = el('div', 'req-free-fields');
        libBox.hidden = true;
        const findId = `reqFind${req.id}`;
        const findLabel = el('label', 'form-label', 'Series in the library');
        findLabel.htmlFor = findId;
        const find = document.createElement('input');
        find.type = 'search'; find.id = findId; find.className = 'form-control'; find.autocomplete = 'off';
        find.placeholder = 'Type a name…'; find.value = req.title;
        const matches = el('ul', 'req-cands-list req-lib-matches');
        matches.setAttribute('role', 'list');
        matches.setAttribute('aria-live', 'polite');
        libBox.append(findLabel, find, matches);
        fs.append(urlBox, libBox);
        box.append(fs);

        let timer = null;
        let looked = '';
        const lookup = async () => {
            const q = find.value.trim();
            if (q === looked) return;
            looked = q;
            matches.innerHTML = '';
            if (q.length < 2) return;
            try {
                const r = await api('GET', `/palette?q=${encodeURIComponent(q)}`, undefined, signal);
                if (find.value.trim() !== q) return;
                const novels = (r.ok && Array.isArray(r.data.novels)) ? r.data.novels : [];
                matches.innerHTML = '';
                if (!novels.length) {
                    matches.append(el('li', 'req-muted-line', 'No series in the library matches.'));
                    return;
                }
                novels.forEach((n, i) => {
                    const li = el('li', 'req-cand');
                    const label = el('label', 'req-cand-label');
                    const input = document.createElement('input');
                    input.type = 'radio'; input.name = `lib-${req.id}`; input.value = String(n.id); input.checked = i === 0;
                    const text = el('span', 'req-cand-text');
                    text.append(el('span', 'req-cand-name', n.name));
                    if (n.author) text.append(el('span', 'req-cand-detail', n.author));
                    label.append(input, text);
                    li.append(label);
                    matches.append(li);
                });
            } catch (_) { /* aborted or offline: the list stays empty */ }
        };
        find.addEventListener('input', () => { clearTimeout(timer); timer = setTimeout(lookup, 250); }, { signal });
        modeRow.addEventListener('change', () => {
            // A message about the other way's field goes with it.
            [url, title, find].forEach(clearFieldError);
            const lib = !urlMode.checked;
            urlBox.hidden = lib;
            libBox.hidden = !lib;
            if (lib) lookup();
        }, { signal });

        return () => {
            if (urlMode.checked) {
                const u = url.value.trim();
                if (!u) return { error: 'Paste the series page to add it from.', focus: url };
                return { url: u, ...(title.value.trim() ? { title: title.value.trim() } : {}) };
            }
            const picked = matches.querySelector('input:checked');
            if (!picked) return { error: 'Choose the series in the library.', focus: find };
            return { novel_id: Number(picked.value) };
        };
    }

    async function approveRequest(req, row, btn, chosen, errorBox, force) {
        const choice = chosen();
        errorBox.hidden = true;
        errorBox.innerHTML = '';
        row.querySelectorAll('.req-free-fields .is-invalid').forEach(clearFieldError);
        if (choice.error) {
            // About a field (the page to add it from, the series to link): under it.
            if (choice.focus) {
                showFieldError(choice.focus, choice.error);
                choice.focus.focus();
                return;
            }
            errorBox.textContent = choice.error;
            errorBox.hidden = false;
            return;
        }
        btn.disabled = true;
        btn.setAttribute('aria-busy', 'true');
        try {
            const r = await api('POST', `/api/v1/requests/${req.id}/approve`, { ...choice, ...(force ? { force: true } : {}) }, signal);
            if (r.ok) {
                toast(r.data.created
                    ? `Approved “${req.title}”: added to the library, chapters are downloading.`
                    : `Approved “${req.title}”: linked to the series in the library.`, 'success');
                removePending(req.id, row);
                if ((req.requested_by && mine.some((m) => m.id === req.id))) loadMine(1);
                return;
            }
            const code = r.data && r.data.code;
            if (code === 'duplicate') {
                // Same title from another source: say which, offer to add it anyway.
                errorBox.className = 'alert alert-warning req-row-error';
                errorBox.textContent = messageOf(r, 'Already in the library');
                const dup = r.data.duplicate;
                const wrap = el('div', 'req-row-error-actions');
                const anyway = el('button', 'btn btn-sm btn-secondary', 'Add anyway');
                anyway.type = 'button';
                anyway.addEventListener('click', () => approveRequest(req, row, btn, chosen, errorBox, true), { signal });
                wrap.append(anyway);
                if (dup && dup.id) {
                    const open = el('a', 'btn btn-sm btn-ghost', 'Open existing');
                    open.href = `/novels/${dup.id}`;
                    wrap.append(open);
                }
                errorBox.append(wrap);
                errorBox.hidden = false;
                anyway.focus({ preventScroll: true });
                return;
            }
            // A 422 about the pasted page or its title: under that field.
            const found = r.status === 422 ? fieldErrorFrom(r.data, ['url', 'title']) : null;
            const field = found ? row.querySelector(found.name === 'url' ? `#reqUrl${req.id}` : `#reqUrlTitle${req.id}`) : null;
            if (field) {
                showFieldError(field, found.message);
                field.focus();
                return;
            }
            errorBox.className = 'alert alert-danger req-row-error';
            errorBox.textContent = messageOf(r, 'The request was not approved');
            errorBox.hidden = false;
            if (code === 'not_pending' || r.status === 404) loadReview();
        } catch (err) {
            if (signal.aborted) return;
            errorBox.className = 'alert alert-danger req-row-error';
            errorBox.textContent = networkMessage(err, 'The request was not approved');
            errorBox.hidden = false;
        } finally {
            if (!signal.aborted) {
                btn.disabled = false;
                btn.setAttribute('aria-busy', 'false');
            }
        }
    }

    /** "It's in the library: mark ready": the request is approved with the library's book, and its readers are told. */
    async function markInLibrary(req, row, btn, errorBox) {
        const body = libraryBookBody(req);
        if (!body) return;
        errorBox.hidden = true;
        errorBox.textContent = '';
        btn.disabled = true;
        btn.setAttribute('aria-busy', 'true');
        try {
            const r = await api('POST', `/api/v1/requests/${req.id}/approve`, body, signal);
            if (r.ok) {
                toast(`Marked ready: “${req.title}” was already in the library.`, 'success');
                removePending(req.id, row);
                if (mine.some((m) => m.id === req.id)) loadMine(1);
                return;
            }
            errorBox.textContent = messageOf(r, 'The request was not marked ready');
            errorBox.hidden = false;
            // Decided elsewhere, or the book went: the list is out of date.
            if (r.status === 409 || r.status === 404 || (r.data && r.data.code === 'unknown_novel')) loadReview();
        } catch (err) {
            if (!signal.aborted) {
                errorBox.textContent = networkMessage(err, 'The request was not marked ready');
                errorBox.hidden = false;
            }
        } finally {
            if (!signal.aborted && btn.isConnected) {
                btn.disabled = false;
                btn.removeAttribute('aria-busy');
            }
        }
    }

    function removePending(id, row) {
        const sibling = (node, dir) => {
            let n = node[dir];
            while (n && !n.matches('.req-row')) n = n[dir];
            return n;
        };
        const next = sibling(row, 'nextElementSibling') || sibling(row, 'previousElementSibling');
        pending = pending.filter((p) => p.id !== id);
        row.remove();
        setCount(pending.length);
        renderPending({ keep: true }); // the groups and their counts (the other rows are kept)
        (next?.querySelector('button, a, input') || reviewSec.querySelector('[data-review-tab="pending"]'))?.focus({ preventScroll: true });
    }

    // ---- Decline -----------------------------------------------------------------
    let declining = null;
    function openDecline(req, opener) {
        declining = req;
        $('reqDeclineSubject').textContent = `${req.title} — asked by ${(req.requested_by && req.requested_by.name) || 'a reader'}`;
        $('reqDeclineReason').value = '';
        declineCount();
        declineDlg.open('#reqDeclineReason');
        declineDlg.setOpener(opener);
    }

    declineDlg.form.addEventListener('submit', async (e) => {
        e.preventDefault();
        const req = declining;
        if (!req) return;
        declineDlg.busy(true);
        declineDlg.error('');
        const reason = $('reqDeclineReason').value.trim();
        try {
            const r = await api('POST', `/api/v1/requests/${req.id}/decline`, reason ? { reason } : {}, signal);
            if (!r.ok) {
                declineDlg.failed(r, 'The request was not declined');
                if (r.data && r.data.code === 'not_pending') loadReview();
                return;
            }
            declineDlg.setOpener(null);
            declineDlg.close();
            toast(`Declined “${req.title}”.`, 'success');
            const row = reviewEl.querySelector(`[data-request-id="${req.id}"]`);
            if (row) removePending(req.id, row);
            if (mine.some((m) => m.id === req.id)) loadMine(1);
        } catch (err) {
            if (!signal.aborted) declineDlg.error(networkMessage(err, 'The request was not declined'));
        } finally {
            if (!signal.aborted) declineDlg.busy(false);
        }
    }, { signal });

    // ---- Release date (the owner dates a pending request) -------------------------------
    let dating = null;
    const releaseInput = $('reqReleaseDate');
    const releaseOut = $('reqReleaseOut');
    const releaseAuto = $('reqReleaseAuto');

    function openReleaseDate(req, opener) {
        dating = req;
        $('reqReleaseSubject').textContent = `${req.title} — asked by ${(req.requested_by && req.requested_by.name) || 'a reader'}`;
        $('reqReleaseNow').textContent = releaseDateSummary(req);
        releaseInput.value = req.release_date || '';
        releaseAuto.hidden = !canUseCatalogueDate(req);
        releaseDlg.open('#reqReleaseDate');
        releaseDlg.setOpener(opener);
    }

    function releaseBusy(on) {
        releaseDlg.busy(on);
        releaseOut.disabled = on;
        releaseAuto.disabled = on;
    }

    async function sendReleaseDate(action) {
        const req = dating;
        if (!req) return;
        const choice = releaseDateBody(action, releaseInput.value);
        if (choice.error) {
            releaseDlg.error(choice.error, null, releaseInput);
            releaseInput.focus();
            return;
        }
        releaseBusy(true);
        releaseDlg.error('');
        try {
            const r = await api('PUT', `/api/v1/requests/${req.id}/release-date`, choice.body, signal);
            if (!r.ok) {
                releaseDlg.failed(r, 'The release date was not saved');
                if ((r.data && r.data.code === 'not_pending') || r.status === 404) loadReview();
                return;
            }
            const updated = r.data.request;
            pending = pending.map((p) => (p.id === updated.id ? updated : p));
            renderPending({ keep: true, rebuild: updated.id }); // the row moves to the queue or to Coming soon
            const moved = reviewEl.querySelector(`[data-request-id="${updated.id}"] .req-release-btn`);
            releaseDlg.setOpener(moved);
            releaseDlg.close();
            moved?.closest('.req-row')?.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
            toast(releaseDateSaved(action, updated), 'success');
            if (mine.some((m) => m.id === updated.id)) {
                mine = mine.map((m) => (m.id === updated.id ? { ...m, ...updated, mine: m.mine, can_cancel: m.can_cancel } : m));
                renderMine();
            }
        } catch (err) {
            if (!signal.aborted) releaseDlg.error(networkMessage(err, 'The release date was not saved'));
        } finally {
            if (!signal.aborted) releaseBusy(false);
        }
    }

    releaseDlg.form.addEventListener('submit', (e) => {
        e.preventDefault();
        sendReleaseDate('save');
    }, { signal });
    releaseOut.addEventListener('click', () => sendReleaseDate('out'), { signal });
    releaseAuto.addEventListener('click', () => sendReleaseDate('automatic'), { signal });

    // ---- "Use one in the library" (an audiobook request) -----------------------------
    let fulfilling = null;
    let pickerTimer = null;
    let pickerLooked = null;
    const pickerFind = $('reqAudiobookFind');
    const pickerList = $('reqAudiobookList');

    function openAudiobookPicker(req, opener) {
        fulfilling = req;
        $('reqAudiobookSubject').textContent = `${req.title} — asked by ${(req.requested_by && req.requested_by.name) || 'a reader'}`;
        pickerFind.value = req.title;
        pickerLooked = null;
        pickerList.innerHTML = '';
        audiobookDlg.open('#reqAudiobookFind');
        audiobookDlg.setOpener(opener);
        lookupAudiobooks();
    }

    async function lookupAudiobooks() {
        const req = fulfilling;
        const q = pickerFind.value.trim();
        if (!req || q === pickerLooked) return;
        pickerLooked = q;
        pickerList.innerHTML = '';
        pickerList.append(el('li', 'req-muted-line', 'Looking…'));
        try {
            const r = await api('GET', `/api/v1/audiobooks?search=${encodeURIComponent(q)}`, undefined, signal);
            if (pickerFind.value.trim() !== q || fulfilling !== req) return;
            pickerList.innerHTML = '';
            const choices = audiobookChoices(r.ok && Array.isArray(r.data.audiobooks) ? r.data.audiobooks : [], req);
            if (!r.ok) {
                pickerList.append(el('li', 'req-muted-line', messageOf(r, 'The audiobooks could not be listed')));
                return;
            }
            if (!choices.length) {
                pickerList.append(el('li', 'req-muted-line', 'No audiobook in the library matches.'));
                return;
            }
            const preselected = preselectedAudiobook(choices);
            choices.forEach((c) => {
                const li = el('li', 'req-cand');
                const label = el('label', 'req-cand-label');
                const input = document.createElement('input');
                input.type = 'radio'; input.name = 'reqAudiobookPick'; input.value = String(c.id); input.checked = c.id === preselected;
                const text = el('span', 'req-cand-text');
                text.append(el('span', 'req-cand-name', c.title));
                if (c.suggested) text.append(' ', el('span', 'badge badge-success', 'Same title'));
                text.append(el('span', 'req-cand-detail', c.detail));
                label.append(input, text);
                li.append(label);
                pickerList.append(li);
            });
        } catch (_) {
            if (!signal.aborted && fulfilling === req) {
                pickerList.innerHTML = '';
                pickerList.append(el('li', 'req-muted-line', 'The audiobooks could not be listed.'));
            }
        }
    }

    pickerFind.addEventListener('input', () => { clearTimeout(pickerTimer); pickerTimer = setTimeout(lookupAudiobooks, 250); }, { signal });
    signal.addEventListener('abort', () => clearTimeout(pickerTimer), { once: true });

    audiobookDlg.form.addEventListener('submit', async (e) => {
        e.preventDefault();
        const req = fulfilling;
        if (!req) return;
        const picked = pickerList.querySelector('input:checked');
        if (!picked) {
            audiobookDlg.error('Choose the audiobook to fulfil it with.', null, $('reqAudiobookFind'));
            return;
        }
        audiobookDlg.busy(true);
        audiobookDlg.error('');
        try {
            const r = await api('POST', `/api/v1/requests/${req.id}/approve`, { audiobook_id: Number(picked.value) }, signal);
            if (!r.ok) {
                const problem = audiobookApproveError(r.status, r.data);
                audiobookDlg.error(problem.text);
                if (problem.reload) loadReview();
                return;
            }
            audiobookDlg.setOpener(null);
            audiobookDlg.close();
            fulfilling = null;
            toast(`Approved “${req.title}”: its readers can listen now.`, 'success');
            const row = reviewEl.querySelector(`[data-request-id="${req.id}"]`);
            if (row) removePending(req.id, row);
            if (mine.some((m) => m.id === req.id)) loadMine(1);
        } catch (err) {
            if (!signal.aborted) audiobookDlg.error(networkMessage(err, 'The request was not approved'));
        } finally {
            if (!signal.aborted) audiobookDlg.busy(false);
        }
    }, { signal });

    // ---- Ranking -----------------------------------------------------------------
    async function rerankRequest(req, btn) {
        btn.disabled = true;
        try {
            const r = await api('POST', `/api/v1/requests/${req.id}/rerank`, {}, signal);
            if (!r.ok) {
                toast(messageOf(r, 'The ranking was not refreshed'), 'danger');
                btn.disabled = false;
                return;
            }
            toast('Ranking the sources again. This can take a few minutes.', 'info');
            const fresh = r.data.request || req;
            watchRanking(fresh, req.candidates_ranked_at || '');
            const row = btn.closest('.req-row');
            const note = el('p', 'req-ranking');
            note.innerHTML = '<span class="spinner-border spinner-border-sm" aria-hidden="true"></span>';
            note.append(el('span', null, 'Ranking in progress… the sources are being checked.'));
            note.setAttribute('role', 'status');
            row?.querySelector('.req-cands-legend')?.after(note);
        } catch (err) {
            if (signal.aborted) return;
            btn.disabled = false;
            toast(networkMessage(err, 'The ranking was not refreshed'), 'danger');
        }
    }

    /**
     * Re-read a request until its ranking finishes (candidates_ranked_at set,
     * or changed from `before`), then redraw its row in place.
     */
    function watchRanking(req, before = null) {
        if (rankWatch.has(req.id)) return;
        let tries = 0;
        const tick = async () => {
            tries++;
            try {
                const r = await api('GET', `/api/v1/requests/${req.id}`, undefined, signal);
                if (!r.ok) { rankWatch.delete(req.id); return; }
                const fresh = r.data.request;
                const done = fresh.candidates_ranked_at && fresh.candidates_ranked_at !== before;
                if (done || fresh.status !== 'pending') {
                    rankWatch.delete(req.id);
                    const i = pending.findIndex((p) => p.id === req.id);
                    const row = reviewEl.querySelector(`[data-request-id="${req.id}"]`);
                    if (fresh.status !== 'pending') {
                        if (row) removePending(req.id, row);
                        return;
                    }
                    if (i >= 0) pending[i] = fresh;
                    if (row && tab === 'pending') row.replaceWith(reviewRow(fresh));
                    return;
                }
            } catch (_) {
                if (signal.aborted) return;
            }
            if (tries >= RANK_POLL_MAX) { rankWatch.delete(req.id); return; }
            rankWatch.set(req.id, setTimeout(tick, RANK_POLL_MS));
        };
        rankWatch.set(req.id, setTimeout(tick, RANK_POLL_MS));
    }
    signal.addEventListener('abort', () => rankWatch.forEach((t) => clearTimeout(t)), { once: true });

    // ---- Start ---------------------------------------------------------------------
    loadMine(1);
}
