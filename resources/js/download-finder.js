/**
 * "Search Usenet & torrents" widget — the DOM glue; the decisions are in
 * ./download-finder-logic.js. One Blade partial
 * (resources/views/downloads/_finder.blade.php) renders
 * [data-download-finder] with data-kind / data-request-id / data-novel-id:
 *
 *   - the search form posts POST /downloads/search and fills the results
 *     table (title, indexer + protocol badge, size, age or seeders, why);
 *   - "Grab" posts POST /downloads/grab {search_id, guid} and adds the grab
 *     to the list under it;
 *   - a target not out yet (Coming soon) is refused by both (409
 *     not_out_yet): the note / a toast says the day and how to change it;
 *   - each grab in that list ([data-grab-id], also the ones the page was
 *     rendered with) is polled through GET /downloads/grabs/{id} until it
 *     is imported or failed: "Downloading 43%", "Finished: waiting for your
 *     review", "Failed: …".
 *
 * Bound per Turbo visit (turbo:load); timers stop when the page goes.
 */
import { api, messageOf, networkMessage } from './api';
import { searchBody, humanSize, ageOrSeeders, grabButton, autoNote, verdictLine, statusLine, isActive, pollDelay, eta } from './download-finder-logic';

const toast = (msg, type = 'info') => window.Novarr?.showToast?.(msg, type);
const timers = new Set();

function el(tag, attrs = {}, text) {
    const node = document.createElement(tag);
    for (const [k, v] of Object.entries(attrs)) {
        if (v === null || v === undefined || v === false) continue;
        if (k === 'class') node.className = v;
        else node.setAttribute(k, v === true ? '' : String(v));
    }
    if (text !== undefined) node.textContent = text;
    return node;
}

function renderGrab(item, grab) {
    item.dataset.grabId = grab.id;
    item.dataset.status = grab.status;
    const line = item.querySelector('[data-grab-status]');
    if (line) {
        const extra = grab.status === 'downloading' ? eta(grab.eta_seconds) : '';
        line.textContent = statusLine(grab) + (extra ? ` · ${extra}` : '');
        line.classList.toggle('dl-status-failed', grab.status === 'failed');
        line.classList.toggle('dl-status-done', grab.status === 'imported');
    }
    const bar = item.querySelector('[data-grab-progress]');
    if (bar) {
        bar.value = Number(grab.progress) || 0;
        bar.hidden = grab.status !== 'downloading';
    }
    const next = item.querySelector('[data-grab-next]');
    if (next) {
        if (grab.next_url) { next.href = grab.next_url; next.hidden = false; } else next.hidden = true;
    }
}

function grabItem(grab) {
    const li = el('li', { class: 'dl-grab', 'data-grab-id': grab.id, 'data-status': grab.status });
    const body = el('div', { class: 'dl-grab-body' });
    body.append(el('span', { class: 'dl-grab-title' }, grab.title));
    body.append(el('span', { class: 'dl-grab-status', 'data-grab-status': true, role: 'status' }));
    li.append(body);
    const bar = el('progress', { class: 'dl-grab-bar', max: 100, 'data-grab-progress': true, 'aria-label': 'Download progress' });
    li.append(bar);
    li.append(el('a', { class: 'btn btn-sm btn-secondary', 'data-grab-next': true, hidden: true }, grab.kind === 'audiobook' ? 'Listen' : (grab.kind === 'comic' ? 'Read' : 'Open')));
    renderGrab(li, grab);
    return li;
}

function watch(item, attempt = 0) {
    if (!item.isConnected || !isActive(item.dataset.status)) return;
    const timer = setTimeout(async () => {
        timers.delete(timer);
        if (!item.isConnected) return;
        try {
            const r = await api('GET', `/downloads/grabs/${item.dataset.grabId}`);
            if (r.ok && r.data.grab) renderGrab(item, r.data.grab);
        } catch (err) { /* offline for a moment: ask again */ }
        watch(item, attempt + 1);
    }, pollDelay(attempt));
    timers.add(timer);
}

function renderResults(root, data) {
    const list = root.querySelector('[data-finder-results]');
    const note = root.querySelector('[data-finder-note]');
    list.replaceChildren();
    list.hidden = data.results.length === 0;
    note.textContent = data.results.length === 0
        ? `Nothing found for “${data.query}”. Try fewer words, or the author's surname.`
        : `${data.results.length} ${data.results.length === 1 ? 'result' : 'results'} for “${data.query}”, best first.`;

    for (const result of data.results) {
        // A card: the release name, then one line of facts; Grab on the right (below on a phone).
        const li = el('li', { class: `dl-result${result.blocklisted ? ' dl-blocked' : ''}` });
        const body = el('div', { class: 'dl-result-body' });
        const title = el('span', { class: 'dl-result-title' });
        if (result.info_url) {
            title.append(el('a', { href: result.info_url, target: '_blank', rel: 'noopener noreferrer' }, result.title));
        } else {
            title.append(document.createTextNode(result.title));
        }
        body.append(title);

        const meta = el('span', { class: 'dl-result-meta' });
        meta.append(el('span', { class: `dl-badge dl-badge-${result.protocol}` }, result.protocol === 'torrent' ? 'Torrent' : 'Usenet'));
        const facts = [result.indexer, result.size ? humanSize(result.size) : null, ageOrSeeders(result)].filter(Boolean);
        meta.append(document.createTextNode(` ${facts.join(' · ')}`));
        body.append(meta);
        if (result.why) body.append(el('span', { class: 'dl-result-why' }, result.why));
        const auto = autoNote(result);
        if (auto) body.append(el('span', { class: `dl-auto ${result.auto === 'ok' ? 'is-ok' : ''}` }, auto));
        // A comic series' "Find more issues": what it brings, or why the automation would not take it.
        const verdict = verdictLine(result);
        if (verdict) {
            body.append(el('span', { class: `dl-verdict ${verdict.ok ? 'is-ok' : 'is-off'}`, 'data-verdict': verdict.ok ? 'ok' : 'refused' }, verdict.text));
            if (verdict.warning) body.append(el('span', { class: 'dl-verdict is-warning', 'data-verdict-warning': true }, verdict.warning));
        }
        li.append(body);

        const button = grabButton(result);
        const btn = el('button', { type: 'button', class: 'btn btn-sm btn-primary dl-result-grab', disabled: button.disabled, title: button.title }, button.label);
        btn.addEventListener('click', () => grab(root, data.search_id, result, btn));
        li.append(btn);
        list.append(li);
    }
}

async function grab(root, searchId, result, btn) {
    if (btn.disabled) return;
    btn.disabled = true;
    btn.textContent = 'Sending…';
    let r;
    try {
        r = await api('POST', '/downloads/grab', { search_id: searchId, guid: result.guid });
    } catch (err) {
        toast(networkMessage(err, 'Could not grab it'), 'danger');
        btn.disabled = false;
        btn.textContent = 'Grab';
        return;
    }
    if (!r.ok) {
        // Not out yet (409 not_out_yet): information, and nothing to grab before its day.
        const notOut = r.data && r.data.code === 'not_out_yet';
        toast(messageOf(r, 'Could not grab it'), notOut ? 'info' : 'danger');
        btn.disabled = notOut;
        btn.textContent = notOut ? 'Not out yet' : 'Grab';
        return;
    }
    btn.textContent = 'Grabbed';
    const list = root.querySelector('[data-finder-grabs]');
    list.hidden = false;
    const item = grabItem(r.data.grab);
    list.prepend(item);
    root.querySelector('[data-finder-grabs-title]')?.removeAttribute('hidden');
    toast(`Sent to ${result.protocol === 'torrent' ? 'Transmission' : 'NZBGet'}: ${result.title}`, 'success');
    watch(item);
}

function initFinder(root) {
    if (root.dataset.finderBound) return;
    root.dataset.finderBound = '1';
    const form = root.querySelector('[data-finder-form]');
    form?.addEventListener('submit', async (event) => {
        event.preventDefault();
        const button = form.querySelector('[type=submit]');
        const note = root.querySelector('[data-finder-note]');
        button.disabled = true;
        note.textContent = 'Searching every indexer… (this can take half a minute)';
        try {
            const r = await api('POST', '/downloads/search', searchBody({
                kind: root.dataset.kind,
                q: form.querySelector('[name=q]')?.value,
                requestId: root.dataset.requestId,
                novelId: root.dataset.novelId,
            }));
            if (!r.ok) note.textContent = messageOf(r, 'The search failed');
            else renderResults(root, r.data);
        } catch (err) {
            note.textContent = networkMessage(err, 'The search failed');
        }
        button.disabled = false;
    });
    root.querySelectorAll('[data-grab-id]').forEach((item) => watch(item));
    autoSearch(root, form);
}

/**
 * Arrived from "Choose" (Downloads → Needs you; ?search=1): run the search
 * at once, so the results to choose from are on the page. Once: search=1
 * leaves the address, so a reload does not search again (every search
 * counts against the day's searches). A finder folded away in a <details>
 * is opened and brought into view.
 */
function autoSearch(root, form) {
    if (root.dataset.autoSearch !== '1' || !form) return;
    delete root.dataset.autoSearch;
    try {
        const url = new URL(window.location.href);
        if (url.searchParams.has('search')) {
            url.searchParams.delete('search');
            window.history.replaceState(window.history.state, '', url);
        }
    } catch (err) { /* the address stays as it is */ }
    // The address's own #anchor already brings an open finder into view;
    // one folded away has only just got its height, so it is scrolled to.
    const folded = root.closest('details');
    if (folded && !folded.open) {
        folded.open = true;
        folded.scrollIntoView({ block: 'nearest' });
    }
    if (typeof form.requestSubmit === 'function') form.requestSubmit();
    else form.dispatchEvent(new Event('submit', { cancelable: true }));
}

export function initDownloadFinders() {
    document.querySelectorAll('[data-download-finder]').forEach(initFinder);
    // The Downloads page's queue: the same live status.
    document.querySelectorAll('[data-grab-watch] [data-grab-id]').forEach((item) => watch(item));
}

export function teardownDownloadFinders() {
    for (const timer of timers) clearTimeout(timer);
    timers.clear();
}
