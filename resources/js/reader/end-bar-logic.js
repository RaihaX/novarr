// Continuous reading's end bars — the pure decision, no DOM:
// `yarn test:js` (tests/js/end-bar-logic.test.js). The DOM glue is
// continuous.js (showing them) and readstate.js (their read toggles).
//
// Every chapter the reader has loaded has a slim "End of chapter N" bar with
// its read control. It shows once another chapter follows it on the page;
// the last loaded chapter shows none, as the full footer (Previous, Mark
// read & continue, Next) sits right under it.

/** Ids (as strings) of the loaded chapters whose end bar shows: all but the last. */
export function endBarIds(sections) {
    if (!Array.isArray(sections)) return [];
    return sections.slice(0, -1).map((s) => String(s.id));
}
