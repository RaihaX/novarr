/**
 * The phone More sheet's collapsible groups (Manage, System): which start
 * open, and the remembered state in localStorage. Pure; more-sheet.js does
 * the DOM.
 */

/** localStorage key: {"manage": true, "system": false}; absent = closed. */
export const GROUPS_KEY = 'novarr_more_groups';

/** The stored state as {name: bool}; anything unreadable is "nothing remembered". */
export function parseGroupState(raw) {
    if (typeof raw !== 'string' || raw === '') return {};
    let value;
    try { value = JSON.parse(raw); } catch (_) { return {}; }
    if (!value || typeof value !== 'object' || Array.isArray(value)) return {};
    const out = {};
    for (const [k, v] of Object.entries(value)) {
        if (typeof v === 'boolean') out[k] = v;
    }
    return out;
}

/** A group holding the current page is open; otherwise as last left, closed by default. */
export function groupStartsOpen(name, holdsCurrentPage, state) {
    if (holdsCurrentPage) return true;
    return Boolean(state && state[name] === true);
}

/** The state to store after the reader opens or closes one group. */
export function withGroupState(state, name, open) {
    return { ...(state || {}), [name]: Boolean(open) };
}
