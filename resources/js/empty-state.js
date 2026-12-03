/**
 * The list pages' empty state for lists painted in the browser: the same
 * markup as resources/views/components/empty.blade.php (a title line, one
 * muted explanation line, at most one primary action and one quiet link; no
 * icon). Pure: `yarn test:js` (tests/js/empty-state.test.js).
 */

const ESC = { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' };
const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ESC[c]);

/**
 * The empty state's HTML.
 *   { title, body?, action?: { href, label }, secondary?: { href, label }, tag?: 'div' | 'li', id? }
 */
export function emptyStateHtml({ title, body = null, action = null, secondary = null, tag = 'div', id = null } = {}) {
    const el = tag === 'li' ? 'li' : 'div';
    let html = `<${el} class="nv-empty"${id ? ` id="${esc(id)}"` : ''}>`;
    html += `<p class="nv-empty-title">${esc(title)}</p>`;
    if (body) html += `<p class="nv-empty-body">${esc(body)}</p>`;
    if ((action && action.href) || (secondary && secondary.href)) {
        html += '<div class="nv-empty-actions">';
        if (action && action.href) html += `<a href="${esc(action.href)}" class="btn btn-primary">${esc(action.label)}</a>`;
        if (secondary && secondary.href) html += `<a href="${esc(secondary.href)}" class="nv-empty-link">${esc(secondary.label)}</a>`;
        html += '</div>';
    }
    return `${html}</${el}>`;
}

/** The empty state as an element (browser only). */
export function emptyStateElement(options) {
    const t = document.createElement('template');
    t.innerHTML = emptyStateHtml(options);
    return t.content.firstElementChild;
}
