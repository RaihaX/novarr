// The Add button of a series' and an author's page (owner): <form data-want> puts a missing book
// on the wanted list without a page load. Without JS, or when the network
// fails, the form posts normally and the page comes back with the message.
import { showToast } from './toast';

const FAILED = 'Could not add it. Try again.';

// Not a data attribute: Turbo's page cache would copy it without the listener.
const bound = new WeakSet();

/** What the server renders for a book that has an open request already (series/_missing_actions.blade.php). */
function wantedLabel(text) {
    const span = document.createElement('span');
    span.className = 'series-entry-wanted';
    span.dataset.wanted = '';
    span.textContent = text || 'On the wanted list';
    return span;
}

async function add(form) {
    const button = form.querySelector('[data-want-add]');
    button.disabled = true;

    let response;
    try {
        response = await fetch(form.action, {
            method: 'POST',
            body: new FormData(form),
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin',
        });
    } catch (e) {
        form.submit();
        return;
    }

    const data = await response.json().catch(() => null);
    if (response.status === 200 && data?.state) {
        // The form and the Search link beside it.
        form.closest('.series-entry-actions').replaceWith(wantedLabel(data.label));
        showToast(data.message, 'success');
        return;
    }
    button.disabled = false;
    showToast(data?.message || FAILED, 'danger');
}

export function initSeriesWant(root = document) {
    root.querySelectorAll('form[data-want]').forEach((form) => {
        if (bound.has(form)) return;
        bound.add(form);
        form.addEventListener('submit', (event) => {
            event.preventDefault();
            add(form);
        });
    });
}
