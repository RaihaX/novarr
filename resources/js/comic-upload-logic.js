/**
 * The comic upload's decisions (resources/js/comic-upload.js), free of the
 * DOM and the network so `yarn test:js` covers them: which picked files go
 * up, what the name check means for each, when Upload may start, how long
 * to wait before asking the server again. The chunk plan, retries and
 * byte formatting are the audiobook upload's (./audiobook-upload-logic.js):
 * one transport for both.
 *
 * The server: App\Http\Controllers\ComicUploadController.
 */
import { extensionOf, naturalCompare, formatBytes } from './audiobook-upload-logic.js';

export { planChunks, contentRange, shouldRetry, backoffDelay, MAX_ATTEMPTS, percent, formatBytes } from './audiobook-upload-logic.js';

/** What the comics inbox takes (App\Comics\ComicLibrary::EXTENSIONS); the server's list wins. */
export const COMIC_EXTENSIONS = ['cbz', 'cbr', 'cb7', 'cbt', 'pdf'];

/**
 * The picked files that go up: comic files within the size limit, in
 * natural order. Hidden files, other kinds and files too large or empty are
 * skipped with a reason.
 *
 * @returns {{accepted: Array<{file, name, size}>, skipped: Array<{name, reason}>}}
 */
export function selectComicFiles(files, { formats = COMIC_EXTENSIONS, maxFile = Infinity } = {}) {
    const accepted = [];
    const skipped = [];
    for (const file of Array.from(files || [])) {
        const name = String((file && file.name) || '').split('/').pop();
        const ext = extensionOf(name);
        if (!name || name.startsWith('.')) {
            skipped.push({ name, reason: 'a hidden file' });
        } else if (!formats.includes(ext)) {
            skipped.push({ name, reason: `not a comic file (${formats.map((e) => '.' + e).join(', ')})` });
        } else if (!(file.size > 0)) {
            skipped.push({ name, reason: 'empty' });
        } else if (file.size > maxFile) {
            skipped.push({ name, reason: `larger than ${formatBytes(maxFile)}, the most one file can be` });
        } else {
            accepted.push({ file, name, size: file.size });
        }
    }
    accepted.sort((a, b) => naturalCompare(a.name, b.name));
    return { accepted, skipped };
}

/** A file whose name looks wrong for the series (verdict "wrong") goes up only with "Upload anyway" ticked. */
export function needsTick(check) {
    return Boolean(check && check.verdict === 'wrong');
}

/** The files Upload sends: every one, except those that look wrong and are not ticked. */
export function toSend(items) {
    return (items || []).filter((item) => !needsTick(item.check) || item.anyway === true);
}

/** The line under a file before it goes up: "Fills Issue #1", "Looks like a different comic: …" (+ the soft warning). */
export function checkLine(check) {
    if (!check || typeof check.text !== 'string') return '';
    return check.warning ? `${check.text} · ${check.warning}` : check.text;
}

/** Done for good on the server: nothing more to ask. */
export function isSettled(status) {
    return status === 'imported' || status === 'failed';
}

/** The status line of an upload (the server's status_line), with a fallback. */
export function statusText(upload) {
    if (!upload) return '';
    if (upload.status_line) return upload.status_line;
    return {
        uploading: 'Uploading',
        waiting: 'Uploaded: waiting for the comics scan',
        imported: 'Imported',
        failed: 'Not imported',
    }[upload.status] || String(upload.status || '');
}

/** Milliseconds before asking about a waiting upload again: 4 s, growing to 20 s. */
export function pollDelay(attempt) {
    const n = Math.max(0, Number(attempt) || 0);
    return Math.min(20000, 4000 + n * 2000);
}

/** Polls of one waiting upload before the page says "reload later" (about ten minutes). */
export const MAX_POLLS = 40;
