/**
 * Uploading comic files (owner): "Upload issues" on a comic series' page
 * (bound to it, each name checked against the series first) and "Upload a
 * comic" (/comics/upload). Markup: resources/views/comics/_upload.blade.php
 * ([data-comic-upload] with data-config). Each file goes up in chunks
 * (POST /comics/uploads, PUT …/chunks/{n}, POST …/complete), two files at a
 * time, a chunk retried with backoff when the network drops; each file has
 * its own progress, Cancel and error. Once in the inbox its scan is queued:
 * the line follows it (GET /comics/uploads/{id}) until it is imported or not.
 *
 * The decisions are in ./comic-upload-logic.js (tested); the transport is
 * the audiobook upload's.
 */
import {
    selectComicFiles, needsTick, toSend, checkLine, isSettled, statusText, pollDelay, MAX_POLLS,
    planChunks, contentRange, shouldRetry, backoffDelay, MAX_ATTEMPTS, percent, formatBytes,
} from './comic-upload-logic.js';

const active = new Set();

/** Leaving the page while a file is going up stops it: the browser asks first. */
let sending = 0;
function warnBeforeLeaving(e) {
    if (sending > 0) {
        e.preventDefault();
        e.returnValue = '';
    }
}

function csrf() {
    return document.querySelector('meta[name="csrf-token"]')?.content || '';
}

async function apiJson(method, url, body) {
    const headers = { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': csrf() };
    const init = { method, headers, credentials: 'same-origin' };
    if (body !== undefined) {
        headers['Content-Type'] = 'application/json';
        init.body = JSON.stringify(body);
    }
    let res;
    try {
        res = await fetch(url, init);
    } catch {
        return { ok: false, status: 0, data: { message: navigator.onLine === false ? 'You are offline.' : 'The server could not be reached.' } };
    }
    const data = res.status === 204 ? {} : await res.json().catch(() => ({}));
    return { ok: res.ok, status: res.status, data };
}

/** One chunk PUT with upload progress: resolves {status, data, retryAfter} (status -1: aborted). */
function putChunk(url, blob, range, onProgress, register) {
    return new Promise((resolve) => {
        const xhr = new XMLHttpRequest();
        register(xhr);
        xhr.open('PUT', url);
        xhr.setRequestHeader('Accept', 'application/json');
        xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
        xhr.setRequestHeader('X-CSRF-TOKEN', csrf());
        xhr.setRequestHeader('Content-Type', 'application/octet-stream');
        xhr.setRequestHeader('Content-Range', range);
        xhr.timeout = 10 * 60 * 1000;
        xhr.upload.onprogress = (e) => onProgress(e.loaded);
        const done = (status) => {
            let data = {};
            try { data = JSON.parse(xhr.responseText || '{}'); } catch { data = {}; }
            resolve({ status, data, retryAfter: xhr.getResponseHeader?.('Retry-After') ?? null });
        };
        xhr.onload = () => done(xhr.status);
        xhr.onerror = () => done(0);
        xhr.ontimeout = () => done(0);
        xhr.onabort = () => resolve({ status: -1, data: {} });
        xhr.send(blob);
    });
}

const sleep = (ms) => new Promise((r) => { setTimeout(r, ms); });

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

function bind(root) {
    if (root.dataset.bound) return;
    root.dataset.bound = '1';
    let config = {};
    try { config = JSON.parse(root.dataset.config || '{}'); } catch { config = {}; }
    const $ = (sel) => root.querySelector(sel);
    const input = $('[data-cu-files]');
    const drop = $('[data-cu-drop]');
    const list = $('[data-cu-list]');
    const start = $('[data-cu-start]');
    const note = $('[data-cu-note]');
    const endpoint = config.endpoint || '/comics/uploads';
    let items = [];
    let running = false;
    let destroyed = false;
    const state = { destroy() { destroyed = true; items.forEach((i) => i.xhrs.forEach((x) => x.abort())); } };
    active.add(state);

    const render = (item) => {
        item.checkEl.textContent = item.check ? checkLine(item.check) : '';
        item.checkEl.className = `cu-check${item.check ? ` is-${item.check.verdict}` : ''}`;
        item.anywayWrap.hidden = !needsTick(item.check) || item.started;
        item.bar.hidden = !item.started;
        item.cancel.hidden = !(item.started && !item.finished);
    };
    const refreshStart = () => {
        const sendable = toSend(items.filter((i) => !i.started));
        start.hidden = items.length === 0;
        start.disabled = running || sendable.length === 0;
        start.textContent = sendable.length > 0 ? `Upload ${sendable.length} ${sendable.length === 1 ? 'file' : 'files'}` : 'Upload';
    };

    const choose = async (files) => {
        if (running) return;
        const { accepted, skipped } = selectComicFiles(files, { formats: config.formats, maxFile: config.max_file });
        list.replaceChildren();
        items = accepted.map((a, index) => {
            const li = el('li', { class: 'abu-file cu-file' });
            li.append(el('span', { class: 'abu-file-name', title: a.name }, a.name));
            li.append(el('span', { class: 'abu-file-size mono-num' }, formatBytes(a.size)));
            const checkEl = el('span', { class: 'cu-check', role: 'status' });
            const anywayWrap = el('label', { class: 'cu-anyway', hidden: true });
            const anyway = el('input', { type: 'checkbox', class: 'form-check-input' });
            anywayWrap.append(anyway, document.createTextNode(' Upload anyway'));
            const bar = el('progress', { class: 'abu-file-bar', max: 100, value: 0, hidden: true, 'aria-label': `Upload progress of ${a.name}` });
            const status = el('span', { class: 'cu-status', role: 'status', 'aria-live': 'polite' });
            const cancel = el('button', { type: 'button', class: 'btn btn-sm btn-ghost cu-cancel', hidden: true }, 'Cancel');
            li.append(checkEl, anywayWrap, bar, status, cancel);
            list.append(li);
            const item = { ...a, index, li, checkEl, anywayWrap, anyway: false, bar, status, cancel, xhrs: new Set(), check: null, started: false, finished: false, cancelled: false, upload: null };
            anyway.addEventListener('change', () => { item.anyway = anyway.checked; refreshStart(); });
            cancel.addEventListener('click', () => cancelItem(item));
            render(item);
            return item;
        });
        for (const s of skipped) {
            list.append(el('li', { class: 'abu-file cu-file is-skipped' }, `${s.name}: left out (${s.reason})`));
        }
        note.textContent = accepted.length === 0 ? 'No comic file among those.' : '';
        refreshStart();
        // A series' upload: what each name says against it, before anything is sent.
        if (config.check_url && items.length > 0) {
            note.textContent = 'Checking the names against this series…';
            const r = await apiJson('POST', config.check_url, { names: items.map((i) => i.name) });
            if (r.ok && Array.isArray(r.data.files)) {
                r.data.files.forEach((check, i) => { if (items[i]) { items[i].check = check; render(items[i]); } });
                note.textContent = items.some((i) => needsTick(i.check))
                    ? 'Some names look wrong for this series: tick “Upload anyway” to send them.'
                    : '';
            } else {
                note.textContent = 'The names could not be checked; they can still be uploaded.';
            }
            refreshStart();
        }
    };

    const fail = (item, message) => {
        item.finished = true;
        item.li.classList.add('is-failed');
        item.status.textContent = message;
        render(item);
    };

    const cancelItem = async (item) => {
        item.cancelled = true;
        item.xhrs.forEach((x) => x.abort());
        if (item.upload) await apiJson('DELETE', `${endpoint}/${item.upload.id}`);
        fail(item, 'Cancelled.');
    };

    const follow = async (item) => {
        for (let attempt = 0; attempt < MAX_POLLS && !destroyed; attempt++) {
            await sleep(pollDelay(attempt));
            const r = await apiJson('GET', `${endpoint}/${item.upload.id}`);
            if (!r.ok) continue;
            item.status.textContent = statusText(r.data.upload);
            if (isSettled(r.data.upload.status)) {
                item.li.classList.toggle('is-done', r.data.upload.status === 'imported');
                item.li.classList.toggle('is-failed', r.data.upload.status === 'failed');
                return;
            }
        }
        if (!destroyed) item.status.textContent += ' (reload the page later to see what became of it)';
    };

    const send = async (item) => {
        item.started = true;
        render(item);
        item.status.textContent = 'Starting…';
        const created = await apiJson('POST', endpoint, { name: item.name, size: item.size, novel_id: config.novel_id || undefined });
        if (!created.ok) return fail(item, created.data.message || `Refused (${created.status}).`);
        item.upload = created.data.upload;
        const chunks = planChunks(item.size, item.upload.chunk_size);
        let done = 0;
        for (const chunk of chunks) {
            let attempt = 0;
            for (;;) {
                if (item.cancelled || destroyed) return undefined;
                let sent = 0;
                const r = await putChunk(`${endpoint}/${item.upload.id}/chunks/${chunk.n}`, item.file.slice(chunk.start, chunk.end), contentRange(chunk, item.size),
                    (loaded) => { sent = loaded; item.bar.value = percent(done + sent, item.size); },
                    (xhr) => item.xhrs.add(xhr));
                if (r.status === -1) return undefined;
                if (r.status >= 200 && r.status < 300) break;
                attempt++;
                if (!shouldRetry(r.status) || attempt >= MAX_ATTEMPTS) return fail(item, r.data.message || `The upload stopped (${r.status}).`);
                item.status.textContent = 'Connection lost: trying again…';
                await sleep(backoffDelay(attempt, { retryAfter: r.retryAfter }));
            }
            done += chunk.length;
            item.bar.value = percent(done, item.size);
            item.status.textContent = `${percent(done, item.size)}% · ${formatBytes(done)} of ${formatBytes(item.size)}`;
        }
        const finished = await apiJson('POST', `${endpoint}/${item.upload.id}/complete`);
        if (!finished.ok) return fail(item, finished.data.message || (finished.data.upload ? statusText(finished.data.upload) : `Not accepted (${finished.status}).`));
        item.finished = true;
        render(item);
        item.status.textContent = statusText(finished.data.upload);
        follow(item);
        return undefined;
    };

    const run = async () => {
        if (running) return;
        const queue = toSend(items.filter((i) => !i.started));
        if (queue.length === 0) return;
        running = true;
        sending++;
        if (sending === 1) window.addEventListener('beforeunload', warnBeforeLeaving);
        refreshStart();
        items.filter((i) => !i.started && !queue.includes(i)).forEach((i) => { i.status.textContent = 'Left out: tick “Upload anyway” to send it.'; });
        const workers = Array.from({ length: Math.min(Math.max(1, Number(config.concurrency) || 2), queue.length) }, async () => {
            while (queue.length > 0 && !destroyed) await send(queue.shift());
        });
        await Promise.all(workers);
        running = false;
        sending = Math.max(0, sending - 1);
        if (sending === 0) window.removeEventListener('beforeunload', warnBeforeLeaving);
        refreshStart();
    };

    input?.addEventListener('change', () => { choose(input.files); });
    start?.addEventListener('click', run);
    if (drop) {
        drop.addEventListener('dragover', (e) => { e.preventDefault(); drop.classList.add('is-over'); });
        drop.addEventListener('dragleave', () => drop.classList.remove('is-over'));
        drop.addEventListener('drop', (e) => { e.preventDefault(); drop.classList.remove('is-over'); choose(e.dataTransfer?.files); });
    }
}

export function initComicUploads() {
    document.querySelectorAll('[data-comic-upload]').forEach(bind);
}

export function teardownComicUploads() {
    for (const state of active) state.destroy();
    active.clear();
}
