package au.com.atomicinsights.novarr.domain

import kotlin.math.roundToInt

/**
 * Which pages of a manga or comic chapter are shown together, pure (the same
 * rule as the iOS app). Pages are numbered from 0 here.
 *
 * Two pages side by side ([paired]):
 * - the first page (the cover) is alone;
 * - a wide page (wider than tall: a double-page scan) is alone;
 * - any other page is shown with the one after it, unless that one is wide or
 *   there is none: then it is alone. Pairing starts again after every page
 *   shown alone.
 *
 * One page at a time ([single]): every page is alone, so the reader has one
 * way of working for both.
 */
class ComicSpreads private constructor(private val count: Int, private val wide: Set<Int>, private val sideBySide: Boolean) {
    /** The pages shown together, [first] read before [last]; the same page twice when it is alone. */
    data class Spread(val first: Int, val last: Int) {
        val alone: Boolean get() = first == last

        operator fun contains(page: Int): Boolean = page in first..last

        /** The pages as they stand on screen, from left to right. */
        fun leftToRight(rightToLeft: Boolean): List<Int> = when {
            alone -> listOf(first)
            rightToLeft -> listOf(last, first)
            else -> listOf(first, last)
        }
    }

    /** In reading order; every page is in exactly one. */
    val spreads: List<Spread> = buildList {
        var page = 0
        while (page < count) {
            val next = page + 1
            val pair = sideBySide && page > 0 && page !in wide && next < count && next !in wide
            val last = if (pair) next else page
            add(Spread(page, last))
            page = last + 1
        }
    }

    private val spreadByPage = IntArray(count).also { of ->
        spreads.forEachIndexed { index, spread -> for (page in spread.first..spread.last) of[page] = index }
    }

    /** The spread that shows [page]: where the slider, the saved place and a change of layout land. */
    fun indexOf(page: Int): Int = if (count == 0) 0 else spreadByPage[page.coerceIn(0, count - 1)]

    /**
     * [page] turned out to be wide once its image had loaded (the server
     * didn't know its size). Only pages after [shownThrough], the last one on
     * screen, are paired anew: what is on screen, and the way back from it,
     * stays as it is until the chapter is laid out again.
     */
    fun foundWide(page: Int, shownThrough: Int): ComicSpreads =
        if (page <= shownThrough || page in wide) this else ComicSpreads(count, wide + page, sideBySide)

    companion object {
        /** Narrower windows show one page at a time. */
        const val MIN_WIDTH_DP = 600f

        fun single(count: Int) = ComicSpreads(count.coerceAtLeast(0), emptySet(), sideBySide = false)

        fun paired(count: Int, wide: Set<Int>) = ComicSpreads(count.coerceAtLeast(0), wide, sideBySide = true)

        /**
         * Whether a window this size shows two pages: switched on, at least
         * [MIN_WIDTH_DP] wide, and landscape, or with a fold down its middle
         * ([bookFold]: an unfolded phone is about square, but opens like a book).
         */
        fun sideBySide(on: Boolean, widthDp: Float, heightDp: Float, bookFold: Boolean = false): Boolean =
            on && widthDp >= MIN_WIDTH_DP && (widthDp > heightDp || bookFold)

        /** A double-page scan; false while the size isn't known. */
        fun isWide(width: Int?, height: Int?): Boolean = width != null && height != null && height > 0 && width > height

        /**
         * The page to keep when the layout changes (a rotated screen): the
         * one the reader came with ([place]) for as long as it is on screen,
         * else the first one of [shown], so no page is skipped and turning
         * the device back and forth never drifts.
         */
        fun place(place: Int, shown: Spread): Int = if (place in shown) place else shown.first
    }
}

/** The page slider under a manga or comic chapter: single pages, numbered from 0 here and from 1 on screen. */
object PageSlider {
    /** One page has nowhere to go. */
    fun offered(count: Int): Boolean = count > 1

    /** The page the slider's [value] stands for. */
    fun page(value: Float, count: Int): Int = value.roundToInt().coerceIn(0, (count - 1).coerceAtLeast(0))

    /**
     * Where a step to [target] (TalkBack's volume keys: one page up or down)
     * goes with [shown] on screen: the other page of the same two is no move
     * at all, so it goes on to the page beyond them, before or after. [from]
     * is the page the slider stands at.
     */
    fun step(target: Int, from: Int, shown: ComicSpreads.Spread, count: Int): Int {
        val page = when {
            target !in shown -> target
            target < from -> shown.first - 1
            target > from -> shown.last + 1
            else -> from
        }
        return page.coerceIn(0, (count - 1).coerceAtLeast(0))
    }

    /** "Page 80 of 212". */
    fun label(page: Int, count: Int): String = "Page ${page + 1} of $count"
}
