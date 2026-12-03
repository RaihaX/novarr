/**
 * Multi-select tag picker: a dropdown of checkboxes over existing tags with
 * an inline "add new tag" affordance. Checkboxes are named tags[] so they
 * submit naturally inside a form; the novel page reads them via AJAX.
 *
 * Initialised over every [data-tag-picker] on the page. The type-to-filter
 * box is shared with the Library's tag filter ([data-tag-filter], radios).
 */

/** Whether an option's text matches what was typed (case ignored, blank matches all). Pure. */
export function tagMatches(text, query) {
    const q = String(query ?? '').trim().toLowerCase();
    return q === '' || String(text ?? '').toLowerCase().includes(q);
}

/**
 * Type-to-filter: hide the .tag-picker-option rows of `options` that do not
 * match `search`. An option marked [data-tag-keep] (the Library's "All
 * tags") always stays.
 */
export function bindTagSearch(search, options) {
    if (!search || !options) return;
    search.addEventListener('input', () => {
        options.querySelectorAll('.tag-picker-option').forEach(opt => {
            opt.classList.toggle('d-none', !opt.hasAttribute?.('data-tag-keep') && !tagMatches(opt.textContent, search.value));
        });
    });
}

function initTagPicker(root) {
    const toggle = root.querySelector('.tag-picker-toggle');
    const menu = root.querySelector('.tag-picker-menu');
    const label = root.querySelector('.tag-picker-label');
    const search = root.querySelector('.tag-picker-search');
    const options = root.querySelector('.tag-picker-options');
    const newInput = root.querySelector('.tag-picker-new');
    const addBtn = root.querySelector('.tag-picker-add');
    const createUrl = root.dataset.createUrl;

    const updateLabel = () => {
        const names = [...options.querySelectorAll('input:checked')]
            .map(c => c.dataset.name);
        label.textContent = names.length ? names.join(', ') : 'Select tags…';
        label.classList.toggle('text-muted', names.length === 0);
    };

    toggle.addEventListener('click', () => menu.classList.toggle('d-none'));

    bindTagSearch(search, options);

    options.addEventListener('change', updateLabel);

    function addOption(id, name, checked = true) {
        // Reuse an existing option if the tag already appears.
        let existing = options.querySelector(`input[value="${id}"]`);
        if (existing) {
            existing.checked = checked;
        } else {
            const opt = document.createElement('label');
            opt.className = 'tag-picker-option';
            opt.innerHTML = `<input type="checkbox" name="tags[]" value="${id}" data-name=""><span></span>`;
            const input = opt.querySelector('input');
            input.dataset.name = name;
            input.checked = checked;
            opt.querySelector('span').textContent = name;
            options.appendChild(opt);
        }
        updateLabel();
    }

    async function createTag() {
        const name = (newInput.value || '').trim();
        if (!name) return;
        try {
            const response = await fetch(createUrl, {
                method: 'POST',
                headers: {
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                    'Accept': 'application/json',
                    'Content-Type': 'application/json',
                },
                body: JSON.stringify({ name }),
            });
            const data = await response.json();
            if (data.success) {
                addOption(data.id, data.name, true);
                newInput.value = '';
            } else if (window.Novarr) {
                Novarr.showToast(data.message || 'Could not add tag.', 'danger');
            }
        } catch (err) {
            if (window.Novarr) Novarr.showToast('Error: ' + err.message, 'danger');
        }
    }

    if (addBtn) addBtn.addEventListener('click', createTag);
    if (newInput) newInput.addEventListener('keydown', (e) => {
        if (e.key === 'Enter') { e.preventDefault(); createTag(); }
    });

    updateLabel();
}

let outsideClickBound = false;

/**
 * Close every open picker on a click outside it. One delegated listener for
 * the whole session: initTagPickers runs on every turbo:load, and a listener
 * per picker would pile up and keep each old page's DOM alive.
 */
function bindOutsideClick() {
    if (outsideClickBound) return;
    outsideClickBound = true;
    document.addEventListener('click', (e) => {
        document.querySelectorAll('[data-tag-picker]').forEach((root) => {
            if (!root.contains(e.target)) root.querySelector('.tag-picker-menu')?.classList.add('d-none');
        });
    });
}

export function initTagPickers(scope = document) {
    bindOutsideClick();
    scope.querySelectorAll('[data-tag-picker]').forEach(initTagPicker);
    scope.querySelectorAll('[data-tag-filter]').forEach((root) =>
        bindTagSearch(root.querySelector('.tag-picker-search'), root.querySelector('.tag-picker-options')));
}
