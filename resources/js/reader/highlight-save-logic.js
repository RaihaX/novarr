import { queuedMessage } from '../offline-queue-logic.js';

/**
 * Save a highlight through `send` (window.Novarr.queuedFetch: the server's
 * JSON, or { success, queued, reason } when the write was parked for later). Never
 * rejects. `kept` says the highlight is safe, on the server or in the queue;
 * without it the caller must leave the typed note where it is.
 *
 * @returns {Promise<{kept: boolean, id: number|null, text: string, type: string}>}
 */
export async function saveHighlight(payload, send) {
    let data;
    try {
        data = await send(payload);
    } catch (err) {
        // The server's own words when it gave any (a validation message).
        const said = err.status && err.message !== 'HTTP ' + err.status;
        return { kept: false, id: null, text: said ? err.message : 'Could not save the highlight: ' + err.message, type: 'danger' };
    }
    if (!data?.success) {
        return { kept: false, id: null, text: data?.message || 'Could not save the highlight.', type: 'danger' };
    }
    // Queued: no id until it has synced.
    return data.queued
        ? { kept: true, id: null, text: queuedMessage(data.reason, 'Highlight saved offline — it syncs when you reconnect.'), type: 'info' }
        : { kept: true, id: data.id ?? null, text: 'Highlight saved — find it under Highlights.', type: 'success' };
}
