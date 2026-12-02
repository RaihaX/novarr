/**
 * Discover's Audiobooks kind (resources/views/novels/_discover_audiobooks.blade.php,
 * ./discover-audiobooks.js): the pure decisions. No DOM: `yarn test:js`
 * (tests/js/discover-audiobooks.test.js).
 */

/** A search needs this many characters (the server's rule too). */
export const MIN_QUERY = 2;

/**
 * The URL of one page: list (bestsellers | new), category (an Audible genre
 * id, '' for all), q (a search: the list and genre do not apply), page.
 * Empty values are left out.
 */
export function listUrl(endpoint, { list = 'bestsellers', category = '', q = '', page = 1 } = {}) {
    const params = new URLSearchParams();
    const query = String(q || '').trim().replace(/\s+/g, ' ');
    if (query.length >= MIN_QUERY) {
        params.set('q', query);
    } else {
        params.set('list', list || 'bestsellers');
        if (category) params.set('category', String(category));
    }
    const n = Math.floor(Number(page) || 1);
    if (n > 1) params.set('page', String(n));
    return `${endpoint}?${params}`;
}

/** "12 h 22 min", "45 min", "3 h"; '' when unknown. */
export function runtimeLabel(minutes) {
    const m = Math.floor(Number(minutes) || 0);
    if (m <= 0) return '';
    const h = Math.floor(m / 60);
    const rest = m % 60;
    if (h === 0) return `${rest} min`;
    return rest === 0 ? `${h} h` : `${h} h ${rest} min`;
}

/** "Read by A", "Read by A and B", "Read by A, B and 3 more"; '' with none. */
export function narratorLine(narrators) {
    const names = (Array.isArray(narrators) ? narrators : []).map((n) => String(n || '').trim()).filter(Boolean);
    if (!names.length) return '';
    if (names.length === 1) return `Read by ${names[0]}`;
    if (names.length === 2) return `Read by ${names[0]} and ${names[1]}`;
    return `Read by ${names[0]}, ${names[1]} and ${names.length - 2} more`;
}

/** "12 Jan 2027" from "2027-01-12" (UTC: a calendar day, never shifted by the time zone). */
export function dayLabel(ymd) {
    const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(String(ymd || ''));
    if (!m) return '';
    const date = new Date(Date.UTC(Number(m[1]), Number(m[2]) - 1, Number(m[3])));
    return date.toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric', timeZone: 'UTC' });
}

/**
 * The card's muted line: narrator, length, and the year it came out, or
 * "Out 12 Jan 2027" when its release day is still ahead of `today`
 * ("YYYY-MM-DD", the browser's day).
 */
export function metaLine(item, today) {
    const parts = [narratorLine(item && item.narrators), runtimeLabel(item && item.runtime_min)];
    const release = item && item.release_date ? String(item.release_date) : '';
    if (release && today && release > today) parts.push(`Out ${dayLabel(release)}`);
    else if (item && item.year) parts.push(String(item.year));
    return parts.filter(Boolean).join(' · ');
}

/** "The Stormlight Archive, book 3", "The Stormlight Archive", or ''. */
export function seriesLine(item) {
    const name = item && item.series ? String(item.series).trim() : '';
    if (!name) return '';
    const index = item.series_index;
    return index !== null && index !== undefined && String(index) !== '' ? `${name}, book ${index}` : name;
}

/** Today as "YYYY-MM-DD" in the browser's time zone. */
export function todayYmd(now = new Date()) {
    const pad = (n) => String(n).padStart(2, '0');
    return `${now.getFullYear()}-${pad(now.getMonth() + 1)}-${pad(now.getDate())}`;
}

/**
 * What a card offers: open the library's audiobook (In the library),
 * nothing more when it is already asked for (Requested), else Get audiobook.
 */
export function cardAction(item) {
    if (item && item.in_library) {
        return item.audiobook_url
            ? { kind: 'open', label: 'In the library', href: item.audiobook_url }
            : { kind: 'done', label: 'In the library' };
    }
    if (item && item.requested) return { kind: 'done', label: 'Requested' };
    return { kind: 'get', label: 'Get audiobook' };
}

/**
 * The card's new flags after "Get audiobook" answered (status, data): made
 * or joined → requested; refused because it is in the library or already
 * asked for → that mark. Null when nothing changed (any other refusal:
 * the page shows its message).
 */
export function afterGet(status, data) {
    const d = data || {};
    if (status === 200 || status === 201) {
        return { requested: { status: (d.request && d.request.status) || 'pending', by_me: true } };
    }
    if (status === 409 && d.code === 'in_library') {
        return { in_library: true, audiobook_url: d.audiobook_url || null };
    }
    if (status === 409 && d.code === 'already_requested') {
        return { requested: { status: d.status || 'pending', by_me: Boolean(d.by_me) } };
    }
    return null;
}

/** Items not shown yet (by ASIN: a title can move between pages of a chart); `seen` grows. */
export function freshItems(items, seen) {
    const out = [];
    for (const item of Array.isArray(items) ? items : []) {
        const key = item && item.asin ? String(item.asin) : '';
        if (!key || seen.has(key)) continue;
        seen.add(key);
        out.push(item);
    }
    return out;
}

/**
 * The status line once a page is shown: what is listed and how many
 * ("Bestsellers in Romance: 30 audiobooks", "12 audiobooks for “dune”").
 * `left` counts the products dropped so far (podcasts, other languages).
 */
export function statusLine({ count = 0, q = '', listName = '', genreName = '', left = 0 } = {}) {
    const n = Number(count) || 0;
    const books = `${n} audiobook${n === 1 ? '' : 's'}`;
    let base;
    if (q) {
        base = n === 0 ? `No audiobooks for “${q}”` : `${books} for “${q}”`;
    } else {
        const what = `${listName || 'This list'}${genreName ? ` in ${genreName}` : ''}`;
        base = n === 0 ? `${what}: nothing right now` : `${what}: ${books}`;
    }
    const dropped = Number(left) || 0;
    return dropped > 0 ? `${base} (${dropped} in another language or podcasts left out)` : base;
}
