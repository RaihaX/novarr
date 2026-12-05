package au.com.atomicinsights.novarr

import kotlinx.serialization.json.Json
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test
import au.com.atomicinsights.novarr.api.ReadingStats
import au.com.atomicinsights.novarr.api.StatsByMedium
import au.com.atomicinsights.novarr.domain.StatsFormat
import au.com.atomicinsights.novarr.domain.StatsTiles

/** The Stats tiles follow the range, with the all-time figure under them. */
class StatsTilesTest {
    private val json = Json { ignoreUnknownKeys = true }

    private val current = """
        {"range":30,
         "headline":{"chapters_read":286,"words_read":210448,"series_finished":3,"books_finished":2,"audiobooks_finished":2,
           "listening_seconds":18152,"current_streak":81,"best_streak":81,"chapters_per_day":3.9,
           "series_finished_by_medium":{"novel":1,"manga":0,"book":2,"comic":0}},
         "range_totals":{"days":30,"chapters":116,"words":86506,"listening_seconds":16652,"active_days":30,
           "series_finished":1,"books_finished":0,"audiobooks_finished":2,
           "series_finished_by_medium":{"novel":1,"manga":0,"book":0,"comic":0}}}
    """.trimIndent()

    private fun tiles(body: String) = StatsTiles.tiles(json.decodeFromString(ReadingStats.serializer(), body)).associateBy { it.label }

    @Test
    fun theBigNumberIsTheRangesAndAllTimeIsUnderIt() {
        val t = tiles(current)
        assertEquals(StatsTiles.Tile("Chapters read", "116", listOf("286 all time")), t["Chapters read"])
        assertEquals(StatsTiles.Tile("Words read", "87K", listOf("210K all time")), t["Words read"])
        assertEquals(StatsTiles.Tile("Time listened", "4 h 37 min", listOf("5 h 2 min all time")), t["Time listened"])
        assertEquals(StatsTiles.Tile("Series & books finished", "1", listOf("1 web novel", "3 all time")), t["Series & books finished"])
        assertEquals(StatsTiles.Tile("Audiobooks finished", "2", listOf("2 all time")), t["Audiobooks finished"])
        // Range only: no all-time line.
        assertEquals(StatsTiles.Tile("Chapters a day", "3.9 /day", listOf("9 min listening a day · active 30 of 30 days")), t["Chapters a day"])
        assertEquals("The last 30 days · all time underneath", StatsTiles.heading(30))
        assertEquals("The last year · all time underneath", StatsTiles.heading(365))
    }

    @Test
    fun anOlderServerWithoutRangeFiguresShowsAllTime() {
        val older = """
            {"range":90,"headline":{"series_finished":3,"audiobooks_finished":2},
             "range_totals":{"days":90,"chapters":10,"words":1000,"listening_seconds":60,"active_days":4}}
        """.trimIndent()
        val t = tiles(older)
        assertEquals(StatsTiles.Tile("Series & books finished", "3", listOf("all time")), t["Series & books finished"])
        assertEquals(StatsTiles.Tile("Audiobooks finished", "2", listOf("all time")), t["Audiobooks finished"])
        // Figures every server sends still follow the range.
        assertEquals("10", t["Chapters read"]?.value)
    }

    @Test
    fun theBreakdownLeavesOutZeroParts() {
        assertEquals("1 web novel · 2 books", StatsTiles.byMedium(StatsByMedium(novel = 1, book = 2)))
        assertEquals("2 web novels · 1 manga · 3 comics · 1 book", StatsTiles.byMedium(StatsByMedium(2, 1, 1, 3)))
        assertNull(StatsTiles.byMedium(StatsByMedium()))
        assertNull(StatsTiles.byMedium(null))
        // Without a range breakdown, an all-time big number breaks down the all-time figure.
        val noRange = current.replace("\"series_finished\":1,", "").replace(""","series_finished_by_medium":{"novel":1,"manga":0,"book":0,"comic":0}}}""", "}}")
        assertEquals(listOf("1 web novel · 2 books", "all time"), tiles(noRange)["Series & books finished"]?.lines)
    }

    @Test
    fun oneTimeFormat() {
        assertEquals("4 h 37 min", StatsFormat.duration(4 * 3600L + 37 * 60))
        assertEquals("37 min", StatsFormat.duration(37 * 60L))
        assertEquals("0 min", StatsFormat.duration(30))
        assertEquals(listOf("11 h", "5 min"), StatsFormat.durationLines(11 * 3600L + 5 * 60))
        assertEquals(listOf("37 min"), StatsFormat.durationLines(37 * 60L))
        assertEquals(listOf("3 h"), StatsFormat.durationLines(3 * 3600L))
    }
}
