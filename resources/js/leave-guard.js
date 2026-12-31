/**
 * Asking before a page that is still sending files is left. The browser asks
 * on a real page load (beforeunload); an in-app link is a Turbo visit, which
 * does not fire it, so that one is asked here. Used by the audiobook and the
 * comic uploads, and by softRefresh (./soft-refresh.js), which must not stop
 * an upload by itself.
 *
 * Turbo announces no visit for the Back button (turbo:before-visit is not
 * fired for a history visit), so that one still leaves without asking.
 */

const guards = new Set();

/** Whether any upload on this page is sending. */
export function uploadRunning() {
    return [...guards].some((g) => g.sending());
}

/**
 * @param {{sending: () => boolean, message: string, onLeave?: () => void}} guard
 *        `onLeave` runs when the reader chose to leave by an in-app link.
 * @returns {() => void} stop asking
 */
export function guardLeaving({ sending, message, onLeave }) {
    const guard = { sending };
    const beforeUnload = (e) => {
        if (!sending()) return undefined;
        e.preventDefault();
        e.returnValue = '';
        return '';
    };
    const beforeVisit = (e) => {
        if (e.defaultPrevented || !sending()) return;
        if (window.confirm(message)) onLeave?.();
        else e.preventDefault();
    };
    guards.add(guard);
    window.addEventListener('beforeunload', beforeUnload);
    document.addEventListener('turbo:before-visit', beforeVisit);

    return () => {
        guards.delete(guard);
        window.removeEventListener('beforeunload', beforeUnload);
        document.removeEventListener('turbo:before-visit', beforeVisit);
    };
}
