/**
 * The offline fallback page (resources/views/offline.blade.php). The service
 * worker shows it when a page cannot be fetched, but it is also a plain
 * address: opened while the server is reachable it should not claim "You're
 * offline". On load it checks once (offline-page-logic.js) and, if online,
 * swaps the offline text for the [data-offline-when="online"] block. Without
 * JS, or while really offline, the offline text stays. Bound per Turbo visit.
 */
import { probeServer, offlinePageMode } from './offline-page-logic';

export async function initOfflinePage() {
    const root = document.querySelector('[data-offline-page]');
    if (!root || navigator.onLine === false) return;
    const reachable = await probeServer(window.fetch.bind(window), root.dataset.probeUrl);
    // The visitor may have moved on while the check ran.
    if (!root.isConnected) return;
    const mode = offlinePageMode(navigator.onLine, reachable);
    root.querySelectorAll('[data-offline-when]').forEach((el) => {
        el.hidden = el.dataset.offlineWhen !== mode;
    });
}
