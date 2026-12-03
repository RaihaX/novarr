/**
 * The phone More sheet's Manage and System groups (partials/tabbar): a
 * header button opens and closes each; the choice is remembered in
 * localStorage. The server renders them closed, or open when they hold the
 * current page (data-sheet-group-current); each visit then applies what was
 * remembered (more-sheet-logic.js decides).
 */
import { GROUPS_KEY, parseGroupState, groupStartsOpen, withGroupState } from './more-sheet-logic';

function readState() {
    try { return parseGroupState(localStorage.getItem(GROUPS_KEY)); } catch (_) { return {}; }
}

function writeState(state) {
    try { localStorage.setItem(GROUPS_KEY, JSON.stringify(state)); } catch (_) { /* private mode: not remembered */ }
}

function setOpen(group, open) {
    const toggle = group.querySelector('[data-sheet-group-toggle]');
    const list = document.getElementById(toggle?.getAttribute('aria-controls') || '');
    if (!toggle || !list) return;
    toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
    list.hidden = !open;
}

/** Per visit: each group as remembered (the current page's group stays open). */
export function initMoreSheetGroups() {
    const state = readState();
    document.querySelectorAll('[data-sheet-group]').forEach((group) => {
        const name = group.getAttribute('data-sheet-group');
        setOpen(group, groupStartsOpen(name, group.hasAttribute('data-sheet-group-current'), state));
    });
}

// One delegated listener for every page (the sheet is re-rendered per visit).
document.addEventListener('click', (e) => {
    const toggle = e.target.closest?.('[data-sheet-group-toggle]');
    if (!toggle) return;
    const group = toggle.closest('[data-sheet-group]');
    if (!group) return;
    const open = toggle.getAttribute('aria-expanded') !== 'true';
    setOpen(group, open);
    writeState(withGroupState(readState(), group.getAttribute('data-sheet-group'), open));
});
