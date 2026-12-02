/**
 * Server-painted page tabs (Manage audiobooks): the Requests page's tablist
 * (same markup and classes: .req-tabs-bar, .req-tabs, .req-panel; same
 * rules from ./page-tabs-logic.js) for a page whose lists are all in the
 * HTML, so nothing is chosen again after load.
 *
 * Markup: a [data-page-tabs] tablist whose buttons carry data-page-tab="key"
 * and aria-controls, the panels data-page-panel="key"; the tablist's
 * data-page-tab-keys lists the keys in order (the first is the default,
 * no ?tab=). The server paints the chosen tab; here a click or Left / Right
 * / Home / End (roving tabindex) shows another and keeps it in ?tab=
 * (history.replaceState: no reload, no scroll). Bound per Turbo visit.
 */
import { tabUrlFor, tabKeyTarget } from './page-tabs-logic';

let controller = null;

export function initPageTabs() {
    teardownPageTabs();
    const lists = [...document.querySelectorAll('[data-page-tabs]')];
    if (!lists.length) return;
    controller = new AbortController();
    const { signal } = controller;
    lists.forEach((list) => bind(list, signal));
}

export function teardownPageTabs() {
    controller?.abort();
    controller = null;
}

function bind(list, signal) {
    const tabs = [...list.querySelectorAll('[data-page-tab]')];
    const keys = (list.dataset.pageTabKeys || '').split(',').filter(Boolean);
    const panelOf = (btn) => document.getElementById(btn.getAttribute('aria-controls'));

    function select(btn, { focus = false } = {}) {
        tabs.forEach((b) => {
            const on = b === btn;
            b.classList.toggle('active', on);
            b.setAttribute('aria-selected', on ? 'true' : 'false');
            b.tabIndex = on ? 0 : -1;
            const panel = panelOf(b);
            if (panel) panel.hidden = !on;
        });
        if (focus) btn.focus();
        try {
            window.history.replaceState(window.history.state, '', tabUrlFor(window.location.href, btn.dataset.pageTab, keys));
        } catch (_) { /* the URL is a convenience only */ }
    }

    tabs.forEach((b) => b.addEventListener('click', () => select(b), { signal }));
    list.addEventListener('keydown', (e) => {
        const shown = tabs.filter((b) => !b.hidden);
        const to = tabKeyTarget(e.key, shown.indexOf(e.target), shown.length);
        if (to === null) return;
        e.preventDefault();
        select(shown[to], { focus: true });
    }, { signal });
}
