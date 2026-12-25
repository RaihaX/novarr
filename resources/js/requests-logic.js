/**
 * Reader requests page (resources/views/requests/index.blade.php) — the pure
 * decisions, no DOM: `yarn test:js` (tests/js/requests.test.js). The DOM glue
 * is resources/js/requests.js.
 *
 * Shapes are the JSON API's (App\Http\Controllers\Api\V1\RequestPresenter):
 * a search result {title, sources, in_library, novel_id, requested, and for
 * a book audiobook: {in_library, audiobook_id, requested}}, a request
 * {status, medium (… | audiobook), decline_reason, novel_id, audiobook_id,
 * candidates, also_wanted_by, mine, followers, release_date, unreleased,
 * release_date_by_owner, …}, an admin-view candidate
 * {index, source_name, reason, chapters_available, highest_chapter, gaps,
 * updated_at, error}.
 */

// The tab URL rule is shared with Manage audiobooks.
import { tabUrlFor } from './page-tabs-logic.js';

/** How long before the searching line says sources are slow. */
export const SLOW_AFTER_MS = 10_000;

/** Poll interval of a running search. */
export const POLL_MS = 1500;

/** Retry-After when the header is missing or unreadable. */
export const DEFAULT_RETRY_SECONDS = 5;

/** Longest wait honoured from a Retry-After (a rate limit can say minutes). */
export const MAX_RETRY_SECONDS = 15 * 60;

/** Statuses of someone else's request a reader can still join ("Me too"). */
export const JOINABLE_STATUSES = ['pending', 'approved'];

/**
 * The one action a search result card offers.
 *   request          "Request" (opens the note dialog)
 *   open             "In library — Open" (links to the series)
 *   requested_by_me  "Requested by you" (disabled; asked or joined)
 *   join             "Me too" (someone else asked; joins their request)
 *   requested        "Requested" (disabled; someone else asked, too late to join)
 */
export function resultAction(result) {
    if (result && result.in_library && result.novel_id) {
        return { kind: 'open', label: 'In library — Open', href: `/novels/${result.novel_id}`, disabled: false };
    }
    if (result && result.in_library) {
        return { kind: 'requested', label: 'In library', href: null, disabled: true };
    }
    const requested = result && result.requested;
    if (requested) {
        if (requested.by_me) return { kind: 'requested_by_me', label: 'Requested by you', href: null, disabled: true };
        if (JOINABLE_STATUSES.includes(requested.status)) return { kind: 'join', label: 'Me too', href: null, disabled: false };
        return { kind: 'requested', label: 'Requested', href: null, disabled: true };
    }
    return { kind: 'request', label: 'Request', href: null, disabled: false };
}

/** Did the caller only join this request (someone else made it)? */
export function isFollower(request) {
    return Boolean(request) && request.mine === 'follower';
}

/**
 * The action a row of My requests offers besides Open: 'leave' for a
 * request the reader joined, 'cancel' for their own pending one, null.
 */
export function mineAction(request) {
    if (!request || !request.can_cancel) return null;
    if (isFollower(request)) return 'leave';
    return request.status === 'pending' ? 'cancel' : null;
}

/**
 * "Also wanted by Ana, Ben" (admin review: names) or "Also wanted by 2
 * readers" (names: false, or no names given); '' when nobody joined.
 */
export function alsoWantedLine(request, { names = true } = {}) {
    if (!request) return '';
    const list = Array.isArray(request.followers) ? request.followers : [];
    const count = Math.max(Number(request.also_wanted_by) || 0, list.length);
    if (count <= 0) return '';
    const shown = names ? list.map((f) => String((f && f.name) || '').trim()).filter(Boolean) : [];
    if (shown.length) {
        const more = count - shown.length;
        return `Also wanted by ${shown.join(', ')}${more > 0 ? ` +${more}` : ''}`;
    }
    return `Also wanted by ${count} reader${count === 1 ? '' : 's'}`;
}

/**
 * The search result's `requested` after the reader leaves / cancels a
 * request of the same work: still requested by someone else when others
 * want it (a follower left, or the request went to the next follower).
 */
export function requestedAfterLeaving(request) {
    if (!request) return null;
    const others = isFollower(request) || (Number(request.also_wanted_by) || 0) > 0;
    return others ? { status: request.status, by_me: false } : null;
}

/** "On MangaDex, MangaSee +2" — the first `max` distinct source names. */
export function sourceLine(sources, max = 2) {
    const names = [];
    for (const s of sources || []) {
        const name = String((s && (s.source_name || s.source)) || (typeof s === 'string' ? s : '')).trim();
        if (name !== '' && !names.includes(name)) names.push(name);
    }
    if (!names.length) return '';
    const shown = names.slice(0, max).join(', ');
    const more = names.length - max;
    return `On ${shown}${more > 0 ? ` +${more}` : ''}`;
}

/** "Couldn't reach: X, Y." for the sources a search skipped; '' for none. */
export function skippedLine(skipped) {
    const names = [...new Set((skipped || []).map((s) => String((s && (s.source_name || s.source)) || '').trim()).filter(Boolean))];
    return names.length ? `Couldn’t reach: ${names.join(', ')}.` : '';
}

/** The searching line: "Searching 7 sources…", then the slow note after SLOW_AFTER_MS. */
export function searchingLine(sourceCount, elapsedMs) {
    if (elapsedMs >= SLOW_AFTER_MS) return 'Still searching — some sources are slow';
    const n = Number(sourceCount);
    if (Number.isFinite(n) && n > 0) return `Searching ${n} source${n === 1 ? '' : 's'}…`;
    return 'Searching…';
}

/**
 * A request's status for people: {label, tone, detail}. tone is the badge
 * class suffix (badge-pending, badge-accent, badge-success, badge-danger).
 */
export function statusLabel(request) {
    const status = request && request.status;
    switch (status) {
        case 'pending':
            return { label: 'Pending', tone: 'pending', detail: '' };
        case 'approved':
            return { label: 'Approved — downloading', tone: 'accent', detail: '' };
        case 'available':
            return { label: 'Available', tone: 'success', detail: '' };
        case 'declined': {
            const reason = String((request && request.decline_reason) || '').trim();
            return { label: 'Declined', tone: 'danger', detail: reason };
        }
        default:
            return { label: String(status || 'Unknown'), tone: 'muted', detail: '' };
    }
}

/**
 * "3 of 5 pending requests used" (requests the reader only joined, and
 * those under Coming soon, do not count: the server's own count); '' when
 * there is no limit (the admin).
 */
export function pendingUsedLine(requests, limit) {
    if (limit === null || limit === undefined) return '';
    // Uploaded books have their own limit: only title requests count here.
    const used = (requests || []).filter((r) => r && r.status === 'pending' && !isFollower(r) && r.medium !== 'book' && !isComingSoon(r)).length;
    return `${used} of ${limit} pending request${limit === 1 ? '' : 's'} used`;
}

/**
 * The admin's shortlist, best first: the server's order, but candidates with
 * an `error` (the source did not answer) last. Stable.
 */
export function orderCandidates(candidates) {
    const list = Array.isArray(candidates) ? candidates.filter((c) => c && typeof c === 'object') : [];
    return [...list.filter((c) => !c.error), ...list.filter((c) => c.error)];
}

/** The candidate preselected: the first that can be chosen (no error); null when none. */
export function defaultCandidate(candidates) {
    const first = orderCandidates(candidates).find((c) => !c.error);
    return first ? Number(first.index) : null;
}

/** Is a candidate selectable? Errored candidates are shown but not choosable. */
export function selectable(candidate) {
    return Boolean(candidate) && !candidate.error;
}

/**
 * The muted detail line of a candidate: "184 chapters · up to ch. 190 ·
 * 3 gaps · updated 2 days ago". Missing parts are left out.
 */
export function candidateDetail(c, now = Date.now()) {
    if (!c) return '';
    const parts = [];
    if (c.chapters_available !== null && c.chapters_available !== undefined) {
        const n = Number(c.chapters_available);
        parts.push(`${n.toLocaleString('en')} chapter${n === 1 ? '' : 's'}`);
    } else if (c.chapters !== null && c.chapters !== undefined) {
        const n = Number(c.chapters);
        parts.push(`${n.toLocaleString('en')} chapter${n === 1 ? '' : 's'}`);
    }
    if (c.highest_chapter !== null && c.highest_chapter !== undefined && c.highest_chapter !== '') {
        parts.push(`up to ch. ${c.highest_chapter}`);
    }
    if (c.gaps !== null && c.gaps !== undefined) {
        const g = Number(c.gaps);
        parts.push(g === 0 ? 'no gaps' : `${g} gap${g === 1 ? '' : 's'}`);
    }
    if (c.updated_at) {
        const ago = relativeTime(c.updated_at, now);
        if (ago) parts.push(`updated ${ago}`);
    }
    return parts.join(' · ');
}

/**
 * Is a manga request's shortlist still being ranked? (made from a search, so
 * it has candidates, and no ranking has finished yet.)
 */
export function rankingInProgress(request) {
    return Boolean(request)
        && request.medium === 'manga'
        && Array.isArray(request.candidates) && request.candidates.length > 0
        && !request.candidates_ranked_at;
}

/**
 * Seconds to wait from a Retry-After header: delta-seconds or an HTTP date.
 * Missing / unreadable → DEFAULT_RETRY_SECONDS; clamped to 1..MAX_RETRY_SECONDS.
 */
export function retryAfterSeconds(header, now = Date.now()) {
    const raw = header === null || header === undefined ? '' : String(header).trim();
    let seconds = NaN;
    if (/^\d+$/.test(raw)) {
        seconds = parseInt(raw, 10);
    } else if (raw !== '') {
        const at = Date.parse(raw);
        if (!Number.isNaN(at)) seconds = Math.ceil((at - now) / 1000);
    }
    if (!Number.isFinite(seconds)) seconds = DEFAULT_RETRY_SECONDS;
    return Math.min(MAX_RETRY_SECONDS, Math.max(1, seconds));
}

/** "just now", "5 minutes ago", "3 days ago", "in 2 hours" (en). '' for a bad date. */
export function relativeTime(iso, now = Date.now()) {
    const at = Date.parse(iso);
    if (Number.isNaN(at)) return '';
    const diff = Math.round((at - now) / 1000);
    const abs = Math.abs(diff);
    if (abs < 45) return 'just now';
    const units = [
        ['year', 365 * 86400], ['month', 30 * 86400], ['week', 7 * 86400],
        ['day', 86400], ['hour', 3600], ['minute', 60],
    ];
    for (const [unit, size] of units) {
        if (abs >= size || unit === 'minute') {
            const n = Math.max(1, Math.round(abs / size));
            const word = `${n} ${unit}${n === 1 ? '' : 's'}`;
            return diff < 0 ? `${word} ago` : `in ${word}`;
        }
    }
    return '';
}

// ---- Discover shelf (GET /api/v1/requests/browse) ----------------------------

/** How long before the shelf's loading line says a first load is slow (a cold list takes ~10 s). */
export const BROWSE_SLOW_AFTER_MS = 6000;

/**
 * The browse endpoint's URL; medium, genre, list and page are left out when
 * not given (the server's defaults; no genre: all books).
 */
export function browseUrl({ medium = null, list = null, page = null, genre = null } = {}) {
    const params = new URLSearchParams();
    if (medium !== null && medium !== undefined && String(medium) !== '') params.set('medium', String(medium));
    if (genre !== null && genre !== undefined && String(genre) !== '') params.set('genre', String(genre));
    if (list !== null && list !== undefined && String(list) !== '') params.set('list', String(list));
    const n = Number(page);
    if (page !== null && page !== undefined && Number.isInteger(n) && n > 0) params.set('page', String(n));
    const qs = params.toString();
    return `/api/v1/requests/browse${qs ? `?${qs}` : ''}`;
}

/**
 * What a browse answer means for the shelf: 'hide' (feature off, or nothing
 * to show: no lists), 'ready' (render it), 'error' (show the message and a
 * Retry: 502 / 503 / 429 / anything else unexpected).
 */
export function browseState(status, data) {
    if (status === 404) return 'hide';
    if (status >= 200 && status < 300) {
        const lists = data && Array.isArray(data.lists) ? data.lists : [];
        return lists.length ? 'ready' : 'hide';
    }
    return 'error';
}

/** The shelf's loading line: "Loading…", then the slow note after BROWSE_SLOW_AFTER_MS. */
export function browseLoadingLine(elapsedMs) {
    return elapsedMs >= BROWSE_SLOW_AFTER_MS ? 'Still loading — the first load can take a few seconds' : 'Loading…';
}

// ---- Books by shelf and genre (the browse answer's `genres`) -------------------

/** The book shelves besides All books, in switch order. */
export const BOOK_SHELVES = ['fiction', 'nonfiction'];

/**
 * The first chart when no answer has said otherwise (All books' Popular this
 * week). A shelf or genre's first chart is the server's to say: Trending now
 * with Hardcover, Most read without (the taxonomy's `lists`, in order).
 */
export const DEFAULT_CHART = 'popular';

/** A genre id from the page's query string: lowercase letters, digits and dashes. */
const GENRE_ID = /^[a-z0-9][a-z0-9-]{0,40}$/;

/**
 * The flat `genre` the browse API takes for a shelf state: '' (all books),
 * 'fiction', or 'fiction:fantasy'. A genre without a shelf means nothing.
 */
export function genreParam({ shelf = '', genre = '' } = {}) {
    if (!BOOK_SHELVES.includes(shelf)) return '';
    return genre ? `${shelf}:${genre}` : shelf;
}

/**
 * The book shelf state the page was opened with (?shelf=&genre=&chart=),
 * read loosely: the genre is checked against the taxonomy once it is known
 * (validShelfState). Anything malformed is left out.
 */
export function readShelfState(search) {
    const q = new URLSearchParams(search || '');
    const shelf = BOOK_SHELVES.includes(q.get('shelf')) ? q.get('shelf') : '';
    const genre = shelf && GENRE_ID.test(q.get('genre') || '') ? q.get('genre') : '';
    const chart = /^[a-z_]{1,32}$/.test(q.get('chart') || '') ? q.get('chart') : '';
    return { shelf, genre, chart };
}

/** A shelf state with a genre the taxonomy doesn't know dropped (the shelf stays). */
export function validShelfState(state, taxonomy) {
    const shelf = shelfOf(taxonomy, state && state.shelf);
    if (!shelf) return { shelf: '', genre: '', chart: (state && state.chart) || '' };
    const known = state.genre && shelf.genres.some((g) => g.id === `${shelf.id}:${state.genre}`);
    return { shelf: shelf.id, genre: known ? state.genre : '', chart: state.chart || '' };
}

/**
 * The page's query string with the book shelf state written in (and
 * anything else kept): shelf and genre when chosen, the chart when it is
 * not the default (`defaultChart`: the first chart the shown shelf lists,
 * which a reload opens on anyway); each removed when not.
 */
export function shelfStateQuery(search, { shelf = '', genre = '', chart = '' } = {}, defaultChart = DEFAULT_CHART) {
    const q = new URLSearchParams(search || '');
    const set = (name, value) => (value ? q.set(name, value) : q.delete(name));
    const onShelf = BOOK_SHELVES.includes(shelf);
    set('shelf', onShelf ? shelf : '');
    set('genre', onShelf ? genre : '');
    set('chart', chart && chart !== defaultChart ? chart : '');
    const qs = q.toString();
    return qs ? `?${qs}` : '';
}

/** The charts a shelf offers: the taxonomy's with a shelf chosen, else All books' own lists. */
export function chartsFor(shelf, allLists, taxonomy) {
    if (BOOK_SHELVES.includes(shelf)) return (taxonomy && Array.isArray(taxonomy.lists)) ? taxonomy.lists : [];
    return Array.isArray(allLists) ? allLists : [];
}

/**
 * The chart to show from `lists`: the current one when offered, else the
 * first the server lists (its default: Trending now for a genre with
 * Hardcover, Most read without, Popular this week for All books).
 */
export function fallbackChart(current, lists) {
    const ids = (lists || []).map((l) => l && l.id).filter(Boolean);
    if (current && ids.includes(current)) return current;
    return ids[0] || null;
}

/**
 * The chart to carry to another shelf or genre: the one on screen when the
 * reader chose it, '' when it is the shown shelf's first (where it opened,
 * not a choice), so the new shelf opens on its own first chart (All books'
 * Popular this week → a genre's Trending now, and back).
 */
export function chartToKeep(current, lists) {
    const first = (lists || []).find((l) => l && l.id);
    return current && (!first || first.id !== current) ? current : '';
}

function shelfOf(taxonomy, id) {
    const shelves = taxonomy && Array.isArray(taxonomy.shelves) ? taxonomy.shelves : [];
    return shelves.find((s) => s && s.id === id) || null;
}

/**
 * The shelf heading for a book shelf state: "Fantasy · Trending now",
 * "All fiction · Most read" (the chart's name as the server lists it); '' for All books (the heading stays "Discover
 * books") or when the taxonomy doesn't know it.
 */
export function shelfHeading({ shelf = '', genre = '' } = {}, taxonomy, chartName = '') {
    const s = shelfOf(taxonomy, shelf);
    if (!s) return '';
    const g = genre ? (s.genres || []).find((x) => x.id === `${s.id}:${genre}`) : null;
    const name = g ? g.name : s.all_name;
    return chartName ? `${name} · ${chartName}` : name;
}

/**
 * A shelf card's muted line from its first source: "Ongoing · 212 ch",
 * either part alone when the other is missing, '' when neither.
 */
export function shelfMetaLine(result) {
    const s = result && Array.isArray(result.sources) ? result.sources[0] : null;
    if (!s || typeof s !== 'object') return '';
    const parts = [];
    const status = String(s.status || '').trim().replace(/_/g, ' ');
    if (status) parts.push(status.charAt(0).toUpperCase() + status.slice(1));
    const n = Number(s.chapters);
    if (s.chapters !== null && s.chapters !== undefined && s.chapters !== '' && Number.isFinite(n) && n > 0) {
        parts.push(`${Math.floor(n).toLocaleString('en')} ch`);
    }
    return parts.join(' · ');
}

/**
 * A page of the shelf without the works already shown (a title can move
 * between pages while the reader pages through), nor repeats within it.
 */
export function newResults(results, shownKeys) {
    const seen = new Set(shownKeys || []);
    const out = [];
    for (const r of results || []) {
        if (!r || r.key === null || r.key === undefined || seen.has(r.key)) continue;
        seen.add(r.key);
        out.push(r);
    }
    return out;
}

/**
 * POST /api/v1/requests body for a card, by where it came from:
 *   {type: 'search', searchId}  → {search_id, key}
 *   {type: 'shelf', list, page, medium?, genre?} → {medium?, list, page, key, genre?}
 * plus the note when there is one, and format: 'audiobook' for the
 * audiobook of a book (the book itself, the default, sends no format).
 */
export function requestBody(origin, key, note = '', format = 'ebook') {
    const base = origin && origin.type === 'shelf'
        ? { ...(origin.medium ? { medium: origin.medium } : {}), list: origin.list, page: Number(origin.page) || 1, key, ...(origin.genre ? { genre: origin.genre } : {}) }
        : { search_id: origin ? origin.searchId : null, key };
    const text = String(note || '').trim();
    const withNote = text ? { ...base, note: text } : base;
    return format === 'audiobook' ? { ...withNote, format: 'audiobook' } : withNote;
}

// ---- Book or audiobook (a book result, when the server offers audiobooks) ----------

/** The two things a book result can be asked for, in the order they are sent. */
export const FORMATS = ['ebook', 'audiobook'];

/**
 * Why a format of a result cannot be asked for: 'In the library',
 * 'You asked for this' (asked or joined), 'Requested' (someone else's,
 * too late to join); '' when it can be (a request, or "Me too").
 */
function blockedBecause(state) {
    if (!state) return '';
    if (state.in_library) return 'In the library';
    const requested = state.requested;
    if (requested) {
        if (requested.by_me) return 'You asked for this';
        if (!JOINABLE_STATUSES.includes(requested.status)) return 'Requested';
    }
    return '';
}

/**
 * The Book / Audiobook choices of a result's request dialog, or null when
 * there is no choice (not a book, or audiobook requests are off: the
 * dialog asks for the result as before). Each {format, label, disabled,
 * why, checked}: the book is checked when it can be asked for, else the
 * audiobook.
 */
export function formatChoices(result, audiobookRequests) {
    if (!audiobookRequests || !result || result.medium !== 'book') return null;
    const audiobook = result.audiobook || { in_library: false, requested: null };
    const bookWhy = blockedBecause({ in_library: result.in_library, requested: result.requested });
    const audioWhy = blockedBecause(audiobook);
    const choices = [
        { format: 'ebook', label: 'Book', disabled: bookWhy !== '', why: bookWhy, checked: false },
        { format: 'audiobook', label: 'Audiobook', disabled: audioWhy !== '', why: audioWhy, checked: false },
    ];
    const first = choices.find((c) => !c.disabled);
    if (first) first.checked = true;
    return choices;
}

/**
 * The formats to send, in order (book first), from the dialog's checked
 * boxes; enabled ones only. [] means nothing to send (say "Choose…").
 */
export function chosenFormats(choices, checked) {
    const on = new Set(checked || []);
    return FORMATS.filter((f) => on.has(f) && (choices || []).some((c) => c.format === f && !c.disabled));
}

/**
 * The quiet second action of a book card whose own action is not
 * "Request" (it is in the library, or already requested): "Ask for the
 * audiobook" while its audiobook is neither in the library nor asked for
 * by the reader (someone else's request is joined). null otherwise.
 */
export function audiobookAction(result, audiobookRequests) {
    if (!audiobookRequests || !result || result.medium !== 'book') return null;
    if (resultAction(result).kind === 'request') return null; // the dialog offers both
    if (blockedBecause(result.audiobook || {}) !== '') return null;
    return { kind: 'audiobook', label: 'Ask for the audiobook' };
}

/** "the book" / "the audiobook" for messages. */
function formatNoun(format) {
    return format === 'audiobook' ? 'the audiobook' : 'the book';
}

/**
 * ONE message for the POSTs of a dialog (book first): each outcome
 * {format, ok, joined, message, request?}. All made: "Requested the book
 * and the audiobook of “X”." (success); some joined: "… joined …"; one
 * refused: the part that worked, then the refusal's own message (warning);
 * all refused: the messages (danger, or warning when one was only
 * "already"). When a request that worked is not out yet (request.unreleased),
 * the Coming soon line follows (comingSoonNote(), once: "They aren't out
 * yet…" when both are).
 *
 * @returns {{text: string, tone: 'success'|'warning'|'danger'}}
 */
export function formatOutcome(title, outcomes) {
    const list = (outcomes || []).filter(Boolean);
    const made = list.filter((o) => o.ok && !o.joined).map((o) => formatNoun(o.format));
    const joined = list.filter((o) => o.ok && o.joined).map((o) => formatNoun(o.format));
    const failed = list.filter((o) => !o.ok);
    const parts = [];
    if (made.length) parts.push(`Requested ${made.join(' and ')} of “${title}”.`);
    if (joined.length) parts.push(`You joined the request for ${joined.join(' and ')} of “${title}”.`);
    const soon = list.filter((o) => o.ok && o.request && o.request.unreleased);
    if (soon.length) parts.push(comingSoonNote(soon[0].request, { both: soon.length > 1 }));
    const single = list.length === 1;
    for (const f of failed) {
        const msg = String(f.message || 'It was not requested.').trim();
        parts.push(single || !parts.length ? msg : `${formatNoun(f.format).replace(/^t/, 'T')}: ${msg}`);
    }
    const tone = failed.length === 0 ? 'success' : (failed.length < list.length ? 'warning' : 'danger');
    return { text: parts.join(' '), tone };
}

/**
 * Where a request opens once it is here: an audiobook request its audiobook
 * ("Listen"), falling back to its book; any other its series ("Open").
 * null when there is nothing to open.
 */
export function openLink(request) {
    if (!request) return null;
    if (request.medium === 'audiobook' && request.audiobook_id) {
        return { href: `/audiobooks/${request.audiobook_id}`, label: 'Listen' };
    }
    if (request.novel_id) return { href: `/novels/${request.novel_id}`, label: 'Open' };
    return null;
}

/**
 * The author on a request row, as [{text, href}]: each person's link to
 * their page (the API's author_links), or the plain name (href null) when
 * there is none (a web novel, manga or comic). [] without an author.
 */
export function authorParts(request) {
    if (!request || !request.author) return [];
    const links = Array.isArray(request.author_links) ? request.author_links : [];
    if (!links.length) return [{ text: request.author, href: null }];
    return links.map(({ name, url }) => ({ text: name, href: url }));
}

/** Catalogue links shown on one request row, at most. */
export const MAX_CATALOGUE_LINKS = 4;

/**
 * The request's catalogue pages (the API's catalogue_links): [{label, url,
 * exact}] in the server's order, at most MAX_CATALOGUE_LINKS. exact: false is
 * a search, not the record itself (its label says so). An entry without a
 * label, or whose url is not http(s), is dropped; [] when there are none.
 */
export function catalogueLinks(request) {
    const links = request && request.catalogue_links;
    if (!Array.isArray(links)) return [];
    return links
        .filter((link) => {
            if (!link || typeof link.label !== 'string' || link.label.trim() === '') return false;
            try { return ['http:', 'https:'].includes(new URL(link.url).protocol); } catch (_) { return false; }
        })
        .slice(0, MAX_CATALOGUE_LINKS)
        .map(({ label, url, exact }) => ({ label, url, exact: Boolean(exact) }));
}

/**
 * The owner's link on a pending request with its own page (review_url):
 * an audiobook request's search on the audiobooks page, a wanted book's
 * upload, an uploaded book's review.
 */
export function reviewLabel(request) {
    if (request && request.medium === 'audiobook') return 'Find the audiobook';
    return request && request.wanted ? 'Upload the ePub' : 'Review and match';
}

/**
 * The library's book a pending book request asked for by title already
 * names (library_novel_id, the owner's view), or null: the owner's row then
 * says "Already in the library" and closes the request with that book
 * instead of asking for an ePub.
 */
export function libraryBookId(request) {
    if (!request || request.status !== 'pending' || request.medium !== 'book' || !request.wanted) return null;
    const id = Number(request.library_novel_id);
    return Number.isInteger(id) && id > 0 ? id : null;
}

/** approve's body for "It's in the library: mark ready"; null when the request names no library book. */
export function libraryBookBody(request) {
    const id = libraryBookId(request);
    return id === null ? null : { novel_id: id };
}

/**
 * Show the owner's review_url link? Not "Find the audiobook" for an
 * audiobook request under Coming soon: it is a search, and nothing is
 * searched for before its day (the server refuses it). A book's "Upload
 * the ePub" stays: fulfilling it by hand is never held.
 */
export function showsReviewLink(request) {
    if (!request || !request.review_url) return false;
    return !(request.medium === 'audiobook' && isComingSoon(request));
}

/** Review list: pending requests oldest first (the API answers newest first). */
export function oldestFirst(requests) {
    return [...(requests || [])].sort((a, b) => {
        const d = Date.parse(a.created_at) - Date.parse(b.created_at);
        return d !== 0 && !Number.isNaN(d) ? d : Number(a.id) - Number(b.id);
    });
}

/** The decided tab: approved / available / declined only. */
export function decidedOnly(requests) {
    return (requests || []).filter((r) => r && r.status !== 'pending');
}

// ---- The medium picker -----------------------------------------------------------

/** The picker's media, in its order; the first is the default. */
export const MEDIA = ['book', 'novel', 'manga', 'comic'];

/** localStorage key of the reader's last medium. */
export const MEDIUM_STORAGE_KEY = 'novarr.requests.medium';

/** The medium to start on: the page's ?medium= when offered, else the remembered one, else books. */
export function initialMedium(stored, asked = null) {
    if (MEDIA.includes(asked)) return asked;
    return MEDIA.includes(stored) ? stored : MEDIA[0];
}

/**
 * The search the page opens with: ?q= (a link such as the series page's
 * Request, "Starsight Brandon Sanderson"), its whitespace collapsed and cut
 * to the box's longest text; '' for none. The page runs it at once.
 */
export function initialQuery(asked, maxLength = 2048) {
    if (typeof asked !== 'string') return '';
    const q = asked.trim().replace(/\s+/g, ' ');
    return q.slice(0, Math.max(0, Number(maxLength) || 0)).trim();
}

/** The Discover shelf's noun for a medium ("Discover books"). */
export function mediumNoun(medium) {
    return { book: 'books', novel: 'web novels', manga: 'manga', comic: 'comics' }[medium] || 'series';
}

/**
 * The search box for a medium: its placeholder, accessible label, hint line
 * (null: no hint) and longest text. A book search also takes a pasted
 * Goodreads / Amazon / … link (App\Books\BookLinkReader), so it is longer.
 */
export function searchBox(medium) {
    if (medium === 'book') {
        return {
            placeholder: 'Title, author, ISBN — or paste a Goodreads / Amazon link',
            label: 'Title, author or ISBN to search for, or a Goodreads, Amazon, Hardcover, Google Books or Open Library link',
            hint: 'New release not found? Paste its Goodreads, Amazon, Hardcover, Google Books or Open Library page.',
            maxLength: 2048,
        };
    }
    if (medium === 'comic') {
        return {
            placeholder: 'Series, title or ISBN — or paste a Goodreads / Amazon link',
            label: 'Comic series, graphic novel title or ISBN to search for, or a Goodreads, Amazon, Hardcover, Google Books or Open Library link',
            hint: 'Comic series and graphic novels. Not found? Paste its Goodreads or Amazon page, or request it by title.',
            maxLength: 2048,
        };
    }
    return { placeholder: 'Title or author', label: 'Title or author to search for', hint: null, maxLength: 100 };
}

/** A result's series line: "Scion #1", "Riftwake" (no number), or '' (none). */
export function seriesLine(result) {
    const series = result && typeof result.series === 'string' ? result.series.trim() : '';
    if (!series) return '';
    const index = result.series_index === null || result.series_index === undefined ? '' : String(result.series_index).trim();
    return index ? `${series} #${index}` : series;
}

// ---- My requests: filter, age, paging -------------------------------------------

/** Rows shown at first, and added by each "Show more". */
export const MINE_PAGE = 10;

/** Ready / declined requests settled longer ago than this are "older" (collapsed in All). */
export const MINE_STALE_DAYS = 30;

/** The filter buttons, in order. */
export const MINE_FILTERS = [
    { id: 'active', label: 'In progress' },
    { id: 'soon', label: 'Coming soon' },
    { id: 'ready', label: 'Ready to read' },
    { id: 'declined', label: 'Declined' },
    { id: 'all', label: 'All' },
];

/** A request's group: waiting (pending), approved (downloading), ready (available), declined, other. */
export function mineGroup(request) {
    switch (request && request.status) {
        case 'pending': return 'waiting';
        case 'approved': return 'approved';
        case 'available': return 'ready';
        case 'declined': return 'declined';
        default: return 'other';
    }
}

/**
 * Coming soon: a pending request whose title is not out yet (the server's
 * `unreleased`: its release day is ahead, nothing is searched for before it).
 */
export function isComingSoon(request) {
    return Boolean(request) && request.status === 'pending' && request.unreleased === true;
}

/**
 * Whether a request is in a filter ('active' = waiting + approved, those not
 * out yet aside; 'soon' = isComingSoon()).
 */
export function inMineFilter(request, filter) {
    const g = mineGroup(request);
    switch (filter) {
        case 'active': return (g === 'waiting' || g === 'approved') && !isComingSoon(request);
        case 'soon': return isComingSoon(request);
        case 'ready': return g === 'ready';
        case 'declined': return g === 'declined';
        default: return true;
    }
}

/**
 * How many loaded requests each filter holds: {active, soon, waiting,
 * approved, ready, declined, all}. waiting counts every pending request
 * (its group); active leaves out those not out yet (soon).
 */
export function mineCounts(requests) {
    const counts = { active: 0, soon: 0, waiting: 0, approved: 0, ready: 0, declined: 0, all: 0 };
    for (const r of requests || []) {
        if (!r) continue;
        counts.all++;
        const g = mineGroup(r);
        if (g in counts) counts[g]++;
        if (isComingSoon(r)) counts.soon++;
        else if (g === 'waiting' || g === 'approved') counts.active++;
    }
    return counts;
}

/** The filter to open on: in progress when anything is, else ready to read, else coming soon, else all. */
export function defaultMineFilter(counts) {
    if (counts && counts.active > 0) return 'active';
    if (counts && counts.ready > 0) return 'ready';
    if (counts && counts.soon > 0) return 'soon';
    return 'all';
}

/** The filter buttons shown: every one, but Coming soon only while it holds something (or is the one chosen). */
export function visibleMineFilters(counts, selected = null) {
    return MINE_FILTERS.filter((f) => f.id !== 'soon' || selected === 'soon' || (counts && Number(counts.soon) > 0));
}

/**
 * Requests soonest release first (release_date "YYYY-MM-DD"; one without a
 * readable date last); otherwise the given order. A copy.
 */
export function soonestFirst(requests) {
    const key = (r) => (/^\d{4}-\d{2}-\d{2}$/.test(String((r && r.release_date) || '')) ? r.release_date : '9999-99-99');
    return (requests || []).map((r, i) => ({ r, i, k: key(r) }))
        .sort((a, b) => (a.k < b.k ? -1 : (a.k > b.k ? 1 : a.i - b.i)))
        .map((x) => x.r);
}

/** A filter button's text: "In progress (3)", "All (50+)" while more pages wait on the server; no count at 0. */
export function mineFilterLabel(filter, counts, hasMore = false) {
    const f = MINE_FILTERS.find((x) => x.id === filter);
    const label = f ? f.label : String(filter);
    const n = counts ? Number(counts[filter]) || 0 : 0;
    if (n === 0) return label;
    return `${label} (${n}${hasMore ? '+' : ''})`;
}

/** Whether a ready / declined request was settled more than MINE_STALE_DAYS ago (available_at, else decided_at). */
export function isStale(request, now = Date.now(), days = MINE_STALE_DAYS) {
    const g = mineGroup(request);
    if (g !== 'ready' && g !== 'declined') return false;
    const t = Date.parse((g === 'ready' && request.available_at) || request.decided_at || request.created_at || '');
    return !Number.isNaN(t) && now - t > days * 86_400_000;
}

/**
 * What the list shows for a filter: the first `limit` matching requests
 * (the API's order, newest first; Coming soon: soonestFirst()). In All,
 * older ready / declined requests
 * are left out unless showOld (`older` counts them). `more`: matching rows
 * beyond the limit (already loaded).
 *
 * @returns {{items: object[], older: number, more: boolean, total: number}}
 */
export function mineView(requests, filter, { limit = MINE_PAGE, showOld = false, now = Date.now() } = {}) {
    let matching = (requests || []).filter((r) => r && inMineFilter(r, filter));
    // Coming soon: the soonest release first (the API's order between equals).
    if (filter === 'soon') matching = soonestFirst(matching);
    let older = 0;
    if (filter === 'all' && !showOld) {
        const fresh = matching.filter((r) => !isStale(r, now));
        older = matching.length - fresh.length;
        matching = fresh;
    }
    return { items: matching.slice(0, Math.max(0, limit)), older, more: matching.length > limit, total: matching.length };
}

// ---- Words for the owner ------------------------------------------------------------
// What the owner will do is told to readers only; the owner (data-viewer-owner,
// App\Support\CurrentReader::isOwner()) is told what happens for them.

/** The toast after a new request. */
export function requestedLine(title, owner = false) {
    return owner
        ? `Requested “${title}”. Decide on it under Requests › To review.`
        : `Requested “${title}”. You’ll see here when the owner decides.`;
}

/** Under "Nothing matched on any source": a reader may still ask the owner by title. */
export function noMatchHint(owner = false) {
    return owner ? 'Check the spelling or try the author’s name.' : 'Check the spelling, try the author’s name, or ask the owner by title.';
}

/** Asking before a request is cancelled. */
export function cancelQuestion(title, owner = false) {
    return owner ? `Cancel your request for “${title}”?` : `Cancel your request for “${title}”? The owner will no longer see it.`;
}

/** The empty line of a filter with nothing in it (given what the other filters hold). */
export function mineEmptyLine(filter, counts, owner = false) {
    if (!counts || counts.all === 0) return { title: 'No requests yet.', body: 'Search above for something to read, or request it by title.' };
    switch (filter) {
        case 'active': {
            let body = 'Search above to request something new.';
            if (counts.ready > 0) body = 'See Ready to read for what has arrived.';
            else if (counts.soon > 0) body = 'See Coming soon for what isn’t out yet.';
            return { title: 'Nothing in progress.', body };
        }
        case 'soon': return { title: 'Nothing coming soon.', body: 'A request for something that isn’t out yet waits here until its release day.' };
        case 'ready': return { title: 'Nothing ready yet.', body: owner ? 'Requests you add to the library appear here.' : 'Requests the owner adds appear here.' };
        case 'declined': return { title: 'Nothing declined.', body: null };
        default: return { title: 'No recent requests.', body: null };
    }
}

// ---- Titles not out yet (pre-orders) ---------------------------------------------

const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

/**
 * A request's release_date ("YYYY-MM-DD") as the page writes a day:
 * "12 Mar 2027" (as the downloads page's "Held until 12 Mar 2027"). '' for
 * anything else (no time zone is involved: the day is the server's).
 */
export function releaseDateLabel(date) {
    const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(String(date || ''));
    if (!m) return '';
    const month = Number(m[2]);
    const day = Number(m[3]);
    if (month < 1 || month > 12 || day < 1 || day > 31) return '';
    return `${day} ${MONTHS[month - 1]} ${m[1]}`;
}

/**
 * The badge of a request that is not out yet (`unreleased`: pending, its
 * release day ahead; the server holds its search until then):
 * "Not out yet · out 12 Mar 2027". '' for every other request.
 */
export function unreleasedLine(request) {
    if (!request || !request.unreleased) return '';
    const day = releaseDateLabel(request.release_date);
    return day ? `Not out yet · out ${day}` : 'Not out yet';
}

/**
 * What a reader is told when a request they just made (or joined) is not
 * out yet: "It isn't out yet (out 12 Mar 2027), so it's under Coming soon
 * and will be looked for from that day." both: the book and its audiobook
 * ("They aren't …"). '' for a request that is out.
 */
export function comingSoonNote(request, { both = false } = {}) {
    if (!request || !request.unreleased) return '';
    const day = releaseDateLabel(request.release_date);
    const [it, isnt, its] = both ? ['They', 'aren’t', 'they’re'] : ['It', 'isn’t', 'it’s'];
    return day
        ? `${it} ${isnt} out yet (out ${day}), so ${its} under Coming soon and will be looked for from that day.`
        : `${it} ${isnt} out yet, so ${its} under Coming soon and will be looked for from its release day.`;
}

/** A request's success message with the Coming soon line after it when the request is not out yet. */
export function withComingSoon(text, request) {
    const note = comingSoonNote(request);
    return note ? `${text} ${note}` : text;
}

// ---- Coming soon in the owner's review list --------------------------------------

/**
 * The pending review list in two parts: queue (out, or no day known: the
 * given order, oldest first) and soon (not out yet: soonest release first).
 */
export function reviewGroups(pending) {
    const list = (pending || []).filter(Boolean);
    return { queue: list.filter((r) => !isComingSoon(r)), soon: soonestFirst(list.filter(isComingSoon)) };
}

/** A "YYYY-MM-DD" day the page can read (a day gone by is allowed: the owner may date a title that is out). */
function isoDay(date) {
    return /^\d{4}-\d{2}-\d{2}$/.test(String(date || '')) && releaseDateLabel(date) !== '';
}

/**
 * The release date dialog's line about the request now: "Out 12 Mar 2027,
 * set by you." / "Out 12 Mar 2027, from the catalogue." / "You said it's
 * out." / "No release date known: it's treated as out."
 */
export function releaseDateSummary(request) {
    if (!request) return '';
    const day = releaseDateLabel(request.release_date);
    const byOwner = request.release_date_by_owner === true;
    if (day) return `Out ${day}, ${byOwner ? 'set by you' : 'from the catalogue'}.`;
    return byOwner ? 'You said it’s out.' : 'No release date known: it’s treated as out.';
}

/** Whether the dialog offers "Use the catalogue's date": only when the owner set the date. */
export function canUseCatalogueDate(request) {
    return Boolean(request) && request.release_date_by_owner === true;
}

/**
 * The PUT /api/v1/requests/{id}/release-date body for a dialog action:
 * 'save' (the date field's "YYYY-MM-DD"), 'out' or 'automatic'.
 * {body} or {error} (no valid date to save).
 */
export function releaseDateBody(action, value = '') {
    if (action === 'out') return { body: { release_date: null } };
    if (action === 'automatic') return { body: { automatic: true } };
    const day = String(value || '').trim();
    if (!isoDay(day)) return { error: 'Choose the day it comes out.' };
    return { body: { release_date: day } };
}

/** The toast after the dialog's change, from the request the API answered. */
export function releaseDateSaved(action, request) {
    const title = `“${(request && request.title) || 'It'}”`;
    if (action === 'out') return `${title} is marked as out.`;
    if (action === 'automatic') {
        return isComingSoon(request)
            ? `${title} goes by the catalogue’s date again: under Coming soon until ${releaseDateLabel(request.release_date) || 'its release day'}.`
            : `${title} goes by the catalogue’s date again.`;
    }
    const day = releaseDateLabel(request && request.release_date);
    return isComingSoon(request) ? `${title} is under Coming soon until ${day}.` : `${title} came out on ${day}: it’s in the queue.`;
}

// ---- "Use one in the library" (an audiobook request, the owner) -------------------

/** A title compared loosely: case, accents, punctuation and "(Unabridged)"-style brackets set aside. */
export function looseTitle(title) {
    return String(title || '')
        .normalize('NFKD').replace(/[̀-ͯ]/g, '')
        .toLowerCase()
        .replace(/[([][^)\]]*[)\]]/g, ' ')
        .replace(/[^a-z0-9]+/g, ' ')
        .trim();
}

/**
 * The audiobooks GET /api/v1/audiobooks?search= answered, as the dialog's
 * choices: {id, title, author, matched (to a book of the library), detail
 * ("Ada Wren · matched to a book" / "· not matched to a book"), suggested
 * (its title is the request's)}. Suggested ones first, then the API's
 * order (by title).
 */
export function audiobookChoices(audiobooks, request) {
    const wanted = looseTitle(request && request.title);
    const list = (audiobooks || []).filter((a) => a && a.id != null).map((a, i) => {
        const matched = a.novel_id != null;
        return {
            id: Number(a.id),
            title: String(a.title || 'Untitled'),
            author: a.author || null,
            matched,
            detail: [a.author || null, matched ? 'matched to a book' : 'not matched to a book'].filter(Boolean).join(' · '),
            suggested: wanted !== '' && looseTitle(a.title) === wanted,
            order: i,
        };
    });
    list.sort((a, b) => (Number(b.suggested) - Number(a.suggested)) || (a.order - b.order));
    return list.map(({ order, ...choice }) => choice);
}

/** The choice checked when the list arrives: the first suggested one, else none (the owner picks). */
export function preselectedAudiobook(choices) {
    const first = (choices || []).find((c) => c.suggested);
    return first ? first.id : null;
}

/**
 * What the dialog says when approving with an audiobook failed: the
 * server's message, else one for its code (unknown_audiobook: it is no
 * longer in the library; not_pending: decided meanwhile). reload: the
 * review list should be loaded again.
 */
export function audiobookApproveError(status, data) {
    const code = data && data.code;
    const message = data && typeof data.message === 'string' && data.message ? data.message : null;
    if (code === 'unknown_audiobook') return { text: message || 'That audiobook is not in the library any more. Choose another.', reload: false };
    if (code === 'not_pending' || status === 404) return { text: message || 'This request has been decided already.', reload: true };
    return { text: message || 'The request was not approved.', reload: false };
}

// ---- The page's tabs (Find / My requests / To review) -------------------------------

/** The page's tabs, in their order; the first is the default (no ?tab= in the URL). */
export const PAGE_TABS = ['find', 'mine', 'review'];

/**
 * The tab to show. Called once at load, then again when the list call (and,
 * for the owner, the first review load) has answered.
 *   tab, medium      the URL's ?tab= and ?medium= (null when absent)
 *   reviewAvailable  true: the page has a To review tab (ownerAway, or the list
 *                    answered can_decide); false: it has none; null: not known
 *                    yet (the list call has not answered)
 *   pendingReview    requests waiting for review (0 until known)
 *   interacted       the reader clicked a tab or typed in the search since
 *                    the page opened: then null, keep the tab on screen
 * Rules, first match wins:
 *   1. ?tab=find|mine, or ?tab=review once review is available
 *      (review while not known yet: find for now; an unknown value, or
 *      review when there is none, falls through);
 *   2. a ?medium= means find;
 *   3. review available with at least one request waiting: review;
 *   4. find.
 */
export function chooseTab({ tab = null, medium = null, reviewAvailable = null, pendingReview = 0, interacted = false } = {}) {
    if (interacted) return null;
    if (tab === 'find' || tab === 'mine') return tab;
    if (tab === 'review') {
        if (reviewAvailable === true) return 'review';
        if (reviewAvailable === null) return 'find';
    }
    if (typeof medium === 'string' && medium.trim() !== '') return 'find';
    if (reviewAvailable === true && (Number(pendingReview) || 0) > 0) return 'review';
    return 'find';
}

/**
 * A tab's badge and accessible name: {badge, label}. badge is the number
 * shown ('' for none); label is the tab's name in words ("To review, 3
 * waiting"), the badge being hidden from screen readers.
 */
export function tabBadge(key, count) {
    const n = Math.max(0, Math.floor(Number(count) || 0));
    const name = { find: 'Find', mine: 'My requests', review: 'To review' }[key] || String(key);
    if (n === 0 || key === 'find') return { badge: '', label: name };
    const words = key === 'mine' ? 'in progress' : 'waiting';
    return { badge: String(n), label: `${name}, ${n} ${words}` };
}

/** The page URL for a tab: ?tab= set (find, the default, removes it), every other parameter kept (page-tabs-logic.js). */
export function tabUrl(href, key) {
    return tabUrlFor(href, key, PAGE_TABS);
}
