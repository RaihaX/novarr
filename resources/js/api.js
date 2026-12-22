/**
 * JSON API calls from the web UI's pages with the web session (its own
 * /api/v1 calls: App\Http\Middleware\ApiSession / IdentifyReader sign them
 * in; the CSRF token comes from the layout's meta tag).
 *
 * A tab left open longer than the session keeps an old CSRF token, and its
 * next write is answered 419. The token is then fetched again once
 * (GET /csrf-token), put in the meta tag, and the write is sent again.
 */

const TOKEN_URL = '/csrf-token';
/** "Page expired": the CSRF token does not match the session. */
const TOKEN_EXPIRED = 419;

const tokenMeta = () => document.querySelector('meta[name="csrf-token"]');
const currentToken = () => tokenMeta()?.content || '';

let refreshing = null;

async function fetchToken() {
    try {
        const res = await fetch(TOKEN_URL, {
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin',
            cache: 'no-store',
        });
        if (!res.ok) return false;
        const { token, reader } = await res.json();
        const meta = tokenMeta();
        if (!token || !meta) return false;
        // Someone else signed in on this browser since the page was opened:
        // its writes are the first reader's and must not be sent as theirs.
        const pageReader = document.querySelector('meta[name="novarr-reader"]')?.content;
        if (pageReader && String(reader) !== String(pageReader)) return false;
        meta.content = token;
        return true;
    } catch (e) {
        return false;
    }
}

/** Fetch a fresh token into the page; calls at the same time share one request. Resolves whether it worked. */
function refreshToken() {
    refreshing ??= fetchToken().finally(() => { refreshing = null; });
    return refreshing;
}

/** JSON API call with the session cookie: {ok, status, data, headers}. Throws only on network errors / abort. */
export async function api(method, url, body, signal, extraHeaders = {}) {
    const send = (token) => {
        const headers = {
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-CSRF-TOKEN': token,
            ...extraHeaders,
        };
        const init = { method, headers, credentials: 'same-origin', signal };
        if (body !== undefined) {
            headers['Content-Type'] = 'application/json';
            init.body = JSON.stringify(body);
        }
        return fetch(url, init);
    };

    const token = currentToken();
    let res = await send(token);
    // Another call may have refreshed the token while this one was out.
    if (res.status === TOKEN_EXPIRED && (currentToken() !== token || await refreshToken())) {
        res = await send(currentToken());
    }
    const data = res.status === 204 ? {} : await res.json().catch(() => ({}));
    return { ok: res.ok, status: res.status, data, headers: res.headers };
}

/** The API's message, or a fallback naming the status. */
export function messageOf(r, fallback) {
    return (r && r.data && typeof r.data.message === 'string' && r.data.message) || `${fallback} (${r ? r.status : 'network'}).`;
}

/** A readable line for a failed fetch (offline, or the error's own message). */
export function networkMessage(err, fallback) {
    if (typeof navigator !== 'undefined' && navigator.onLine === false) return 'You are offline. Try again when you have a connection.';
    return err && err.message ? `${fallback}: ${err.message}` : fallback;
}
