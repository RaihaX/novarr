/**
 * Reading state kept in this browser (places, last writes, answered prompts,
 * recent picks), per reader: two people sharing a tablet must not open a book
 * at each other's place. Keys carry the reader's id from
 * <meta name="novarr-reader"> (layouts/app.blade.php); a page without it
 * keeps the plain keys.
 *
 * Only for reading state. Settings of the device (theme, fonts, layout,
 * speed, the device's id) stay shared and use localStorage directly.
 */

/** The page's reader id, or null (no meta tag, or no page at all). */
export function pageReaderId(doc = globalThis.document) {
    if (!doc || typeof doc.querySelector !== 'function') return null;
    return doc.querySelector('meta[name="novarr-reader"]')?.getAttribute('content') || null;
}

/** The key `reader` keeps `key` under; the plain key when there is no reader. */
export function readerKey(key, reader) {
    return reader === null || reader === undefined || reader === '' ? key : `${key}:r${reader}`;
}

/**
 * `storage` (a Storage) seen by one reader: getItem / setItem / removeItem
 * on the plain keys, kept under the reader's own.
 *
 * Values saved before keys were per reader belong to whoever reads them
 * first: getItem() moves such a value to that reader's key and deletes the
 * plain one, so the next reader does not inherit it. Writing or removing
 * drops the plain one too, or a later read would bring the old value back.
 *
 * Make one when the page mounts and keep it: on a Turbo visit the new page's
 * meta tag is already in place while the old page is still saving its last
 * place (signing out is such a visit). Null storage (blocked) stays null.
 */
export function readerStorage(storage, reader = pageReaderId()) {
    if (!storage || readerKey('', reader) === '') return storage ?? null;
    const own = (key) => readerKey(key, reader);
    return {
        getItem(key) {
            const mine = storage.getItem(own(key));
            if (mine !== null) return mine;
            const old = storage.getItem(key);
            if (old === null) return null;
            try {
                storage.setItem(own(key), old);
                storage.removeItem(key);
            } catch (e) {
                // Storage full: the old value stays where it is.
            }
            return old;
        },
        setItem(key, value) {
            storage.setItem(own(key), value);
            storage.removeItem(key);
        },
        removeItem(key) {
            storage.removeItem(own(key));
            storage.removeItem(key);
        },
    };
}
