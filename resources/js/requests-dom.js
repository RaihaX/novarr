/**
 * The DOM helpers the request pages share: the Requests page
 * (./requests.js) and the Find panel it shares with Discover
 * (./requests-find.js: Books and Comics). No decisions here: those are in
 * ./requests-logic.js.
 */
import { Modal } from 'bootstrap';
import { showFieldError, clearFieldError, fieldErrorFrom } from './field-error';

/** JSON API call with the session cookie: {ok, status, data, headers}. Throws only on network errors / abort. */
export async function api(method, url, body, signal) {
    const headers = {
        Accept: 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
    };
    const init = { method, headers, credentials: 'same-origin', signal };
    if (body !== undefined) {
        headers['Content-Type'] = 'application/json';
        init.body = JSON.stringify(body);
    }
    const res = await fetch(url, init);
    const data = res.status === 204 ? {} : await res.json().catch(() => ({}));
    return { ok: res.ok, status: res.status, data, headers: res.headers };
}

/** The API's message, or a fallback naming the status. */
export function messageOf(r, fallback) {
    return (r && r.data && typeof r.data.message === 'string' && r.data.message) || `${fallback} (${r ? r.status : 'network'}).`;
}

export function networkMessage(err, fallback) {
    if (navigator.onLine === false) return 'You are offline. Try again when you have a connection.';
    return err && err.message ? `${fallback}: ${err.message}` : fallback;
}

export const sleep = (ms, signal) => new Promise((resolve, reject) => {
    const t = setTimeout(resolve, ms);
    signal?.addEventListener('abort', () => { clearTimeout(t); reject(new DOMException('Aborted', 'AbortError')); }, { once: true });
});

export const el = (tag, cls, text) => {
    const n = document.createElement(tag);
    if (cls) n.className = cls;
    if (text !== undefined && text !== null) n.textContent = text;
    return n;
};

export const toast = (msg, type = 'info') => window.Novarr?.showToast(msg, type);

/** localStorage, which can throw (private windows, blocked storage): a convenience only. */
export function storedGet(key) {
    try { return window.localStorage.getItem(key); } catch (_) { return null; }
}
export function storedSet(key, value) {
    try { window.localStorage.setItem(key, value); } catch (_) { /* not remembered */ }
}

/** Title steps by length, as the cover component (≤18 / ≤44 / longer). */
const titleStep = (name) => name.length <= 18 ? 'l' : (name.length <= 44 ? 'm' : 's');

/** Fill a cloned <x-cover> with a title, author and (optional) image. */
export function fillCover(cover, { title, author, coverUrl }) {
    const t = cover.querySelector('.cover-title');
    if (t) {
        t.textContent = title.length > 90 ? `${title.slice(0, 88)}…` : title;
        t.className = `cover-title cover-title-${titleStep(title)}`;
    }
    const a = cover.querySelector('.cover-author');
    if (a) a.textContent = author || '';
    cover.querySelector('.cover-count')?.remove();
    if (!coverUrl) return;
    const img = document.createElement('img');
    // The title is printed next to every cover: the image is decorative.
    img.alt = '';
    img.loading = 'lazy';
    img.decoding = 'async';
    img.addEventListener('error', () => { img.remove(); cover.classList.remove('has-image'); });
    img.src = coverUrl;
    cover.classList.add('has-image');
    cover.insertBefore(img, cover.querySelector('.cover-type')?.nextSibling || null);
}

/** Clamp a synopsis to three lines with a More / Less toggle when it overflows. */
export function clampSynopsis(synopsis, text, after) {
    if (!text) { synopsis.remove(); return; }
    synopsis.textContent = text;
    const measure = () => {
        if (!synopsis.isConnected || synopsis.scrollHeight <= synopsis.clientHeight + 1) return;
        const toggle = el('button', 'disc-more', 'More');
        toggle.type = 'button';
        toggle.setAttribute('aria-expanded', 'false');
        toggle.addEventListener('click', () => {
            const expanded = synopsis.classList.toggle('is-expanded');
            toggle.textContent = expanded ? 'Less' : 'More';
            toggle.setAttribute('aria-expanded', String(expanded));
        });
        (after || synopsis).after(toggle);
    };
    requestAnimationFrame(() => {
        if (!synopsis.isConnected) return;
        // In a tab that is not on screen it has no size yet: measure it when
        // its panel is shown (selectTab() sends req:shown).
        const panel = synopsis.closest('[role="tabpanel"]');
        if (panel && panel.hidden) {
            panel.addEventListener('req:shown', measure, { once: true });
            return;
        }
        measure();
    });
}

/** A 0 / 500 counter under a textarea. */
export function bindCounter(textarea, counter, signal) {
    const update = () => { counter.textContent = `${textarea.value.length} / ${textarea.maxLength > 0 ? textarea.maxLength : 500}`; };
    textarea.addEventListener('input', update, { signal });
    update();
    return update;
}

/**
 * A Bootstrap modal with a form (focus trapped inside, Esc / backdrop
 * close, focus back to the opener, as the confirm dialog): open / close,
 * its errors and its busy submit button. Errors in the site's one form-error
 * style (./field-error.js, as <x-field-error>): a field's under that field;
 * one that is not about a field (the server refused, no connection) in the
 * line at the top of the form (.req-dialog-error, as <x-form-errors>).
 */
export function makeDialog(node, signal) {
    const modal = Modal.getOrCreateInstance(node);
    const form = node.querySelector('form');
    const summary = node.querySelector('.req-dialog-error');
    const submit = form.querySelector('[type="submit"]');
    let opener = null;
    let marked = null;
    node.addEventListener('hidden.bs.modal', () => {
        if (opener && opener.isConnected) opener.focus({ preventScroll: true });
    }, { signal });
    return {
        node, form, submit,
        open(focusSel) {
            opener = document.activeElement instanceof HTMLElement ? document.activeElement : null;
            this.error('');
            this.busy(false);
            node.addEventListener('shown.bs.modal', () => node.querySelector(focusSel)?.focus(), { once: true, signal });
            modal.show();
        },
        close() { modal.hide(); },
        /** A message (none: clear); under `field` when it is about one, else at the top. */
        error(msg, link, field = null) {
            if (marked) { clearFieldError(marked); marked = null; }
            summary.textContent = '';
            summary.hidden = true;
            if (!msg) return;
            if (field) {
                showFieldError(field, msg, { link });
                marked = field;
                return;
            }
            summary.textContent = msg;
            if (link) {
                const a = el('a', 'alert-link ms-1', link.label);
                a.href = link.href;
                summary.append(' ', a);
            }
            summary.hidden = false;
        },
        /** A refused answer: a 422 naming a field of the form under it, anything else at the top. */
        failed(r, fallback, link) {
            const names = [...form.elements].map((f) => f.name).filter(Boolean);
            const found = fieldErrorFrom(r && r.data, names);
            const field = found ? form.querySelector(`[name="${found.name}"]:not([type="hidden"])`) : null;
            if (found && field && field.id) this.error(found.message, link, field);
            else this.error(messageOf(r, fallback), link);
        },
        busy(on) {
            submit.disabled = on;
            submit.setAttribute('aria-busy', on ? 'true' : 'false');
        },
        setOpener(node2) { opener = node2; },
    };
}

export function teardownOnLeave(root, ac) {
    const teardown = () => {
        ac.abort();
        root.querySelectorAll('.modal.show').forEach((m) => Modal.getInstance(m)?.hide());
        document.querySelectorAll('.modal-backdrop').forEach((b) => b.remove());
        document.body.classList.remove('modal-open');
        document.body.style.removeProperty('overflow');
        document.body.style.removeProperty('padding-right');
    };
    document.addEventListener('turbo:before-render', teardown, { once: true });
    document.addEventListener('turbo:before-cache', teardown, { once: true });
}
