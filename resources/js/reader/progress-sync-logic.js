/**
 * Which reading position the server last got, so small moves are not sent
 * again (progress.js). A position that only reached the offline queue is not
 * one of them: parked() forgets it, and the next save goes out as usual.
 */
export function createSyncTracker() {
    let last = null;
    return {
        /** Is `pct` far enough from the last one sent for this chapter? */
        due: (id, pct) => !(last && last.id === id && Math.abs(last.pct - pct) < 5 && pct < 98),
        /** Note a position as sent; returns the note, for parked(). */
        sent(id, pct) {
            last = { id, pct };
            return last;
        },
        /** That send was queued instead. A newer send since then stands. */
        parked(note) {
            if (last === note) last = null;
        },
    };
}
