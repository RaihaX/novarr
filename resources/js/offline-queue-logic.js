/**
 * The offline write queue's rules (offline.js): when it is sent by itself,
 * when a replay stops, and what the reader is told about a queued write.
 */

/** After a replay the server could not take, automatic attempts wait this long. */
export const STALL_WAIT_MS = 30 * 1000;

/** The device just got its connection back: no reason to wait. */
const BYPASS_WAIT = new Set(['online']);

/**
 * Should an automatic replay start now?
 *
 * @param {object} o
 * @param {'load'|'visible'|'write'|'online'} o.trigger  a page load or Turbo visit, the page
 *   shown again, a write that just got through, or the connection coming back
 * @param {boolean} o.running         a replay is already under way
 * @param {number} o.size             this reader's queued writes
 * @param {number|null} o.stalledAt   when the last replay stopped on a passing failure, null if it did not
 * @param {number} o.now
 */
export function shouldFlush({ trigger, running, size, stalledAt, now }) {
    if (running || !(size > 0)) return false;
    if (stalledAt === null || BYPASS_WAIT.has(trigger)) return true;
    // A clock set back since the stall must not hold the queue for longer.
    return now < stalledAt || now - stalledAt >= STALL_WAIT_MS;
}

/** This many passing failures in a row mean the server itself is failing. */
export const MAX_FAILURES_IN_A_ROW = 2;

/**
 * One replay's progress through the queue: tell it how each request went, and
 * it says whether to go on. A single write the server keeps failing on is
 * stepped over, so it cannot hold up the ones behind it.
 */
export function createReplayRun() {
    let inARow = 0;
    let answered = false; // did the server deal with any request?
    let stopped = false;
    return {
        /**
         * @param {'done'|'retry'|'network'|'signed-out'} outcome  done: delivered or refused
         *   for good; retry: a passing error status; network: no answer at all
         * @returns {boolean} go on with the next item?
         */
        next(outcome) {
            if (outcome === 'signed-out') return false;
            if (outcome === 'done') {
                inARow = 0;
                answered = true;
                return true;
            }
            inARow += 1;
            stopped = outcome === 'network' || inARow >= MAX_FAILURES_IN_A_ROW;
            return !stopped;
        },
        /**
         * Should the next automatic replay wait? Yes when this one stopped on
         * failures, or when all it met was a failure (a queue of one while
         * the server is down); not when a write was stepped over.
         */
        stalled: () => stopped || (inARow > 0 && !answered),
    };
}

/** Why a write was queued instead of delivered (queuedFetch's `reason`). */
export const QUEUED_OFFLINE = 'offline';
export const QUEUED_SIGNED_OUT = 'signed-out';
export const QUEUED_SERVER = 'server';

/** What to tell the reader about a queued write; `offlineText` is the caller's wording when it was not the server. */
export function queuedMessage(reason, offlineText = 'Saved offline — will sync when you reconnect.') {
    return reason === QUEUED_SERVER
        ? 'Saved on this device. It will sync when the server answers again.'
        : offlineText;
}

/**
 * The text for a write refused with HTTP `status`: the server's own message
 * when its JSON reply has one (a validation error), else the status.
 * Laravel's "No query results for model [App\...]" is not for readers.
 */
export function refusalMessage(status, data) {
    const message = typeof data?.message === 'string' ? data.message.trim() : '';
    return message && !message.startsWith('No query results for model') ? message : 'HTTP ' + status;
}
