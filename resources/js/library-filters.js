/**
 * The Library's Filters sheet ([data-lib-filters], novels/index; the
 * Audiobooks page's too, audiobooks/index): the sheet itself opens and
 * closes through modal.js (data-sheet-open). Here: the primary button reads
 * "Done" until a choice changes, then "Apply"; "Done" only closes the
 * sheet, and applying leaves empty fields out of the URL. Without this script the form still submits as a plain GET.
 * Decisions in ./library-filters-logic.js. Bound per Turbo visit.
 */
import { choicesKey, isDirty, applyLabel, submittedEntries } from './library-filters-logic';

let controller = null;

export function teardownLibraryFilters() {
    controller?.abort();
    controller = null;
}

export function initLibraryFilters() {
    teardownLibraryFilters();
    const form = document.querySelector('[data-lib-filters]');
    if (!form) return;
    controller = new AbortController();
    const { signal } = controller;

    const apply = form.querySelector('[data-filter-apply]');
    const sheet = form.closest('.nv-sheet');
    const current = () => choicesKey([...new FormData(form).entries()]);
    let initial = current();

    const paint = () => {
        if (apply) apply.textContent = applyLabel(isDirty(initial, current()));
    };

    // Each opening starts from what the page shows.
    sheet?.addEventListener('nv:sheet-open', () => {
        form.reset();
        form.querySelectorAll('.tag-picker-search').forEach((search) => search.dispatchEvent(new Event('input')));
        initial = current();
        paint();
    }, { signal });
    form.addEventListener('change', paint, { signal });

    form.addEventListener('submit', (e) => {
        e.preventDefault();
        if (!isDirty(initial, current())) {
            window.Novarr?.closeSheet?.(sheet);
            return;
        }
        const query = new URLSearchParams(submittedEntries([...new FormData(form).entries()]));
        const url = `${form.action}${query.toString() ? `?${query}` : ''}`;
        window.Novarr?.closeSheet?.(sheet);
        if (window.Turbo) window.Turbo.visit(url);
        else window.location.assign(url);
    }, { signal });

    paint();
}
