/**
 * Discover's Audiobooks kind (resources/views/novels/_discover_audiobooks.blade.php):
 * the DOM glue; the decisions are in ./discover-audiobooks-logic.js.
 *
 *   list / search  GET data-endpoint?list=&category=&page= | ?q=&page=
 *                  → {items, has_more, categories, left_out} or 502 {message}
 *                  (the inline error with Retry)
 *   Get audiobook  POST data-store {asin} → 201 / 200 {request, message};
 *                  409 in_library | already_requested mark the card; any
 *                  other refusal is shown as its message
 *
 * The cards are the request cards (./requests-dom.js fillCover(),
 * clampSynopsis()). Bound per Turbo visit; every listener and fetch is
 * dropped when the page is left.
 */
import { api, messageOf, networkMessage, el, toast, fillCover, clampSynopsis, teardownOnLeave } from './requests-dom';
import { listUrl, metaLine, seriesLine, todayYmd, cardAction, afterGet, freshItems, statusLine, MIN_QUERY } from './discover-audiobooks-logic';

export function initDiscoverAudiobooks() {
    const root = document.querySelector('[data-discover-audiobooks]');
    if (!root || root.dataset.bound === '1') return;
    root.dataset.bound = '1';
    const ac = new AbortController();
    const { signal } = ac;
    teardownOnLeave(root, ac);

    const $ = (id) => document.getElementById(id);
    const endpoint = root.dataset.endpoint;
    const storeUrl = root.dataset.store;
    const listBtns = [...root.querySelectorAll('#abLists [data-list]')];
    const genreEl = $('abGenre');
    const queryEl = $('abQuery');
    const statusEl = $('abStatus');
    const errorEl = $('abError');
    const errorText = errorEl.querySelector('.ab-error-text');
    const retryBtn = $('abRetry');
    const resultsEl = $('abResults');
    const moreWrap = $('abMoreWrap');
    const moreBtn = $('abMore');
    const tpl = $('abCardTpl');
    const today = todayYmd();

    // What is listed: {list, category, q}, and its paging. Replaced by every
    // new list, so an answer for a list the owner left is dropped.
    let view = { list: listBtns[0]?.dataset.list || 'bestsellers', category: '', q: '' };
    let paging = { page: 0, hasMore: false, seen: new Set(), shown: 0, left: 0, busy: false };
    let retry = null;
    let genresFilled = false;

    const listName = () => listBtns.find((b) => b.dataset.list === view.list)?.textContent.trim() || '';
    const genreName = () => (view.category ? genreEl.selectedOptions[0]?.textContent.trim() : '') || '';

    function syncListButtons() {
        listBtns.forEach((b) => {
            const on = !view.q && b.dataset.list === view.list;
            b.classList.toggle('active', on);
            b.setAttribute('aria-pressed', on ? 'true' : 'false');
        });
        // The genre narrows a list, not a search.
        genreEl.disabled = Boolean(view.q);
        resultsEl.setAttribute('aria-label', view.q ? `Audiobooks for ${view.q}` : `${listName()}${genreName() ? ` in ${genreName()}` : ''}`);
    }

    function fillGenres(categories) {
        if (genresFilled || !Array.isArray(categories) || !categories.length) return;
        genresFilled = true;
        for (const c of categories) {
            const option = document.createElement('option');
            option.value = String(c.id);
            option.textContent = c.name;
            genreEl.append(option);
        }
        genreEl.hidden = false;
    }

    function showError(message, again) {
        errorText.textContent = message;
        retry = again;
        errorEl.hidden = false;
    }
    function clearError() {
        errorEl.hidden = true;
        retry = null;
    }
    retryBtn.addEventListener('click', () => { const fn = retry; clearError(); fn?.(); }, { signal });

    function showSkeletons() {
        const items = [];
        for (let i = 0; i < 12; i++) {
            const li = el('li', 'disc-skeleton');
            li.setAttribute('aria-hidden', 'true');
            li.append(el('div', 'skeleton-cover'), el('div', 'skeleton-line'), el('div', 'skeleton-line short'));
            items.push(li);
        }
        resultsEl.replaceChildren(...items);
    }

    function setLoading(on) {
        resultsEl.setAttribute('aria-busy', on ? 'true' : 'false');
        if (on) {
            statusEl.innerHTML = '<span class="spinner-border spinner-border-sm" aria-hidden="true"></span>';
            statusEl.append(el('span', null, 'Loading…'));
        }
    }

    function syncMore() {
        moreWrap.hidden = !paging.hasMore;
        if (!paging.busy) {
            moreBtn.disabled = false;
            moreBtn.textContent = 'More';
            moreBtn.setAttribute('aria-busy', 'false');
        }
    }

    function sayCount() {
        statusEl.textContent = statusLine({ count: paging.shown, q: view.q, listName: listName(), genreName: genreName(), left: paging.left });
    }

    /** Page `page` of the current view: {ok, data} or {ok: false, message}. */
    async function fetchPage(page) {
        try {
            const r = await api('GET', listUrl(endpoint, { ...view, page }), undefined, signal);
            if (r.ok && r.data && r.data.success) return { ok: true, data: r.data };
            return { ok: false, message: messageOf(r, 'The audiobooks could not be loaded') };
        } catch (err) {
            if (signal.aborted) return null;
            return { ok: false, message: networkMessage(err, 'The audiobooks could not be loaded') };
        }
    }

    /** A new list, genre or search: from page 1. */
    async function load() {
        const ctx = { page: 0, hasMore: false, seen: new Set(), shown: 0, left: 0, busy: false };
        paging = ctx;
        clearError();
        syncListButtons();
        moreWrap.hidden = true;
        showSkeletons();
        setLoading(true);
        const answer = await fetchPage(1);
        if (!answer || ctx !== paging) return;
        setLoading(false);
        if (!answer.ok) {
            resultsEl.replaceChildren();
            statusEl.textContent = '';
            showError(answer.message, load);
            return;
        }
        fillGenres(answer.data.categories);
        resultsEl.replaceChildren();
        addPage(ctx, answer.data);
        sayCount();
        syncMore();
    }

    function addPage(ctx, data) {
        ctx.page = Number(data.page) || ctx.page + 1;
        ctx.hasMore = Boolean(data.has_more);
        ctx.left += Number(data.left_out) || 0;
        const fresh = freshItems(data.items, ctx.seen);
        ctx.shown += fresh.length;
        const cards = fresh.map(renderCard);
        resultsEl.append(...cards);
        return cards;
    }

    moreBtn.addEventListener('click', async () => {
        const ctx = paging;
        if (ctx.busy || !ctx.hasMore) return;
        ctx.busy = true;
        moreBtn.disabled = true;
        moreBtn.setAttribute('aria-busy', 'true');
        moreBtn.textContent = 'Loading…';
        clearError();
        const answer = await fetchPage(ctx.page + 1);
        if (!answer || ctx !== paging) return;
        ctx.busy = false;
        if (!answer.ok) {
            syncMore();
            showError(answer.message, () => moreBtn.click());
            return;
        }
        const cards = addPage(ctx, answer.data);
        sayCount();
        syncMore();
        // Keyboard and screen-reader users carry on from the first new card.
        (cards[0]?.querySelector('a, button') || (moreWrap.hidden ? null : moreBtn))?.focus({ preventScroll: true });
    }, { signal });

    function renderCard(item) {
        const card = tpl.content.firstElementChild.cloneNode(true);
        fillCover(card.querySelector('.cover'), { title: item.title, author: item.author, coverUrl: item.cover_url });
        const title = card.querySelector('.req-card-title');
        title.textContent = item.title;
        title.title = `${item.title} on Audible`;
        if (item.url) title.href = item.url;
        else title.removeAttribute('href');
        card.querySelector('.disc-author').textContent = item.author || 'Unknown author';
        const series = card.querySelector('.req-series');
        series.textContent = seriesLine(item);
        series.hidden = series.textContent === '';
        card.querySelector('.ab-meta').textContent = metaLine(item, today);
        clampSynopsis(card.querySelector('.disc-synopsis'), item.description, null);
        renderAction(card, item);
        return card;
    }

    function renderAction(card, item) {
        const slot = card.querySelector('.req-card-action');
        slot.replaceChildren();
        const action = cardAction(item);
        card.classList.toggle('is-taken', action.kind !== 'get');
        if (action.kind === 'open') {
            const a = el('a', 'btn btn-sm btn-secondary req-action', action.label);
            a.href = action.href;
            a.setAttribute('aria-label', `${item.title} is in the library — listen`);
            slot.append(a);
            return;
        }
        const btn = el('button', `btn btn-sm ${action.kind === 'get' ? 'btn-primary' : 'btn-secondary'} req-action`, action.label);
        btn.type = 'button';
        if (action.kind === 'done') {
            // aria-disabled, not disabled: focus can stay on it after a Get.
            btn.setAttribute('aria-disabled', 'true');
            btn.classList.add('is-inert');
            btn.setAttribute('aria-label', `${item.title}: ${action.label.toLowerCase()}`);
        } else {
            btn.setAttribute('aria-label', `Get the audiobook of ${item.title}`);
            btn.addEventListener('click', () => getAudiobook(card, item, btn), { signal });
        }
        slot.append(btn);
    }

    async function getAudiobook(card, item, btn) {
        if (btn.getAttribute('aria-busy') === 'true') return;
        btn.setAttribute('aria-busy', 'true');
        btn.disabled = true;
        btn.textContent = 'Asking…';
        let r;
        try {
            r = await api('POST', storeUrl, { asin: item.asin }, signal);
        } catch (err) {
            if (signal.aborted) return;
            r = { ok: false, status: 0, data: { message: networkMessage(err, 'It was not asked for') } };
        }
        const patch = afterGet(r.status, r.data);
        if (patch) {
            Object.assign(item, patch);
            renderAction(card, item);
            card.querySelector('.req-action')?.focus({ preventScroll: true });
            const message = r.ok ? (r.data.message || `Asked for “${item.title}”.`) : messageOf(r, 'It was not asked for');
            statusEl.textContent = message;
            toast(message, r.ok ? 'success' : 'warning');
            return;
        }
        btn.disabled = false;
        btn.setAttribute('aria-busy', 'false');
        btn.textContent = 'Get audiobook';
        const message = messageOf(r, 'It was not asked for');
        statusEl.textContent = message;
        toast(message, 'danger');
    }

    listBtns.forEach((b) => b.addEventListener('click', () => {
        if (b.dataset.list === view.list && !view.q) return;
        queryEl.value = '';
        view = { ...view, list: b.dataset.list, q: '' };
        load();
    }, { signal }));

    genreEl.addEventListener('change', () => {
        view = { ...view, category: genreEl.value, q: '' };
        queryEl.value = '';
        load();
    }, { signal });

    $('abSearch').addEventListener('submit', (e) => {
        e.preventDefault();
        const q = queryEl.value.trim().replace(/\s+/g, ' ');
        if (q.length < MIN_QUERY) {
            statusEl.textContent = `Type at least ${MIN_QUERY} characters to search.`;
            queryEl.focus();
            return;
        }
        view = { ...view, q };
        load();
    }, { signal });

    load();
}
