/**
 * The Settings page (/settings): the pure decisions for ./settings.js.
 * No DOM: `yarn test:js` (tests/js/settings.test.js).
 *
 *  - Unsaved changes: the form's fields now against what the page loaded
 *    with (the save bar shows while any differs).
 *  - The section in view: which section the navigation marks as current.
 */

/**
 * What a field holds, comparable between two moments: a checkbox or radio
 * its ticked state, anything else (text, number, password, select) its value.
 * A field is a plain object or an element: { type, value, checked }.
 */
export function fieldState(field) {
    const type = String(field?.type || '').toLowerCase();
    if (type === 'checkbox' || type === 'radio') return !!field.checked;

    return String(field?.value ?? '');
}

// Never a change: what the form does not post, or what a person cannot edit.
const SKIP_TYPES = new Set(['hidden', 'submit', 'button', 'reset', 'fieldset', 'object', 'output']);

/**
 * Whether the save bar watches a form element: everything the form posts
 * that a person can change. A section's Test button (type "button", no
 * name) is not one, so pressing it is never an unsaved change.
 */
export function isWatchedField(el) {
    return !!el?.name && !SKIP_TYPES.has(String(el.type || '').toLowerCase());
}

/** Every field's state, in order: what the page loaded with, or what it holds now. */
export function snapshot(fields) {
    return Array.from(fields || [], fieldState);
}

/**
 * Whether anything differs from the loaded snapshot. A field put back by
 * hand is clean again; a different number of fields (should not happen on
 * one page) counts as a change.
 */
export function isDirty(loaded, now) {
    if (!Array.isArray(loaded) || !Array.isArray(now)) return false;
    if (loaded.length !== now.length) return true;

    return loaded.some((state, i) => state !== now[i]);
}

/**
 * The section the navigation marks as current. sections: [{ id, top, bottom }]
 * in page order, their edges relative to the window (getBoundingClientRect).
 *
 *  - line: how far down the window a section's top must reach to be the one
 *    being read (just under the sticky top bar);
 *  - preferred: the section a nav link was just used for, kept while any of
 *    it is still in view (a short last section cannot scroll up to the line);
 *  - atBottom: the page is scrolled to its end, so the last section, which
 *    may never reach the line, is the current one.
 *
 * Otherwise the last section whose top has reached the line; above them all,
 * the first. No sections: null.
 */
export function currentSection(sections, { line = 0, viewportHeight = Infinity, atBottom = false, preferred = null } = {}) {
    const list = Array.isArray(sections) ? sections : [];
    if (!list.length) return null;

    if (preferred) {
        const kept = list.find((s) => s.id === preferred);
        if (kept && kept.bottom > line && kept.top < viewportHeight) return kept.id;
    }
    if (atBottom) return list[list.length - 1].id;

    let current = list[0].id;
    for (const s of list) {
        if (s.top <= line + 1) current = s.id;
    }

    return current;
}

/** Whether the window is scrolled to the end of the page (a pixel of rounding allowed). */
export function isAtBottom(scrollY, viewportHeight, pageHeight) {
    return (Number(scrollY) || 0) + (Number(viewportHeight) || 0) >= (Number(pageHeight) || 0) - 2;
}
