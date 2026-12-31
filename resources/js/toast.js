/**
 * Minimal Bootstrap toast helper — replaces native alert() calls.
 */
import { Toast } from 'bootstrap';

function container() {
    let el = document.getElementById('novarr-toasts');

    if (!el) {
        el = document.createElement('div');
        el.id = 'novarr-toasts';
        el.className = 'toast-container position-fixed bottom-0 end-0 p-3';
        document.body.appendChild(el);
    }

    return el;
}

/**
 * @param {string} message
 * @param {'success'|'danger'|'warning'|'info'} type
 * @param {{action?: {label: string, onClick: () => void}}} [opts]  a button in
 *        the toast, which then stays until it is used or closed; a newer toast
 *        with the same button replaces it.
 */
export function showToast(message, type = 'info', { action } = {}) {
    const toast = document.createElement('div');
    toast.className = `toast align-items-center text-bg-${type} border-0`;
    toast.setAttribute('role', 'alert');
    toast.setAttribute('aria-live', type === 'danger' ? 'assertive' : 'polite');
    toast.setAttribute('aria-atomic', 'true');
    toast.innerHTML = `
        <div class="d-flex">
            <div class="toast-body"></div>
            ${action ? '<button type="button" class="btn btn-sm btn-ghost my-auto ms-auto flex-shrink-0" data-toast-action></button>' : ''}
            <button type="button" class="btn-close btn-close-white me-2 m-auto" data-bs-dismiss="toast" aria-label="Close"></button>
        </div>`;
    toast.querySelector('.toast-body').textContent = message;

    if (action) {
        document.querySelectorAll('#novarr-toasts [data-toast-action]').forEach((b) => {
            if (b.textContent === action.label) b.closest('.toast').remove();
        });
        const button = toast.querySelector('[data-toast-action]');
        button.textContent = action.label;
        button.addEventListener('click', () => {
            toast.remove();
            action.onClick();
        });
    }

    container().appendChild(toast);
    toast.addEventListener('hidden.bs.toast', () => toast.remove());

    new Toast(toast, { delay: 5000, autohide: !action }).show();
}
