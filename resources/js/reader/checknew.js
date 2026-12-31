// "Check for new chapters" from inside the reader (the Next block when the
// next chapter is not downloaded yet, and the empty-chapter state). The same
// mechanism as the series page's reader button (novels/show.blade.php): POST
// /api/v1/novels/{id}/check starts the background check (the web session
// signs the call in), then GET is polled until it settles.

import { api, messageOf } from '../api.js';

export function initCheckNew(ctx) {
    const { signal } = ctx;
    const buttons = [...document.querySelectorAll('[data-check-novel]')];
    if (!buttons.length) return;
    let running = false;

    function setBusy(busy) {
        buttons.forEach((btn) => {
            btn.disabled = busy;
            btn.classList.toggle('is-busy', busy);
            const label = btn.querySelector('.check-label');
            if (label) label.textContent = busy ? 'Checking…' : 'Check for new chapters';
        });
    }

    async function run(novelId) {
        if (running) return;
        running = true;
        setBusy(true);
        const N = window.Novarr;
        const url = `/api/v1/novels/${novelId}/check`;
        try {
            const res = await api('POST', url);
            if (!res.ok) throw new Error(messageOf(res, 'Could not start the check'));
            let check = res.data.check || {};
            if (signal.aborted) return;   // left the page; the check carries on server-side
            if (check.status === 'running') check = await N.followState(url, 'check', ['running'], { signal });
            if (check.status === 'done') {
                // The next chapter may be downloaded now; a reader page is
                // never reloaded by itself, so the toast offers it.
                N?.softRefresh?.(0, { message: check.message || 'Checked for new chapters.' });
            } else {
                N?.showToast(check.message || 'The check did not finish. Try again later.', 'danger');
            }
        } catch (err) {
            if (!signal.aborted) {
                N?.showToast(navigator.onLine === false ? 'Checking for new chapters needs a connection.' : err.message, 'danger');
            }
        } finally {
            running = false;
            if (!signal.aborted) setBusy(false);
        }
    }

    buttons.forEach((btn) => btn.addEventListener('click', () => run(btn.dataset.checkNovel), { signal }));
}
