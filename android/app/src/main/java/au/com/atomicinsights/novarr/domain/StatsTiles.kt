package au.com.atomicinsights.novarr.domain

import au.com.atomicinsights.novarr.api.ReadingStats
import au.com.atomicinsights.novarr.api.StatsByMedium

/**
 * The Stats screen's tiles (as the website shows them): each ranged tile's
 * big number is the figure for the chosen range, with the all-time figure
 * on a line under it. A server that sends no range figure for a tile gets
 * the all-time figure as the big number, captioned "all time". Nothing is
 * counted here: only which of the server's figures goes where.
 */
object StatsTiles {
    data class Tile(val label: String, val value: String, val lines: List<String>)

    /** [range] null (an older server): the all-time figure, "all time". */
    fun ranged(label: String, range: Long?, allTime: Long, format: (Long) -> String, extra: List<String> = emptyList()): Tile =
        if (range == null) Tile(label, format(allTime), extra + "all time")
        else Tile(label, format(range), extra + "${format(allTime)} all time")

    /** "1 web novel · 2 books": [by] without its zero parts; null when all are zero or unknown. */
    fun byMedium(by: StatsByMedium?): String? {
        by ?: return null
        val parts = listOf(
            by.novel to ("web novel" to "web novels"),
            by.manga to ("manga" to "manga"),
            by.comic to ("comic" to "comics"),
            by.book to ("book" to "books"),
        ).filter { it.first > 0 }.map { (n, nouns) -> "$n ${if (n == 1) nouns.first else nouns.second}" }
        return parts.joinToString(" · ").ifEmpty { null }
    }

    /** The ranged tiles, in order: chapters, words, time listened, series & books finished, audiobooks finished, chapters a day. */
    fun tiles(stats: ReadingStats): List<Tile> {
        val h = stats.headline
        val t = stats.rangeTotals
        val count = { n: Long -> StatsFormat.grouped(n) }
        val finishedInRange = t.seriesFinished
        // The breakdown is of the figure shown big: the range's, or all time's when the range has none.
        val breakdown = byMedium(if (finishedInRange != null) t.seriesFinishedByMedium else h.seriesFinishedByMedium)
        val days = if (t.days > 0) t.days else stats.range
        val listeningPerDay = (StatsFormat.perDay(t.listeningSeconds.toDouble(), days)).toLong()
        return listOf(
            ranged("Chapters read", t.chapters.toLong(), h.chaptersRead.toLong(), count),
            ranged("Words read", t.words, h.wordsRead, StatsFormat::compact),
            ranged("Time listened", t.listeningSeconds, h.listeningSeconds, StatsFormat::duration),
            ranged("Series & books finished", finishedInRange?.toLong(), h.seriesFinished.toLong(), count, listOfNotNull(breakdown)),
            ranged("Audiobooks finished", t.audiobooksFinished?.toLong(), h.audiobooksFinished.toLong(), count),
            Tile(
                "Chapters a day",
                "${StatsFormat.decimal(h.chaptersPerDay)} /day",
                listOf("${StatsFormat.duration(listeningPerDay)} listening a day · active ${t.activeDays} of $days days"),
            ),
        )
    }

    /** The line over the tiles: "The last 30 days · all time underneath". */
    fun heading(range: Int): String = (if (range >= 365) "The last year" else "The last $range days") + " · all time underneath"
}
