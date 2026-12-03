/**
 * The Library's Filters sheet: whether the choices changed since it opened,
 * what its primary button says, and which fields a submit leaves out (an
 * empty value means "no filter", so it stays out of the URL as before).
 * Pure; library-filters.js does the DOM.
 */

/** The form's choices as one comparable string: [[name, value], …] in form order. */
export function choicesKey(entries) {
    return JSON.stringify((entries || []).map(([k, v]) => [String(k), String(v ?? '')]));
}

/** Changed since the sheet opened? */
export function isDirty(initialKey, currentKey) {
    return initialKey !== currentKey;
}

/** "Done" while nothing changed (it only closes the sheet); "Apply" once something did. */
export function applyLabel(dirty) {
    return dirty ? 'Apply' : 'Done';
}

/** The names a submit should send: empty values dropped, each name once (the first non-empty). */
export function submittedEntries(entries) {
    const seen = new Set();
    const out = [];
    for (const [k, v] of entries || []) {
        const value = String(v ?? '');
        if (value === '' || seen.has(k)) continue;
        seen.add(k);
        out.push([k, value]);
    }
    return out;
}
