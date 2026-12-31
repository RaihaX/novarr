/**
 * Pure decisions for the series page (resources/js/novel.js), tested in
 * tests/js/novel.test.js.
 */

/**
 * How a row is named in running text: "chapter 12" ("issue 12" on a comic:
 * the page's data-unit), or for a book its section's title ("section 4"
 * when it has none). The twin of App\Support\ChapterName::of().
 */
export function chapterName(isBook, title, number, unit = 'chapter') {
    const num = String(number ?? '').trim();
    if (isBook) {
        const text = String(title ?? '').trim();
        if (text !== '') return text;
        return num !== '' ? `section ${num}` : '';
    }
    return num !== '' ? `${unit} ${num}` : '';
}

/** "1 chapter", "3 issues": the page's unit words (data-unit / data-units) for a count. */
export function unitCount(count, unit = 'chapter', units = 'chapters') {
    return `${Number(count).toLocaleString()} ${count === 1 ? unit : units}`;
}


/**
 * A row of chapters-json shown as readable with "Will refresh": its page
 * moved at the source, so it waits for a new download but still has the
 * pages of its last one (`pages`). The owner still sees a failed, set aside
 * or to-review one as such; a reader can do nothing about those. The twin of
 * $willRefresh in novels/show.blade.php.
 */
export function willRefresh(c, isAdmin) {
    if (c.downloaded || !c.pages) return false;
    return !isAdmin || (c.state === 'queued' && !c.unavailable && !c.review);
}
