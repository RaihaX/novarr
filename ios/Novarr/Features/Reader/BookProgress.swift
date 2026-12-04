import Foundation

/// How far through the whole book the reader is, for the status line's
/// right-hand figure ("37%"). Each chapter counts for its size: its word
/// count where the chapter list has one (a downloaded chapter), the average
/// of the known counts where it has none (not downloaded yet, a web novel
/// still being scraped), and the same for every chapter when no count is
/// known at all. Pure, for tests. Android's `BookProgress`, same rules.
enum BookProgress {
    /// Where the open chapter sits in the book, worked out once per chapter
    /// list and chapter (so turning a page or scrolling only does `percent`'s
    /// sum): the size of every chapter before it, its own size and the size
    /// of the whole book, in the same unit; `last`: it is the book's last chapter.
    struct Span: Equatable, Sendable {
        var before: Double
        var size: Double
        var total: Double
        var last: Bool
    }

    /// The `Span` of chapter `currentId` in `chapters` (reading order); nil
    /// when the list is empty or the chapter is not in it. `sizeOf` gives a
    /// chapter's size when known (words; pages for page chapters); nil, zero
    /// or less counts as unknown.
    static func span(_ chapters: [ChapterListItem], currentId: Int,
                     sizeOf: (ChapterListItem) -> Int? = { $0.wordCount }) -> Span? {
        guard let index = chapters.firstIndex(where: { $0.id == currentId }) else { return nil }
        let known: [Double?] = chapters.map { chapter in
            sizeOf(chapter).flatMap { $0 > 0 ? Double($0) : nil }
        }
        let counted = known.compactMap { $0 }
        // Unknown sizes count as the average known one; with none known, every chapter counts 1.
        let fallback = counted.isEmpty ? 1.0 : counted.reduce(0, +) / Double(counted.count)
        let sizes = known.map { $0 ?? fallback }
        return Span(
            before: sizes[..<index].reduce(0, +),
            size: sizes[index],
            total: sizes.reduce(0, +),
            last: index == chapters.count - 1)
    }

    /// Whole percent of the book read with `fractionInChapter` (0...1) of the
    /// open chapter behind the reader: rounded down, and 100 only at the end
    /// (fraction 1) of the last chapter, so it never claims the book is done early.
    static func percent(_ span: Span, fractionInChapter: Double) -> Int {
        guard span.total > 0 else { return 0 }
        let fraction = fractionInChapter.isNaN ? 0 : min(max(fractionInChapter, 0), 1)
        if span.last && fraction >= 1 { return 100 }
        // A hair of slack so 37.0 does not floor to 36 through rounding error.
        let value = Int(((span.before + fraction * span.size) / span.total * 100 + 1e-9).rounded(.down))
        return min(max(value, 0), 99)
    }

    /// `percent` straight from the list; nil when the list is empty or `currentId` is not in it.
    static func percent(_ chapters: [ChapterListItem], currentId: Int, fractionInChapter: Double) -> Int? {
        span(chapters, currentId: currentId).map { percent($0, fractionInChapter: fractionInChapter) }
    }

    /// The fraction of a paged chapter behind the reader on page `index` (from
    /// 0) of `pageCount`: the pages before the one shown. The last page of the
    /// book's last chapter (`lastChapter`) is the whole chapter, so the book
    /// reaches 100% there; an index past the text (the end page) counts as its last page.
    static func pageFraction(index: Int, pageCount: Int, lastChapter: Bool) -> Double {
        guard pageCount > 0 else { return 0 }
        let page = min(max(index, 0), pageCount - 1)
        if lastChapter && page == pageCount - 1 { return 1 }
        return Double(page) / Double(pageCount)
    }
}
