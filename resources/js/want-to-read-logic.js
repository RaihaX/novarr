/**
 * "Want to read" (the built-in reading list) — the pure decisions, no DOM:
 * `yarn test:js` (tests/js/want-to-read.test.js). The DOM glue is
 * resources/js/want-to-read.js; the server is App\Services\ReadingLists.
 */

/** Its name, as the server shows it (App\ReadingList::WANT_TO_READ_NAME). */
export const WANT_TO_READ = 'Want to read';

/** The call that puts a series on the list (want) or takes it off. */
export function wantRequest(novelId, want) {
    const id = Number(novelId);
    if (!Number.isInteger(id) || id <= 0) return null;
    return { method: want ? 'PUT' : 'DELETE', url: `/api/v1/novels/${id}/want-to-read` };
}

/** The toast once the change is saved (the same toast the bulk actions use). */
export function wantToast(want) {
    return want ? `Added to ${WANT_TO_READ}` : `Removed from ${WANT_TO_READ}`;
}

/** The button's visible label: it says the state, so a sighted reader sees the change. */
export function wantLabel(want) {
    return want ? `On ${WANT_TO_READ}` : WANT_TO_READ;
}

/** The button's tooltip for its state. */
export function wantTitle(want) {
    return want ? `On your ${WANT_TO_READ} list — click to remove it` : `Add to your ${WANT_TO_READ} list`;
}
