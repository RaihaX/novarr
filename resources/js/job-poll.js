/**
 * Following background work until it is done (used by ./commands.js). One
 * poll at a time, the next one only after the last was answered. A poll that
 * fails (network, a 5xx, no JSON) says nothing about the work, which runs
 * on the server: it is asked again, less and less often. After a few in a
 * row the reader is told, once, and polling goes on until the server answers
 * again or the time is up.
 */

/** Failed polls in a row before the reader is told. */
export const TELL_AFTER = 4;
/** The longest wait between two polls while they fail. */
export const MAX_WAIT_MS = 30000;

/** Answers that asking again does not change (signed out, not allowed, no such page). */
const FINAL = {
    401: 'You are signed out. It may still be running: sign in again to see the result.',
    403: 'You are not allowed to see how this is going.',
    404: 'The server no longer knows this page’s request. Reload the page.',
};

/** Wait before the next poll after `failures` failed ones in a row: the interval, doubled each time. */
export function pollWait(failures, interval) {
    return Math.max(interval, Math.min(MAX_WAIT_MS, interval * 2 ** failures));
}

/** A command's answer: {done, result}, or null when it is not one. */
function readCommand(data) {
    if (data?.status === 'completed') return { done: true, result: data.result };
    return data?.status === 'running' ? { done: false } : null;
}

const wait = (ms) => new Promise((r) => { setTimeout(r, ms); });

/**
 * @param {() => Promise<{status: number, data: any}>} ask  one poll; may throw
 * @param {{interval: number, timeout: number, read?: (data: any) => ({done: boolean, result?: any}|null),
 *          signal?: AbortSignal, onLost?: () => void, onBack?: () => void,
 *          sleep?: (ms: number) => Promise<void>, now?: () => number}} options
 *        `read` says what an answer means (default: a command's); null counts as a failed poll.
 *        Aborting `signal` ends it (rejects) without another poll or word.
 *        `onLost` runs once when polls keep failing, `onBack` when the server answers after that.
 * @returns {Promise<Object>} the result; rejects with a message for the reader
 */
export async function pollJob(ask, { interval, timeout, read = readCommand, signal, onLost, onBack, sleep = wait, now = Date.now }) {
    const deadline = now() + timeout;
    let failures = 0;

    for (;;) {
        await sleep(pollWait(failures, interval));
        signal?.throwIfAborted();

        // Read before asking: a device that slept past the deadline still asks once.
        const last = now() > deadline;
        let answer = null;
        try { answer = await ask(); } catch { /* a failed poll, counted below */ }
        signal?.throwIfAborted();

        if (answer && FINAL[answer.status]) throw new Error(FINAL[answer.status]);

        const state = answer && answer.status >= 200 && answer.status < 300 ? read(answer.data) : null;
        if (state) {
            if (failures >= TELL_AFTER) onBack?.();
            failures = 0;
            if (state.done) return state.result;
        } else {
            failures++;
            if (failures === TELL_AFTER) onLost?.();
        }

        if (last) {
            throw new Error(failures > 0
                ? 'The server could not be reached, so the result is not known. It may still have finished.'
                : 'Timed out waiting for it to finish.');
        }
    }
}
