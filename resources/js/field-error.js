/**
 * A field's validation error for forms checked in the browser (dialogs,
 * the category name forms): the same markup and attributes as the server's
 * <x-field-error> and @invalid (App\Support\FieldErrors). The field gets
 * is-invalid, aria-invalid and aria-describedby pointing at its message,
 * which sits directly under it in an .invalid-feedback line with the id
 * "<input id>-error". The pure parts are tested in tests/js/field-error.test.js.
 */

/** The id of a field's message: its input's id + "-error" (FieldErrors::id()). */
export const fieldErrorId = (inputId) => `${inputId}-error`;

/**
 * aria-describedby with the message's id added (on) or taken out, the ids
 * it already points at (help text, a counter) kept first, as @invalid does.
 */
export function describedBy(current, errorId, on) {
    const ids = String(current || '').split(/\s+/).filter((id) => id && id !== errorId);
    if (on) ids.push(errorId);
    return ids.join(' ');
}

/**
 * The field a JSON 422 answer names, among the names the form shows
 * ({message, errors: {field: [messages]}}): {name, message} or null.
 */
export function fieldErrorFrom(data, names) {
    const errors = data && typeof data.errors === 'object' && data.errors ? data.errors : null;
    if (!errors) return null;
    for (const name of Object.keys(errors)) {
        const messages = Array.isArray(errors[name]) ? errors[name] : [errors[name]];
        if (names.includes(name) && typeof messages[0] === 'string' && messages[0]) {
            return { name, message: messages[0] };
        }
    }
    return null;
}

/**
 * Show a message under a field (browser only). `after`: the element the
 * message follows when the field sits in a row with its button (the row);
 * `link`: {label, href} appended to the message.
 */
export function showFieldError(input, message, { after = input, link = null } = {}) {
    if (!input) return;
    if (!message) { clearFieldError(input); return; }
    const id = fieldErrorId(input.id);
    let box = document.getElementById(id);
    if (!box) {
        box = document.createElement('div');
        box.id = id;
        box.className = 'invalid-feedback d-block';
        // Painted after the page loaded: announced (the server's own
        // messages are announced by the summary taking the focus).
        box.setAttribute('role', 'alert');
        after.after(box);
    }
    box.textContent = message;
    if (link && link.href) {
        const a = document.createElement('a');
        a.href = link.href;
        a.textContent = link.label;
        box.append(' ', a);
    }
    input.classList.add('is-invalid');
    input.setAttribute('aria-invalid', 'true');
    input.setAttribute('aria-describedby', describedBy(input.getAttribute('aria-describedby'), id, true));
}

/** Take a field's message away and its error attributes with it (browser only). */
export function clearFieldError(input) {
    if (!input) return;
    const id = fieldErrorId(input.id);
    document.getElementById(id)?.remove();
    input.classList.remove('is-invalid');
    input.removeAttribute('aria-invalid');
    const rest = describedBy(input.getAttribute('aria-describedby'), id, false);
    if (rest) input.setAttribute('aria-describedby', rest);
    else input.removeAttribute('aria-describedby');
}
