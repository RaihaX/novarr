/**
 * Health → Sources ([data-src-list]): on a phone each source is a line
 * (name and state) whose button opens its details, and the group of healthy
 * sources ([data-src-fold], open in the markup) starts closed. Without this
 * script every row shows in full. Decisions in ./source-health-logic.js.
 * Bound per Turbo visit; the click listener is delegated once.
 */
import { layoutFor } from './source-health-logic';

let controller = null;

function apply(list, width) {
    const { collapsible, foldOpen } = layoutFor(width);
    list.classList.toggle('is-collapsible', collapsible);
    list.querySelectorAll('[data-src-toggle]').forEach((button) => { button.hidden = !collapsible; });
    // Called when the page starts and when it crosses the phone width, not
    // on every resize (the owner may have opened the fold).
    const fold = list.querySelector('[data-src-fold]');
    if (fold) fold.open = foldOpen;
}

export function initSourceHealth() {
    teardownSourceHealth();
    const list = document.querySelector('[data-src-list]');
    if (!list) return;
    controller = new AbortController();
    apply(list, window.innerWidth);
    const media = window.matchMedia('(max-width: 767.98px)');
    media.addEventListener('change', () => apply(list, window.innerWidth), { signal: controller.signal });
}

export function teardownSourceHealth() {
    controller?.abort();
    controller = null;
}

document.addEventListener('click', (e) => {
    const button = e.target.closest?.('[data-src-toggle]');
    if (!button) return;
    const row = button.closest('.src-row');
    if (!row) return;
    const open = button.getAttribute('aria-expanded') !== 'true';
    button.setAttribute('aria-expanded', open ? 'true' : 'false');
    row.classList.toggle('is-open', open);
});
