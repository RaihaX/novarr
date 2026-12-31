/**
 * Shared artisan-command runner used by the Commands form and the novel
 * detail page. Replaces three diverging copies of the same fetch/poll logic
 * that previously lived inline in Blade templates.
 */

import { api } from './api';
import { pollJob } from './job-poll';
import { showToast } from './toast';

/**
 * Execute an artisan command via the web runner.
 *
 * @param {Object} payload  e.g. { command: 'scrape_chapters', novel_id: 3 }
 * @param {Object} options  { background: true } queues the command and polls
 *                          until it finishes; false runs it synchronously.
 * @returns {Promise<Object>} the result payload: { success, output, error, message }
 */
export async function executeCommand(payload, { background = true } = {}) {
    const url = background ? '/commands/execute-async' : '/commands/execute';

    const { ok, status, data } = await api('POST', url, payload);
    // An error page instead of JSON: say so rather than return nothing.
    if (!ok && !Object.keys(data).length) throw new Error(`HTTP ${status}`);

    if (background && data.success && data.job_id) {
        return pollJobStatus(data.job_id);
    }

    return data;
}

/** One poll that is not answered within this counts as failed. */
const POLL_TIMEOUT_MS = 20000;
const GIVE_UP_MS = 30 * 60 * 1000;

const contactToasts = {
    onLost: () => showToast('The server is not answering. The work may still be running; still checking…', 'warning'),
    onBack: () => showToast('The server is answering again.', 'info'),
};

async function ask(url) {
    const abort = new AbortController();
    const timer = setTimeout(() => abort.abort(), POLL_TIMEOUT_MS);
    try {
        return await api('GET', url, undefined, abort.signal);
    } finally {
        clearTimeout(timer);
    }
}

/**
 * Poll a queued command until it completes. Failed polls are asked again
 * (see job-poll.js); rejects when the reader is signed out or when `timeout`
 * elapses (a job that never reports back previously left the old inline
 * implementations polling forever).
 */
export function pollJobStatus(jobId, { interval = 2000, timeout = GIVE_UP_MS } = {}) {
    return pollJob(() => ask(`/commands/status/${jobId}`), { interval, timeout, ...contactToasts });
}

/**
 * Follow a series' check, ePub build or send (GET /api/v1/novels/{id}/…,
 * answered as {[key]: {status, …}}) until its status is none of `busy`, the
 * same way. Resolves that last state.
 */
export function followState(url, key, busy, { interval = 3000, timeout = GIVE_UP_MS, signal } = {}) {
    return pollJob(() => ask(url), {
        interval,
        timeout,
        signal,
        read: (data) => (data?.[key]?.status ? { done: !busy.includes(data[key].status), result: data[key] } : null),
        ...contactToasts,
    });
}
