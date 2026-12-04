/**
 * The Find panel of the request pages: a search across every source of a
 * medium and, under it, the Discover shelf of that medium's charts, with
 * the request dialogs (resources/views/requests/_find.blade.php and
 * _find_templates.blade.php). The Requests page (./requests.js) runs it
 * with the medium picker; Discover runs it for Books and Comics with the
 * medium fixed by the page (data-fixed-medium on the panel's root).
 *
 *   search      POST /api/v1/requests/searches, then GET …/{id} every 1.5 s
 *               request a result: POST /api/v1/requests {search_id, key, note}
 *               (a book, when the server answers audiobook_requests: the
 *               dialog offers Book and / or Audiobook, one POST per format,
 *               the book first, format: 'audiobook' for the audiobook; one
 *               combined message after; a book card already in the library
 *               or requested offers "Ask for the audiobook")
 *               "Me too" (someone else asked): the same POST, no note
 *               → 200 {joined: true}
 *               free text:        POST /api/v1/requests {title, medium, link, note}
 *   shelf       GET /api/v1/requests/browse?medium=&list=&page= (the medium's
 *               charts: books, novels, manga or comics)
 *               request / "Me too": POST /api/v1/requests {medium, list, page, key, note}
 *               (the page the card came from); 410 browse_expired → reload the list
 *               books: All books · Fiction · Non-fiction and, with a shelf, its
 *               genres (the answer's `genres`): &genre=fiction or fiction:fantasy
 *               on every call (and in the request body); kept in the page's
 *               URL (?shelf=&genre=&chart=, history.replaceState) for a reload
 *               or the back button
 *   categories  right-click / long-press a search or shelf card → "Add to
 *               category" (./categories.js): in the library → PUT
 *               /api/v1/lists/memberships; otherwise the request is made (or
 *               joined) with {categories}, applied when it is available. A
 *               taken card greys out with "In …" / "Requested · …".
 *
 * Errors show the API's `message` verbatim.
 */
import {
    api, messageOf, networkMessage, sleep, el, toast, storedGet, storedSet,
    fillCover, clampSynopsis, bindCounter, makeDialog, teardownOnLeave,
} from './requests-dom';
import {
    POLL_MS, resultAction, sourceLine, skippedLine, searchingLine,
    retryAfterSeconds, requestedAfterLeaving,
    browseUrl, browseState, browseLoadingLine, shelfMetaLine, newResults, requestBody,
    BOOK_SHELVES, genreParam, readShelfState, validShelfState, shelfStateQuery, fallbackChart, chartToKeep, shelfHeading,
    formatChoices, chosenFormats, audiobookAction, formatOutcome,
    MEDIUM_STORAGE_KEY, initialMedium, initialQuery, mediumNoun, searchBox, seriesLine,
    withComingSoon, requestedLine, noMatchHint,
} from './requests-logic';
import { rowsForResult, membershipDiff, chosenIds, isTaken, badgeText } from './categories-logic';
import { openCategorySheet, loadCategories } from './categories';
import { emptyStateElement } from './empty-state';

/**
 * Bind the Find panel inside `root`.
 *   signal       drops every listener, timer and fetch when the page is left
 *   fixedMedium  the medium the page shows (Discover), or null: the picker
 *                (#reqMedium) chooses, remembered in localStorage
 *   sourceCounts sources per medium, for "Searching N sources…"
 *   onChange     a request was made or joined (the page reloads its lists)
 *   onInteract   the reader typed a search or picked a medium
 *   owner        the viewer is the owner: no "ask the owner" wording
 * Returns what the rest of the Requests page needs of it.
 */
export function initFind({ root, signal, fixedMedium = null, sourceCounts = {}, onChange = () => {}, onInteract = () => {}, owner = false }) {
    const $ = (id) => document.getElementById(id);
    const resultTpl = $('reqResultTpl');
    const shelfTpl = $('reqShelfTpl');
    const pageQuery = new URLSearchParams(window.location.search);
    const refreshAfterChange = () => onChange();

    const noteDlg = makeDialog($('reqNoteDialog'), signal);
    const freeDlg = makeDialog($('reqFreeDialog'), signal);
    const noteCount = bindCounter($('reqNoteText'), $('reqNoteCount'), signal);
    const freeCount = bindCounter($('reqFreeNote'), $('reqFreeCount'), signal);

    // ============================================================================
    // A. Search
    // ============================================================================
    const form = $('reqSearchForm');
    const queryEl = $('reqQuery');
    const searchBtn = $('reqSearchBtn');
    const statusEl = $('reqSearchStatus');
    const errorEl = $('reqSearchError');
    const resultsEl = $('reqResults');
    const skippedEl = $('reqSkipped');
    const hintEl = $('reqSearchHint');
    const mediumBtns = [...root.querySelectorAll('#reqMedium [data-medium]')];

    // The page's own medium (Discover), else books first, or the reader's last choice.
    let medium = fixedMedium || initialMedium(storedGet(MEDIUM_STORAGE_KEY), pageQuery.get('medium'));
    let searching = false;
    // Readers can ask for audiobooks here: the API's audiobook_requests (any answer that carries it).
    let audiobookRequests = false;
    const noteAudiobooks = (data) => {
        if (data && typeof data.audiobook_requests === 'boolean') audiobookRequests = data.audiobook_requests;
    };
    let retryUntil = 0;
    let retryTimer = null;

    // ---- Card registry -----------------------------------------------------------
    // A work can be in the search results and on the shelf (or on two shelf
    // lists) at once, under the same key: every card of a key is updated
    // together. An entry: {card, result, origin}; origin says what to post —
    // {type: 'search', searchId} or {type: 'shelf', list, page}.
    const cards = new Map(); // result key → Set of entries

    function register(entry) {
        if (!cards.has(entry.result.key)) cards.set(entry.result.key, new Set());
        cards.get(entry.result.key).add(entry);
        bindCategoryPress(entry);
        renderAction(entry);
    }

    // ---- D. Categories: long-press / right-click a card ---------------------------
    // The reader's categories, loaded once on first use (names for the badges too).
    let categories = null;
    let categoriesLoading = null;
    function withCategories() {
        if (categories) return Promise.resolve(categories);
        categoriesLoading ??= loadCategories().then((lists) => {
            categoriesLoading = null;
            if (lists) {
                categories = lists;
                for (const set of cards.values()) for (const entry of set) renderAction(entry);
            }
            return lists;
        });
        return categoriesLoading;
    }
    function bindCategoryPress(entry) {
        const { card } = entry;
        let timer = null;
        let pressed = false;
        const open = () => { pressed = true; navigator.vibrate?.(15); addToCategory(entry); };
        card.addEventListener('contextmenu', (e) => { e.preventDefault(); open(); }, { signal });
        card.addEventListener('pointerdown', (e) => {
            if (e.pointerType !== 'touch') return;
            pressed = false;
            clearTimeout(timer);
            timer = setTimeout(open, 500);
        }, { signal });
        ['pointerup', 'pointercancel', 'pointerleave'].forEach((type) => card.addEventListener(type, () => clearTimeout(timer), { signal }));
        // The click that ends a long-press does not also request / open.
        card.addEventListener('click', (e) => {
            if (!pressed) return;
            pressed = false;
            e.preventDefault();
            e.stopImmediatePropagation();
        }, { capture: true, signal });
    }

    async function addToCategory(entry) {
        const lists = await withCategories();
        if (!lists || signal.aborted) return;
        const { result } = entry;
        const initial = rowsForResult(lists, result);
        const chosen = await openCategorySheet({
            title: 'Add to category',
            subtitle: result.in_library
                ? `${result.title} is in the library.`
                : `${result.title} — it is requested, and goes in these categories once it’s ready.`,
            rows: initial,
            applyText: result.in_library ? 'Save' : 'Request',
        });
        if (!chosen || signal.aborted) return;
        if (chosen.created && chosen.created.length) {
            categories = null;
            withCategories();
        }
        const ids = chosenIds(chosen);
        try {
            if (result.in_library && result.novel_id) {
                const diff = membershipDiff(initial, chosen);
                if (!diff.add.length && !diff.remove.length) return;
                const r = await api('PUT', '/api/v1/lists/memberships', { novel_ids: [Number(result.novel_id)], add: diff.add, remove: diff.remove }, signal);
                if (!r.ok) {
                    toast(messageOf(r, 'The categories were not saved'), 'danger');
                    return;
                }
                if (Array.isArray(r.data.lists)) categories = r.data.lists;
                updateKey(result.key, { in_categories: ids });
                toast(`Saved “${result.title}”.`, 'success');
                return;
            }
            const r = await api('POST', '/api/v1/requests', { ...requestBody(entry.origin, result.key), categories: ids }, signal);
            if (r.ok) {
                const request = r.data.request || {};
                updateKey(result.key, {
                    requested: { status: request.status || 'pending', by_me: true },
                    requested_categories: Array.isArray(request.requested_categories) ? request.requested_categories : ids,
                });
                toast(withComingSoon(r.data.joined
                    ? `You joined the request for “${result.title}”: it goes in your categories when it’s ready.`
                    : `Requested “${result.title}”: it goes in your categories when it’s ready.`, request), 'success');
                refreshAfterChange();
                return;
            }
            const code = r.data && r.data.code;
            if (code === 'in_library') {
                updateKey(result.key, { in_library: true, novel_id: r.data.novel_id || result.novel_id, in_categories: r.data.added_to_categories || [] });
                toast(`“${result.title}” is already in the library: saved in your categories.`, 'success');
                return;
            }
            if (code === 'already_requested') {
                updateKey(result.key, { requested: { status: r.data.status || 'pending', by_me: true }, requested_categories: r.data.requested_categories || ids });
                toast(`You already asked for “${result.title}”: your categories are saved on the request.`, 'success');
                return;
            }
            if (applyRefusal(entry, r)) return;
            toast(messageOf(r, 'The request was not made'), 'danger');
        } catch (err) {
            if (!signal.aborted) toast(networkMessage(err, 'The categories were not saved'), 'danger');
        }
    }

    function unregister(pred) {
        for (const [key, set] of cards) {
            for (const entry of set) if (pred(entry)) set.delete(entry);
            if (!set.size) cards.delete(key);
        }
    }

    /** Apply a change to every card of a key (the result objects differ per card) and redraw their actions. */
    function updateKey(key, patch) {
        for (const entry of cards.get(key) || []) {
            Object.assign(entry.result, patch);
            renderAction(entry);
        }
    }

    function syncMediumButtons() {
        mediumBtns.forEach((b) => {
            const on = b.dataset.medium === medium;
            b.classList.toggle('active', on);
            b.setAttribute('aria-pressed', on ? 'true' : 'false');
        });
        // The box says what it takes (a book search also takes a pasted link).
        const box = searchBox(medium);
        queryEl.placeholder = box.placeholder;
        queryEl.setAttribute('aria-label', box.label);
        queryEl.maxLength = box.maxLength;
        if (hintEl) {
            hintEl.textContent = box.hint || '';
            hintEl.hidden = !box.hint;
        }
    }

    mediumBtns.forEach((btn) => btn.addEventListener('click', () => {
        if (btn.dataset.medium === medium) return;
        medium = btn.dataset.medium;
        storedSet(MEDIUM_STORAGE_KEY, medium);
        syncMediumButtons();
        // The shelf follows the picker.
        switchShelf(medium);
    }, { signal }));

    function showSearchError(msg) {
        errorEl.textContent = msg || '';
        errorEl.hidden = !msg;
    }

    function setStatus(html, text) {
        if (html) {
            statusEl.innerHTML = '<span class="spinner-border spinner-border-sm" aria-hidden="true"></span>';
            statusEl.append(el('span', null, text));
        } else {
            statusEl.textContent = text || '';
        }
    }

    function syncSearchButton() {
        const waiting = Date.now() < retryUntil;
        searchBtn.disabled = searching || waiting;
        searchBtn.setAttribute('aria-busy', searching ? 'true' : 'false');
        searchBtn.textContent = searching ? 'Searching…' : 'Search';
    }

    function holdFor(seconds) {
        retryUntil = Date.now() + seconds * 1000;
        clearTimeout(retryTimer);
        retryTimer = setTimeout(() => { retryUntil = 0; syncSearchButton(); }, seconds * 1000);
        signal.addEventListener('abort', () => clearTimeout(retryTimer), { once: true });
        syncSearchButton();
    }

    form.addEventListener('submit', (e) => {
        e.preventDefault();
        runSearch();
    }, { signal });
    // The reader is busy here: a late tab choice must not move them away.
    queryEl.addEventListener('input', () => onInteract(), { signal });
    $('reqMedium')?.addEventListener('click', () => onInteract(), { signal });

    async function runSearch() {
        const q = queryEl.value.trim().replace(/\s+/g, ' ');
        if (searching || Date.now() < retryUntil) return;
        if (q === '') {
            showSearchError('Type what to search for.');
            queryEl.focus();
            return;
        }
        showSearchError('');
        skippedEl.hidden = true;
        resultsEl.innerHTML = '';
        resultsEl.setAttribute('aria-busy', 'true');
        unregister((e) => e.origin.type === 'search');
        searching = true;
        syncSearchButton();
        const started = Date.now();
        const count = sourceCounts[medium];
        setStatus(true, searchingLine(count, 0));
        // The line changes after SLOW_AFTER_MS without waiting for a poll.
        const ticker = setInterval(() => setStatus(true, searchingLine(count, Date.now() - started)), 1000);
        const searchMedium = medium;

        try {
            const r = await api('POST', '/api/v1/requests/searches', { q, medium: searchMedium }, signal);
            if (r.status === 429) {
                setStatus(false, '');
                showSearchError(messageOf(r, 'Search refused'));
                holdFor(retryAfterSeconds(r.headers.get('Retry-After')));
                return;
            }
            if (!r.ok) {
                setStatus(false, '');
                showSearchError(messageOf(r, 'The search could not start'));
                return;
            }
            const id = r.data.search && r.data.search.id;
            let search = r.data.search || {};
            while (search.status === 'running') {
                await sleep(POLL_MS, signal);
                const p = await api('GET', `/api/v1/requests/searches/${encodeURIComponent(id)}`, undefined, signal);
                noteAudiobooks(p.data);
                if (!p.ok) {
                    setStatus(false, '');
                    showSearchError(messageOf(p, 'The search was lost'));
                    return;
                }
                search = p.data.search || {};
            }
            setStatus(false, '');
            if (search.status !== 'done') {
                showSearchError(search.message || 'The search failed. Try again later.');
                return;
            }
            renderResults(search, id);
        } catch (err) {
            if (signal.aborted) return;
            setStatus(false, '');
            showSearchError(networkMessage(err, 'The search failed'));
        } finally {
            clearInterval(ticker);
            if (!signal.aborted) {
                searching = false;
                resultsEl.setAttribute('aria-busy', 'false');
                syncSearchButton();
            }
        }
    }

    function renderResults(search, searchId) {
        const results = Array.isArray(search.results) ? search.results : [];
        resultsEl.innerHTML = '';
        const skipped = skippedLine(search.skipped_sources);
        skippedEl.textContent = skipped;
        skippedEl.hidden = skipped === '';

        if (!results.length) {
            setStatus(false, '');
            // The one empty state, its action a button (it opens the by-title form).
            const li = emptyStateElement({ title: 'Nothing matched on any source.', body: noMatchHint(owner), tag: 'li' });
            const actions = el('div', 'nv-empty-actions');
            const anyway = el('button', 'btn btn-primary', 'Request it anyway');
            anyway.type = 'button';
            anyway.addEventListener('click', () => openFree({ title: search.query || '', medium: search.medium || medium }), { signal });
            actions.append(anyway);
            li.append(actions);
            resultsEl.append(li);
            return;
        }
        setStatus(false, `${results.length} result${results.length === 1 ? '' : 's'}`);
        results.forEach((result) => renderResult(result, searchId));
    }

    function renderResult(result, searchId) {
        const card = resultTpl.content.firstElementChild.cloneNode(true);
        fillCover(card.querySelector('.cover'), { title: result.title, author: result.author, coverUrl: result.cover_url });
        const title = card.querySelector('.req-card-title');
        title.textContent = result.title;
        title.title = result.title;
        card.querySelector('.disc-author').textContent = result.author || 'Unknown author';
        const series = card.querySelector('.req-series');
        if (series) {
            series.textContent = seriesLine(result);
            series.hidden = series.textContent === '';
        }
        card.querySelector('.req-sources').textContent = sourceLine(result.sources);
        clampSynopsis(card.querySelector('.disc-synopsis'), result.description, null);
        resultsEl.append(card);
        register({ card, result, origin: { type: 'search', searchId } });
    }

    function renderAction(entry) {
        const { card, result } = entry;
        // Taken (in a category, or requested by me): greyed with a badge.
        const taken = isTaken(result);
        card.classList.toggle('is-taken', taken);
        if (taken && !categories && !categoriesLoading) withCategories();
        let badge = card.querySelector('.req-cat-badge');
        const text = badgeText(result, categories || []);
        if (text) {
            if (!badge) {
                badge = el('span', 'req-cat-badge');
                card.querySelector('.cover')?.append(badge);
            }
            badge.textContent = text;
        } else {
            badge?.remove();
        }
        const slot = card.querySelector('.req-card-action');
        slot.innerHTML = '';
        const action = resultAction(result);
        // A shelf card's cover does what its action does, for request / open.
        card.dataset.action = action.kind;
        if (action.kind === 'open') {
            const a = el('a', 'btn btn-sm btn-secondary req-action', action.label);
            a.href = action.href;
            a.setAttribute('aria-label', `${result.title} is in the library — open it`);
            slot.append(a);
            appendAudiobookAction(entry, slot);
            return;
        }
        const btn = el('button', `btn btn-sm ${action.kind === 'request' || action.kind === 'join' ? 'btn-primary' : 'btn-secondary'} req-action`, action.label);
        btn.type = 'button';
        if (action.disabled) {
            // aria-disabled, not disabled: it stays focusable, so focus can
            // land on it after the request dialog closes.
            btn.setAttribute('aria-disabled', 'true');
            btn.classList.add('is-inert');
        }
        if (action.kind === 'request') {
            btn.setAttribute('aria-label', `Request ${result.title}`);
            btn.addEventListener('click', () => openNote(entry, btn), { signal });
        }
        if (action.kind === 'join') {
            btn.setAttribute('aria-label', `Me too: join the request for ${result.title}`);
            btn.title = 'Someone already asked for this. Join their request to hear when it’s ready.';
            btn.addEventListener('click', () => joinResult(entry, btn), { signal });
        }
        slot.append(btn);
        appendAudiobookAction(entry, slot);
    }

    /** A book in the library or already requested: its audiobook may still be asked for (quietly). */
    function appendAudiobookAction(entry, slot) {
        const alt = audiobookAction(entry.result, audiobookRequests);
        if (!alt) return;
        const ask = el('button', 'btn btn-sm btn-ghost req-action-alt', alt.label);
        ask.type = 'button';
        ask.setAttribute('aria-label', `Ask for the audiobook of ${entry.result.title}`);
        ask.addEventListener('click', () => openNote(entry, ask), { signal });
        slot.append(ask);
    }

    /**
     * A refusal of POST /api/v1/requests for a card: update every card of the
     * work, say why. A shelf list that changed (410) is reloaded. True when handled.
     */
    function applyRefusal(entry, r) {
        const code = r.data && r.data.code;
        const key = entry.result.key;
        if (code === 'in_library') {
            updateKey(key, { in_library: true, novel_id: r.data.novel_id || entry.result.novel_id });
        } else if (code === 'already_requested') {
            updateKey(key, { requested: { status: r.data.status || 'pending', by_me: Boolean(r.data.by_me) } });
        } else if (code === 'browse_expired' && entry.origin.type === 'shelf') {
            toast(messageOf(r, 'This list has changed. Reload it and try again'), 'warning');
            reloadShelfList(shelfKey(scopeOf(entry.origin.medium, entry.origin.genre), entry.origin.list));
            return true;
        } else {
            return false;
        }
        toast(messageOf(r, code === 'in_library' ? 'Already in the library' : 'Already requested'), 'warning');
        return true;
    }

    /** "Me too": join someone else's request for a result (no note: the owner already has the request). */
    async function joinResult(entry, btn) {
        if (btn.getAttribute('aria-busy') === 'true') return;
        btn.setAttribute('aria-busy', 'true');
        btn.disabled = true;
        try {
            const r = await api('POST', '/api/v1/requests', requestBody(entry.origin, entry.result.key), signal);
            if (r.ok) {
                const status = (r.data.request && r.data.request.status) || (entry.result.requested && entry.result.requested.status) || 'pending';
                updateKey(entry.result.key, { requested: { status, by_me: true } });
                entry.card.querySelector('.req-action')?.focus({ preventScroll: true });
                toast(withComingSoon(r.data.joined
                    ? `You joined the request for “${entry.result.title}”. You’ll hear when it’s ready.`
                    : requestedLine(entry.result.title, owner), r.data.request), 'success');
                refreshAfterChange();
                return;
            }
            if (applyRefusal(entry, r)) return;
            toast(messageOf(r, 'Could not join the request'), 'danger');
        } catch (err) {
            if (!signal.aborted) toast(networkMessage(err, 'Could not join the request'), 'danger');
        } finally {
            if (!signal.aborted && btn.isConnected) {
                btn.disabled = false;
                btn.setAttribute('aria-busy', 'false');
            }
        }
    }

    // ---- Request a result (note dialog) ----------------------------------------
    let noteEntry = null;
    let noteChoices = null; // formatChoices() of the entry, or null (no choice: the result as before)
    const noteMeta = $('reqNoteMeta');
    const noteSynopsis = $('reqNoteSynopsis');
    const noteFormats = $('reqNoteFormats');
    const noteFormatList = $('reqNoteFormatList');

    /** The Book / Audiobook checkboxes, each disabled with why when it cannot be asked for. */
    function renderFormats(choices) {
        noteFormatList.replaceChildren();
        noteFormats.hidden = !choices;
        if (!choices) return;
        choices.forEach((c) => {
            const label = el('label', `req-radio req-format${c.disabled ? ' is-disabled' : ''}`);
            const input = document.createElement('input');
            input.type = 'checkbox';
            input.name = 'format';
            input.value = c.format;
            input.checked = c.checked;
            input.disabled = c.disabled;
            label.append(input, ` ${c.label}`);
            if (c.why) label.append(el('span', 'req-format-why', c.why));
            noteFormatList.append(label);
        });
    }

    function openNote(entry, opener) {
        noteEntry = entry;
        const { result } = entry;
        noteChoices = formatChoices(result, audiobookRequests);
        renderFormats(noteChoices);
        $('reqNoteSubject').textContent = `${result.title}${result.author ? ` — ${result.author}` : ''}`;
        // A search card shows its synopsis and sources itself; a shelf card
        // has no room for them, so the dialog does.
        const shelf = entry.origin.type === 'shelf';
        const meta = shelf ? [shelfMetaLine(result), sourceLine(result.sources)].filter(Boolean).join(' · ') : '';
        noteMeta.textContent = meta;
        noteMeta.hidden = meta === '';
        const synopsis = shelf ? String(result.description || '').trim() : '';
        noteSynopsis.textContent = synopsis;
        noteSynopsis.hidden = synopsis === '';
        noteSynopsis.scrollTop = 0;
        noteSynopsis.removeAttribute('tabindex');
        if (synopsis) {
            // A long synopsis scrolls: make it reachable from the keyboard then.
            noteDlg.node.addEventListener('shown.bs.modal', () => {
                if (noteSynopsis.scrollHeight > noteSynopsis.clientHeight + 1) noteSynopsis.tabIndex = 0;
            }, { once: true, signal });
        }
        $('reqNoteText').value = '';
        noteCount();
        noteDlg.open('#reqNoteText');
        noteDlg.setOpener(opener);
    }

    noteDlg.form.addEventListener('submit', async (e) => {
        e.preventDefault();
        const entry = noteEntry;
        if (!entry) return;
        if (noteChoices) {
            submitFormats(entry);
            return;
        }
        noteDlg.busy(true);
        noteDlg.error('');
        const note = $('reqNoteText').value.trim();
        try {
            const r = await api('POST', '/api/v1/requests', requestBody(entry.origin, entry.result.key, note), signal);
            if (r.ok) {
                updateKey(entry.result.key, { requested: { status: (r.data.request && r.data.request.status) || 'pending', by_me: true } });
                noteDlg.setOpener(entry.card.querySelector('.req-action'));
                noteDlg.close();
                toast(r.data.joined
                    ? `Someone had just asked for “${entry.result.title}”: you joined their request.`
                    : requestedLine(entry.result.title, owner), 'success');
                refreshAfterChange();
                return;
            }
            if (applyRefusal(entry, r)) {
                // A reloaded shelf list replaces the card: focus lands on the
                // list's first card when it is back (reloadShelfList).
                noteDlg.setOpener(entry.card.isConnected ? entry.card.querySelector('.req-action') : null);
                noteDlg.close();
                return;
            }
            noteDlg.failed(r, 'The request was not made');
        } catch (err) {
            if (!signal.aborted) noteDlg.error(networkMessage(err, 'The request was not made'));
        } finally {
            if (!signal.aborted) noteDlg.busy(false);
        }
    }, { signal });

    /**
     * A book with the Book / Audiobook choice: one POST per checked format
     * (the book first), the card's flags updated from each answer, then ONE
     * message for both. The dialog stays open (with the message) only when
     * nothing was made and nothing was learnt.
     */
    async function submitFormats(entry) {
        const checked = [...noteFormatList.querySelectorAll('input[name="format"]:checked')].map((i) => i.value);
        const formats = chosenFormats(noteChoices, checked);
        if (!formats.length) {
            noteDlg.error('Choose the book, the audiobook, or both.', null, $('reqNoteFormats'));
            noteFormatList.querySelector('input:not(:disabled)')?.focus();
            return;
        }
        noteDlg.busy(true);
        noteDlg.error('');
        const note = $('reqNoteText').value.trim();
        const { result } = entry;
        const outcomes = [];
        let learnt = false;
        try {
            for (const format of formats) {
                const r = await api('POST', '/api/v1/requests', requestBody(entry.origin, result.key, note, format), signal);
                const audio = format === 'audiobook';
                const code = r.data && r.data.code;
                if (r.ok) {
                    const requested = { status: (r.data.request && r.data.request.status) || 'pending', by_me: true };
                    updateKey(result.key, audio ? { audiobook: { ...(result.audiobook || {}), requested } } : { requested });
                    outcomes.push({ format, ok: true, joined: Boolean(r.data.joined), request: r.data.request || null });
                    continue;
                }
                if (code === 'in_library' || code === 'already_requested') {
                    learnt = true;
                    const patch = code === 'in_library'
                        ? (audio ? { in_library: true, audiobook_id: r.data.audiobook_id || null } : null)
                        : { requested: { status: r.data.status || 'pending', by_me: Boolean(r.data.by_me) } };
                    if (audio) updateKey(result.key, { audiobook: { ...(result.audiobook || {}), ...patch } });
                    else updateKey(result.key, code === 'in_library' ? { in_library: true, novel_id: r.data.novel_id || result.novel_id } : patch);
                } else if (code === 'browse_expired' && entry.origin.type === 'shelf') {
                    noteDlg.setOpener(null);
                    noteDlg.close();
                    applyRefusal(entry, r);
                    return;
                }
                outcomes.push({ format, ok: false, message: messageOf(r, 'It was not requested') });
            }
        } catch (err) {
            if (signal.aborted) return;
            outcomes.push({ format: formats[outcomes.length] || 'ebook', ok: false, message: networkMessage(err, 'The request was not made') });
        } finally {
            if (!signal.aborted) noteDlg.busy(false);
        }
        const made = outcomes.some((o) => o.ok);
        const message = formatOutcome(result.title, outcomes);
        if (!made && !learnt) {
            noteDlg.error(message.text);
            return;
        }
        noteDlg.setOpener(entry.card.isConnected ? entry.card.querySelector('.req-action') : null);
        noteDlg.close();
        toast(message.text, message.tone);
        if (made) refreshAfterChange();
    }

    // ---- Request by title (free text) ------------------------------------------
    function openFree({ title = '', medium: m = medium } = {}) {
        $('reqFreeName').value = title;
        $('reqFreeLink').value = '';
        $('reqFreeNote').value = '';
        freeCount();
        freeDlg.form.querySelectorAll('input[name="medium"]').forEach((r) => { r.checked = r.value === m; });
        freeDlg.open(title ? '#reqFreeLink' : '#reqFreeName');
    }

    root.querySelectorAll('[data-req-freetext]').forEach((b) => b.addEventListener('click', () => {
        openFree({ title: queryEl.value.trim(), medium });
    }, { signal }));

    freeDlg.form.addEventListener('submit', async (e) => {
        e.preventDefault();
        const title = $('reqFreeName').value.trim();
        const link = $('reqFreeLink').value.trim();
        const note = $('reqFreeNote').value.trim();
        const m = freeDlg.form.querySelector('input[name="medium"]:checked')?.value || 'book';
        if (title === '') {
            freeDlg.error('Give the title of the series.', null, $('reqFreeName'));
            $('reqFreeName').focus();
            return;
        }
        freeDlg.busy(true);
        freeDlg.error('');
        try {
            const body = { title, medium: m, ...(link ? { link } : {}), ...(note ? { note } : {}) };
            const r = await api('POST', '/api/v1/requests', body, signal);
            if (r.ok) {
                freeDlg.close();
                toast(withComingSoon(r.data.joined
                    ? `Someone already asked for “${title}”: you joined their request.`
                    : requestedLine(title, owner), r.data.request), 'success');
                refreshAfterChange();
                return;
            }
            const link2 = r.data && r.data.code === 'in_library'
                ? (r.data.audiobook_id ? { label: 'Listen', href: `/audiobooks/${r.data.audiobook_id}` }
                    : (r.data.novel_id ? { label: 'Open it', href: `/novels/${r.data.novel_id}` } : null))
                : null;
            freeDlg.failed(r, 'The request was not made', link2);
        } catch (err) {
            if (!signal.aborted) freeDlg.error(networkMessage(err, 'The request was not made'));
        } finally {
            if (!signal.aborted) freeDlg.busy(false);
        }
    }, { signal });

    // ============================================================================
    // A2. Discover (the shelf), for the picker's medium
    // ============================================================================
    const shelfSec = $('reqDiscover');
    const shelfTabs = $('reqDiscoverTabs');
    const shelfStatus = $('reqDiscoverStatus');
    const shelfError = $('reqDiscoverError');
    const shelfErrorText = shelfError.querySelector('.req-discover-error-text');
    const shelfRetry = $('reqDiscoverRetry');
    const rail = $('reqRail');
    const railNav = $('reqRailNav');
    const railPrev = $('reqRailPrev');
    const railNext = $('reqRailNext');
    const shelfNoun = $('reqDiscoverNoun');
    const shelfLead = $('reqDiscoverLead');
    const shelfWhat = $('reqDiscoverWhat');
    const bookShelves = $('reqBookShelves');
    const bookShelfBtns = $('reqBookShelf');
    const genreChips = $('reqGenreChips');

    /** Cover silhouettes shown while a list loads (about a phone screen and a half). */
    const SKELETONS = 8;

    // What the shelf shows is a scope: the medium, or for books with a shelf
    // or genre chosen `book~fiction:fantasy` (scopeOf). A list is known by
    // `scope|list` (shelfKey): each scope has its own lists, and a list id
    // like 'popular' is offered by several.
    const scopeOf = (m, genre) => (genre ? `${m}~${genre}` : m);
    const shelfKey = (scope, list) => `${scope}|${list}`;
    const keyScope = (key) => String(key).split('|')[0];
    const keyMedium = (key) => keyScope(key).split('~')[0];
    const keyGenre = (key) => keyScope(key).split('~').slice(1).join('~');
    const keyList = (key) => String(key).split('|').slice(1).join('|');

    // Books: the shelf, genre and chart the reader chose (from the page's URL
    // at first), and the taxonomy once an answer carries it.
    let bookState = readShelfState(window.location.search);
    let taxonomy = null;
    const bookScope = () => scopeOf('book', genreParam(bookState));
    const scopeFor = (m) => (m === 'book' ? bookScope() : m);

    let shelfMedium = medium; // the medium the shelf shows
    let shelfScope = scopeFor(medium); // and the scope
    let shelfLists = [];      // [{id, name}] of shelfScope, from its first answer
    let shelfList = null;     // the list on screen (a shelfKey)
    let shelfRetryFn = null;  // what Retry does: the load that failed
    let shelfRetryTimer = null;
    // Per scope: {lists, list} once its first answer came ({lists: []}: nothing to show).
    const shelfMedia = new Map();
    // Per list (shelfKey): {items: [li], entries: [entry], keys: Set, page, hasMore, loading: Promise|null}.
    // Kept for the visit, so switching back to a list (or a medium) is
    // instant and its cards keep their state (they stay in the registry
    // while off screen).
    const shelf = new Map();

    const reducedMotion = () => window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;

    function shelfLoading(on, started = Date.now()) {
        clearInterval(shelfLoading.ticker);
        rail.setAttribute('aria-busy', on ? 'true' : 'false');
        if (!on) { shelfStatus.textContent = ''; return; }
        const paint = () => {
            shelfStatus.innerHTML = '<span class="spinner-border spinner-border-sm" aria-hidden="true"></span>';
            shelfStatus.append(el('span', null, browseLoadingLine(Date.now() - started)));
        };
        paint();
        // The line only changes once (after BROWSE_SLOW_AFTER_MS): a slow
        // tick is enough, and repainting the same text is not re-announced.
        let last = browseLoadingLine(0);
        shelfLoading.ticker = setInterval(() => {
            const line = browseLoadingLine(Date.now() - started);
            if (line !== last) { last = line; paint(); }
        }, 500);
    }
    signal.addEventListener('abort', () => { clearInterval(shelfLoading.ticker); clearTimeout(shelfRetryTimer); }, { once: true });

    function showSkeletons() {
        const items = [];
        for (let i = 0; i < SKELETONS; i++) {
            const li = el('li', 'req-shelf-card disc-skeleton');
            li.setAttribute('aria-hidden', 'true');
            li.append(el('div', 'skeleton-cover'), el('div', 'skeleton-line'), el('div', 'skeleton-line short'));
            items.push(li);
        }
        rail.replaceChildren(...items);
        rail.scrollLeft = 0;
        syncArrows();
    }

    /** A failed load: the API's message and a Retry that runs the same load again (after Retry-After). */
    function shelfFail(r, err, retry) {
        shelfLoading(false);
        shelfErrorText.textContent = r ? messageOf(r, 'The list could not be loaded') : networkMessage(err, 'The list could not be loaded');
        shelfRetryFn = retry;
        clearTimeout(shelfRetryTimer);
        shelfRetry.disabled = false;
        if (r && (r.status === 429 || r.status === 503)) {
            shelfRetry.disabled = true;
            shelfRetryTimer = setTimeout(() => { shelfRetry.disabled = false; }, retryAfterSeconds(r.headers.get('Retry-After')) * 1000);
        }
        shelfError.hidden = false;
        shelfSec.hidden = false;
    }

    function clearShelfError() {
        shelfError.hidden = true;
        shelfRetryFn = null;
        clearTimeout(shelfRetryTimer);
    }

    shelfRetry.addEventListener('click', () => { const fn = shelfRetryFn; clearShelfError(); fn?.(); }, { signal });

    /** The feature is off or there is nothing to show: the section goes away. */
    function hideShelf() {
        shelfLoading(false);
        shelfSec.hidden = true;
    }

    /** One GET of the browse endpoint for a scope: {state, r}. Throws on network errors / abort. */
    async function fetchBrowse(scope, list, page) {
        const r = await api('GET', browseUrl({ medium: keyMedium(scope), genre: keyGenre(scope) || null, list, page }), undefined, signal);
        noteAudiobooks(r.data);
        if (r.data && r.data.genres && Array.isArray(r.data.genres.shelves) && !taxonomy) {
            taxonomy = r.data.genres;
            renderBookControls();
        }
        return { state: browseState(r.status, r.data), r };
    }

    // ---- Books: the shelf switch and the genre chips ------------------------------
    // Built once the taxonomy is known; shown for books only. Choosing keeps
    // the chart the reader picked when the new shelf offers it, else opens
    // the new shelf's first chart (the server's order: Trending now with
    // Hardcover, Most read without, Popular this week for All books).
    let chipsFor = null; // the shelf the chips were built for

    function pressable(label, on, onClick) {
        const btn = el('button', 'btn btn-secondary', label);
        btn.type = 'button';
        btn.classList.toggle('active', on);
        btn.setAttribute('aria-pressed', on ? 'true' : 'false');
        btn.addEventListener('click', onClick, { signal });
        return btn;
    }

    function renderBookControls() {
        const shelves = taxonomy && Array.isArray(taxonomy.shelves) ? taxonomy.shelves : [];
        const on = shelfMedium === 'book' && shelves.length > 0;
        bookShelves.hidden = !on;
        if (!on) return;
        if (!bookShelfBtns.childElementCount) {
            bookShelfBtns.append(
                pressable('All books', false, () => chooseBook('', '')),
                ...shelves.filter((s) => BOOK_SHELVES.includes(s.id)).map((s) => {
                    const btn = pressable(s.name, false, () => chooseBook(s.id, ''));
                    btn.dataset.shelf = s.id;
                    return btn;
                }),
            );
            bookShelfBtns.firstElementChild.dataset.shelf = '';
        }
        bookShelfBtns.querySelectorAll('[data-shelf]').forEach((b) => {
            const pressed = b.dataset.shelf === bookState.shelf;
            b.classList.toggle('active', pressed);
            b.setAttribute('aria-pressed', pressed ? 'true' : 'false');
        });
        const shelf = shelves.find((s) => s.id === bookState.shelf);
        genreChips.hidden = !shelf;
        if (!shelf) { genreChips.replaceChildren(); chipsFor = null; return; }
        // Rebuilt only when the shelf changes, so a chip keeps the focus.
        if (chipsFor !== shelf.id) {
            chipsFor = shelf.id;
            const chip = (id, name) => {
                const btn = pressable(name, false, () => chooseBook(shelf.id, id));
                btn.dataset.genre = id;
                return btn;
            };
            genreChips.replaceChildren(
                chip('', shelf.all_name),
                ...(shelf.genres || []).map((g) => chip(String(g.id).split(':').slice(1).join(':'), g.name)),
            );
        }
        genreChips.querySelectorAll('[data-genre]').forEach((b) => {
            const pressed = b.dataset.genre === bookState.genre;
            b.classList.toggle('active', pressed);
            b.setAttribute('aria-pressed', pressed ? 'true' : 'false');
        });
    }

    /** The reader picked a shelf or a genre: show it, on the chart they chose when it is offered there. */
    function chooseBook(shelf, genre) {
        if (shelf === bookState.shelf && genre === bookState.genre) return;
        // The chart on screen, unless it is just where the shelf opened (its first).
        const chart = shelfList ? chartToKeep(keyList(shelfList), shelfLists) : bookState.chart;
        bookState = { shelf, genre, chart };
        renderBookControls();
        openScope(bookScope(), chart || null);
    }

    /** Keep the book shelf state in the page's URL (a reload or the back button returns to it). */
    function rememberShelf() {
        if (shelfMedium !== 'book' || !shelfList) return;
        bookState = { ...bookState, chart: keyList(shelfList) };
        // The shown shelf's first chart is left out of the address: a reload opens on it anyway.
        const first = shelfLists.find((l) => l && l.id);
        const url = `${window.location.pathname}${shelfStateQuery(window.location.search, bookState, first ? first.id : '')}${window.location.hash}`;
        if (url !== `${window.location.pathname}${window.location.search}${window.location.hash}`) {
            window.history.replaceState(window.history.state, '', url);
        }
    }

    function buildTabs() {
        shelfTabs.innerHTML = '';
        shelfTabs.hidden = shelfLists.length < 2;
        if (shelfLists.length < 2) return;
        for (const l of shelfLists) {
            const btn = el('button', 'btn btn-secondary', l.name || l.id);
            btn.type = 'button';
            btn.dataset.list = l.id;
            const key = shelfKey(shelfScope, l.id);
            btn.addEventListener('click', () => showList(key), { signal });
            shelfTabs.append(btn);
        }
        syncTabs();
    }

    function syncTabs() {
        const current = keyList(shelfList);
        shelfTabs.querySelectorAll('[data-list]').forEach((b) => {
            const on = b.dataset.list === current;
            b.classList.toggle('active', on);
            b.setAttribute('aria-pressed', on ? 'true' : 'false');
        });
        const noun = mediumNoun(shelfMedium);
        const name = (shelfLists.find((l) => l.id === current) || {}).name;
        // A book shelf or genre: the heading says which, and which chart.
        const what = keyMedium(shelfScope) === 'book' && keyGenre(shelfScope) ? shelfHeading(bookState, taxonomy, name || '') : '';
        shelfWhat.textContent = what;
        shelfWhat.hidden = what === '';
        shelfLead.hidden = what !== '';
        rail.setAttribute('aria-label', what ? `${what} ${noun}` : (name ? `${name} ${noun}` : `${noun.charAt(0).toUpperCase()}${noun.slice(1)} to request`));
    }

    /**
     * The picker moved: show that medium's shelf — from memory when it was
     * loaded this visit (its last list), else its first answer.
     */
    function switchShelf(m) {
        if (m === shelfMedium) return;
        shelfMedium = m;
        renderBookControls();
        openScope(scopeFor(m), m === 'book' ? bookState.chart || null : null);
    }

    /**
     * Show a scope's shelf: from memory when it was loaded this visit (on
     * `preferred` when it offers it, else its last list), a book genre
     * straight from the taxonomy's charts, else its first answer.
     */
    function openScope(scope, preferred) {
        shelfScope = scope;
        shelfNoun.textContent = mediumNoun(keyMedium(scope));
        clearShelfError();
        let known = shelfMedia.get(scope);
        if (!known && keyGenre(scope) && taxonomy && Array.isArray(taxonomy.lists) && taxonomy.lists.length) {
            known = { lists: taxonomy.lists, list: null };
            shelfMedia.set(scope, known);
        }
        if (!known) { startShelf(preferred); return; }
        if (!known.lists.length) { hideShelf(); return; }
        known.list = fallbackChart(preferred || known.list, known.lists);
        shelfLists = known.lists;
        shelfList = null;
        buildTabs();
        shelfSec.hidden = false;
        showList(shelfKey(scope, known.list));
    }

    /**
     * Start the shelf of the current scope: the server picks its first list,
     * or `wanted` when the scope offers it (a list it doesn't is a 422: asked
     * again without one).
     */
    async function startShelf(wanted = null) {
        const scope = shelfScope;
        const m = keyMedium(scope);
        clearShelfError();
        shelfNoun.textContent = mediumNoun(m);
        shelfList = null;
        shelfLists = [];
        shelfTabs.hidden = true;
        // Skeletons straight away, unless the library has no source of the
        // medium: then the answer is all but sure to be "nothing to show",
        // and the section would flash in and out on every visit.
        if (sourceCounts[m] !== 0) {
            shelfSec.hidden = false;
            showSkeletons();
            shelfLoading(true);
        } else {
            shelfSec.hidden = true;
        }
        const retry = () => startShelf(wanted);
        try {
            let { state, r } = await fetchBrowse(scope, wanted, null);
            if (wanted && r.status === 422 && !signal.aborted) ({ state, r } = await fetchBrowse(scope, null, null));
            if (signal.aborted) return;
            // The server ignores a genre it doesn't know (an old link): the
            // answer is filed under what it showed.
            let shown = scope;
            if (state === 'ready') {
                shown = m === 'book' ? scopeOf(m, r.data.genre || '') : scope;
                const lists = r.data.lists.filter((l) => l && l.id);
                const first = r.data.list || lists[0].id;
                shelfMedia.set(shown, { lists, list: first });
                addPage(cacheFor(shelfKey(shown, first)), r.data, shelfKey(shown, first));
            } else if (state === 'hide') {
                shelfMedia.set(scope, { lists: [], list: null });
            }
            // The reader picked another medium or shelf meanwhile: kept, not drawn.
            if (scope !== shelfScope) return;
            if (state === 'hide') { hideShelf(); return; }
            if (state === 'error') { rail.replaceChildren(); syncArrows(); shelfFail(r, null, retry); return; }
            if (shown !== scope) {
                // A genre the taxonomy doesn't know: its shelf when that is
                // one (All fiction…), else All books, which this answer is.
                const valid = validShelfState(bookState, taxonomy);
                if (valid.shelf && scopeOf('book', genreParam(valid)) !== shown) {
                    bookState = valid;
                    renderBookControls();
                    openScope(bookScope(), valid.chart || null);
                    return;
                }
                shelfScope = shown;
                bookState = { shelf: '', genre: '', chart: bookState.chart };
                renderBookControls();
            }
            const known = shelfMedia.get(shown);
            shelfLists = known.lists;
            shelfList = shelfKey(shown, known.list);
            buildTabs();
            shelfSec.hidden = false;
            shelfLoading(false);
            renderList(shelfList);
            rememberShelf();
        } catch (err) {
            if (signal.aborted || scope !== shelfScope) return;
            rail.replaceChildren();
            syncArrows();
            shelfFail(null, err, retry);
        }
    }

    function cacheFor(list) {
        if (!shelf.has(list)) shelf.set(list, { items: [], entries: [], keys: new Set(), page: 0, hasMore: false, loading: null, more: false });
        return shelf.get(list);
    }

    /** Add an answer's page to a list: new cards only (a title can move between pages). Returns the new cards. */
    function addPage(cache, data, list) {
        const page = Number(data.page) || cache.page + 1;
        const fresh = newResults(Array.isArray(data.results) ? data.results : [], cache.keys);
        const added = [];
        for (const result of fresh) {
            cache.keys.add(result.key);
            const entry = shelfCard(result, { type: 'shelf', list: keyList(list), medium: keyMedium(list), genre: keyGenre(list), page });
            cache.entries.push(entry);
            cache.items.push(entry.card);
            added.push(entry);
        }
        cache.page = Math.max(cache.page, page);
        cache.hasMore = Boolean(data.has_more);
        return added;
    }

    function shelfCard(result, origin) {
        const card = shelfTpl.content.firstElementChild.cloneNode(true);
        fillCover(card.querySelector('.cover'), { title: result.title, author: result.author, coverUrl: result.cover_url });
        const title = card.querySelector('.req-card-title');
        title.textContent = result.title;
        title.title = result.title;
        card.querySelector('.disc-author').textContent = result.author || 'Unknown author';
        card.querySelector('.req-shelf-meta').textContent = shelfMetaLine(result);
        // The cover is a second way to the action for Request / Open, not a
        // second tab stop: a click on it clicks the action.
        card.querySelector('.req-shelf-cover').addEventListener('click', () => {
            if (card.dataset.action === 'request' || card.dataset.action === 'open') card.querySelector('.req-action')?.click();
        }, { signal });
        const entry = { card, result, origin };
        register(entry);
        return entry;
    }

    /** The "More" tile at the end of the rail: a real button. */
    function moreTile(list) {
        const li = el('li', 'req-shelf-card req-shelf-more');
        const btn = el('button', 'req-more-tile', 'More');
        btn.type = 'button';
        btn.setAttribute('aria-label', `Show more ${mediumNoun(keyMedium(list))}`);
        btn.addEventListener('click', () => loadMore(list, btn), { signal });
        li.append(btn);
        return li;
    }

    function renderList(list) {
        const cache = shelf.get(list);
        if (!cache || list !== shelfList) return;
        const items = [...cache.items];
        if (cache.hasMore) items.push(moreTile(list));
        rail.replaceChildren(...items);
        rail.scrollLeft = 0;
        if (!cache.items.length && !cache.hasMore) shelfStatus.textContent = 'Nothing in this list right now.';
        syncArrows();
    }

    /** A list's page 1, from memory when it was loaded this visit. */
    async function showList(list) {
        const cache = shelf.get(list);
        // Already on screen, or on its way.
        if (list === shelfList && cache && (cache.loading || (cache.page > 0 && shelfError.hidden))) return;
        shelfList = list;
        const known = shelfMedia.get(keyScope(list));
        if (known) known.list = keyList(list);
        syncTabs();
        rememberShelf();
        clearShelfError();
        if (cache && cache.page > 0 && !cache.loading) {
            shelfLoading(false);
            renderList(list);
            return;
        }
        showSkeletons();
        shelfLoading(true);
        await loadFirst(list);
    }

    /**
     * Load a list's page 1 into memory, then draw it if the reader is still
     * on that list (an answer for a list they left is kept, not drawn).
     * One load per list at a time: switching back waits for the same one.
     */
    async function loadFirst(list) {
        const cache = cacheFor(list);
        if (!cache.loading) {
            cache.loading = (async () => {
                try {
                    const { state, r } = await fetchBrowse(keyScope(list), keyList(list), 1);
                    if (state === 'ready') addPage(cache, r.data, list);
                    return { state, r };
                } catch (err) {
                    return { state: 'network', err };
                } finally {
                    cache.loading = null;
                }
            })();
        }
        const { state, r, err } = await cache.loading;
        if (signal.aborted || list !== shelfList) return;
        if (state === 'hide') { hideShelf(); return; }
        if (state === 'ready') { shelfLoading(false); renderList(list); return; }
        rail.replaceChildren();
        syncArrows();
        shelfFail(r || null, err, () => showList(list));
    }

    async function loadMore(list, btn) {
        const cache = shelf.get(list);
        if (!cache || cache.more || btn.getAttribute('aria-busy') === 'true') return;
        cache.more = true;
        btn.setAttribute('aria-busy', 'true');
        btn.disabled = true;
        btn.textContent = 'Loading…';
        clearShelfError();
        const restore = () => {
            if (!btn.isConnected) return;
            btn.disabled = false;
            btn.setAttribute('aria-busy', 'false');
            btn.textContent = 'More';
        };
        try {
            const { state, r } = await fetchBrowse(keyScope(list), keyList(list), cache.page + 1);
            if (signal.aborted) return;
            if (state === 'hide') { hideShelf(); return; }
            if (state === 'error') { restore(); shelfFail(r, null, () => btn.isConnected && loadMore(list, btn)); return; }
            const added = addPage(cache, r.data, list);
            if (list !== shelfList) return;
            // The reader left the list and came back meanwhile: the rail was
            // redrawn from memory without this tile; draw it again.
            if (!btn.isConnected) { renderList(list); return; }
            const tile = btn.closest('li');
            tile.before(...added.map((e) => e.card));
            if (cache.hasMore) {
                restore();
            } else {
                tile.remove();
            }
            syncArrows();
            // Keyboard and screen-reader users carry on from the first new card;
            // with nothing new, from the tile (or the last card when it went).
            const target = added[0]?.card.querySelector('.req-action')
                || (btn.isConnected ? btn : rail.querySelector('li:last-child .req-action'));
            target?.focus();
        } catch (err) {
            if (signal.aborted) return;
            restore();
            shelfFail(null, err, () => btn.isConnected && loadMore(list, btn));
        } finally {
            cache.more = false;
        }
    }

    /**
     * A list changed under the reader (410 browse_expired): forget what was
     * loaded and load page 1 again; on screen, focus its first card after.
     */
    async function reloadShelfList(list) {
        const cache = shelf.get(list);
        if (cache) {
            const gone = new Set(cache.entries);
            unregister((e) => gone.has(e));
            shelf.delete(list);
        }
        if (list !== shelfList) return;
        clearShelfError();
        showSkeletons();
        shelfLoading(true);
        await loadFirst(list);
        if (list === shelfList && !signal.aborted) rail.querySelector('.req-action')?.focus({ preventScroll: true });
    }

    // ---- The rail's arrows (mouse / trackpad; CSS hides them elsewhere) ----------
    function syncArrows() {
        const overflow = rail.scrollWidth > rail.clientWidth + 1;
        railNav.hidden = !overflow;
        railPrev.disabled = rail.scrollLeft <= 1;
        railNext.disabled = rail.scrollLeft + rail.clientWidth >= rail.scrollWidth - 1;
    }

    const scrollRail = (dir) => rail.scrollBy({ left: dir * rail.clientWidth * 0.9, behavior: reducedMotion() ? 'auto' : 'smooth' });
    railPrev.addEventListener('click', () => scrollRail(-1), { signal });
    railNext.addEventListener('click', () => scrollRail(1), { signal });

    let arrowFrame = 0;
    rail.addEventListener('scroll', () => {
        cancelAnimationFrame(arrowFrame);
        arrowFrame = requestAnimationFrame(syncArrows);
    }, { passive: true, signal });
    signal.addEventListener('abort', () => cancelAnimationFrame(arrowFrame), { once: true });

    // The Find tab shown (the rail had no width while hidden): measure again.
    // The ResizeObserver below sees it too; this covers browsers without one.
    rail.closest('[role="tabpanel"]')?.addEventListener('req:shown', () => syncArrows(), { signal });

    if (typeof ResizeObserver === 'function') {
        const ro = new ResizeObserver(() => syncArrows());
        ro.observe(rail);
        signal.addEventListener('abort', () => ro.disconnect(), { once: true });
    } else {
        window.addEventListener('resize', syncArrows, { signal });
    }

    // Tabbing along the rail brings each card fully into view (the browser
    // alone may leave it half under the edge with snapping).
    rail.addEventListener('focusin', (e) => {
        const li = e.target.closest('li');
        if (li) li.scrollIntoView({ block: 'nearest', inline: 'nearest', behavior: reducedMotion() ? 'auto' : 'smooth' });
    }, { signal });

    /**
     * A request of the reader's was cancelled or left (the Requests page's
     * My requests): every card of the same work (search results and the
     * shelf) is requestable again, or "Me too" when others still want it.
     */
    function requestLeft(req) {
        const sameTitle = (entry) => String(entry.result.title).toLowerCase() === String(req.title).toLowerCase();
        for (const set of cards.values()) {
            for (const entry of set) {
                if (entry.result.requested && entry.result.requested.by_me
                    && entry.result.medium === req.medium && sameTitle(entry)) {
                    entry.result.requested = requestedAfterLeaving(req);
                    renderAction(entry);
                }
                // An audiobook request is the audiobook of a book card.
                const audio = entry.result.audiobook;
                if (req.medium === 'audiobook' && entry.result.medium === 'book' && audio && audio.requested && audio.requested.by_me && sameTitle(entry)) {
                    entry.result.audiobook = { ...audio, requested: requestedAfterLeaving(req) };
                    renderAction(entry);
                }
            }
        }
    }

    // ---- Start ---------------------------------------------------------------------
    syncSearchButton();
    syncMediumButtons();
    // Opened with ?q= (the series page's Request): that search, run at once.
    const askedQuery = initialQuery(pageQuery.get('q'), searchBox(medium).maxLength);
    if (askedQuery !== '') {
        queryEl.value = askedQuery;
        runSearch();
    }
    // Books open on the chart the page's URL names, when the shelf offers it.
    startShelf(shelfMedium === 'book' ? bookState.chart || null : null);

    return { noteAudiobooks, requestLeft };
}

/**
 * Discover's Books and Comics kinds: the Find panel alone, its medium fixed
 * by the page ([data-request-find][data-fixed-medium]). Bound per Turbo visit.
 */
export function initDiscoverFind() {
    const root = document.querySelector('[data-request-find]');
    if (!root || root.dataset.bound === '1') return;
    root.dataset.bound = '1';
    const ac = new AbortController();
    teardownOnLeave(root, ac);
    let sourceCounts = {};
    try { sourceCounts = JSON.parse(root.dataset.sourceCounts || '{}') || {}; } catch (_) { sourceCounts = {}; }
    // Discover is the owner's page.
    initFind({ root, signal: ac.signal, fixedMedium: root.dataset.fixedMedium || null, sourceCounts, owner: true });
}
