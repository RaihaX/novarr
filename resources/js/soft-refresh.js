/**
 * Refreshing the current page after background work, keeping the scroll
 * position: a drop-in replacement for location.reload() on long pages (novel
 * chapter tables). The work can take half an hour, so by then the reader may
 * be on another page, or in the middle of something a reload would end. The
 * page then stays as it is, and a toast offers the refresh instead.
 */

/** Inputs nobody types into: their value is no typed text. */
const NOT_TYPED = new Set(['hidden', 'checkbox', 'radio', 'file', 'button', 'submit', 'reset', 'image', 'range', 'color']);

export const REFRESH_MESSAGE = 'Finished. Refresh to see the changes.';

/** Whether an <audio> on the page is on (also while it buffers). */
export function audioPlaying(doc) {
    return [...doc.querySelectorAll('audio')].some((a) => !a.paused && !a.ended);
}

/** Whether a field holds text the page did not come with. */
export function hasTypedText(doc) {
    return [...doc.querySelectorAll('input, textarea')].some((f) => !f.disabled && !f.readOnly
        && !NOT_TYPED.has(f.type) && f.value !== f.defaultValue);
}

/**
 * The rule: reload by itself only on the page the work was started from, and
 * only when that page is not a reader and has no playing audio, no running
 * upload and no typed text. `asked`: the reload is what the reader pressed the
 * button for (a chapter downloaded from its own page), so a reader page may too.
 */
export function mayReload({ from, here, reader, asked = false, uploading, playing, typed }) {
    return from === here && (!reader || asked) && !uploading && !playing && !typed;
}

/**
 * softRefresh(delay, {from, message, asked}): `from` is the path the work was
 * started on (default: the page on screen at the call), `message` the toast's
 * text when the page is not reloaded, `asked` as in mayReload.
 */
export function createSoftRefresh({ showToast, uploadRunning, isReaderPage }) {
    function reload() {
        sessionStorage.setItem('novarr_restore_scroll', String(Math.round(window.scrollY)));
        if (window.Turbo) window.Turbo.visit(window.location.href, { action: 'replace' });
        else window.location.reload();
    }

    return function softRefresh(delay = 0, { from = window.location.pathname, message = REFRESH_MESSAGE, asked = false } = {}) {
        setTimeout(() => {
            if (mayReload({
                from,
                here: window.location.pathname,
                reader: isReaderPage(),
                asked,
                uploading: uploadRunning(),
                playing: audioPlaying(document),
                typed: hasTypedText(document),
            })) {
                reload();
                return;
            }
            showToast(message, 'info', { action: { label: 'Refresh', onClick: reload } });
        }, delay);
    };
}
