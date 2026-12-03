/**
 * Pure decisions for the series page (resources/js/novel.js), tested in
 * tests/js/novel.test.js.
 */

/**
 * How a row is named in running text: "chapter 12", or for a book its
 * section's title ("section 4" when it has none). The twin of
 * App\Support\ChapterName::of().
 */
export function chapterName(isBook, title, number) {
    const num = String(number ?? '').trim();
    if (isBook) {
        const text = String(title ?? '').trim();
        if (text !== '') return text;
        return num !== '' ? `section ${num}` : '';
    }
    return num !== '' ? `chapter ${num}` : '';
}
