package au.com.atomicinsights.novarr.domain

import kotlin.math.floor
import au.com.atomicinsights.novarr.api.ChapterListItem

/**
 * How far through the whole book the reader is, for the status line's
 * bottom-right figure ("37%"). Each chapter counts for its size: its word
 * count where the chapter list has one (a downloaded chapter), the average
 * of the known counts where it has none (not downloaded yet, a web novel
 * still being scraped), and the same for every chapter when no count is
 * known at all. Pure, for tests.
 */
object BookProgress {
    /**
     * Where the open chapter sits in the book, worked out once per chapter
     * list and chapter (so turning a page or scrolling only does [percent]'s
     * sum): the size of every chapter before it, its own size and the size
     * of the whole book, in the same unit; [last]: it is the book's last chapter.
     */
    data class Span(val before: Double, val size: Double, val total: Double, val last: Boolean)

    /**
     * The [Span] of chapter [currentId] in [chapters] (reading order); null
     * when the list is empty or the chapter is not in it. [sizeOf] gives a
     * chapter's size when known (words; pages for page chapters); null, zero
     * or less counts as unknown.
     */
    fun span(chapters: List<ChapterListItem>, currentId: Int, sizeOf: (ChapterListItem) -> Int? = { it.wordCount }): Span? {
        val index = chapters.indexOfFirst { it.id == currentId }
        if (index < 0) return null
        val known = chapters.map { chapter -> sizeOf(chapter)?.takeIf { it > 0 }?.toDouble() }
        val counted = known.filterNotNull()
        // Unknown sizes count as the average known one; with none known, every chapter counts 1.
        val fallback = if (counted.isEmpty()) 1.0 else counted.average()
        val sizes = known.map { it ?: fallback }
        return Span(
            before = sizes.subList(0, index).sum(),
            size = sizes[index],
            total = sizes.sum(),
            last = index == chapters.size - 1,
        )
    }

    /**
     * Whole percent of the book read with [fractionInChapter] (0..1) of the
     * open chapter behind the reader: rounded down, and 100 only at the end
     * (fraction 1) of the last chapter, so it never claims the book is done early.
     */
    fun percent(span: Span, fractionInChapter: Double): Int {
        if (span.total <= 0.0) return 0
        val fraction = if (fractionInChapter.isNaN()) 0.0 else fractionInChapter.coerceIn(0.0, 1.0)
        if (span.last && fraction >= 1.0) return 100
        // A hair of slack so 37.0 does not floor to 36 through rounding error.
        val value = floor((span.before + fraction * span.size) / span.total * 100 + 1e-9).toInt()
        return value.coerceIn(0, 99)
    }

    /** [percent] straight from the list; null when the list is empty or [currentId] is not in it. */
    fun percent(chapters: List<ChapterListItem>, currentId: Int, fractionInChapter: Double): Int? =
        span(chapters, currentId)?.let { percent(it, fractionInChapter) }

    /**
     * The fraction of a paged chapter behind the reader on page [index] (from
     * 0) of [pageCount]: the pages before the one shown. The last page of the
     * book's last chapter ([lastChapter]) is the whole chapter, so the book
     * reaches 100% there; an index past the text (the end page) counts as its last page.
     */
    fun pageFraction(index: Int, pageCount: Int, lastChapter: Boolean): Double {
        if (pageCount <= 0) return 0.0
        val page = index.coerceIn(0, pageCount - 1)
        if (lastChapter && page == pageCount - 1) return 1.0
        return page.toDouble() / pageCount
    }
}
