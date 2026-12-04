package au.com.atomicinsights.novarr

import java.util.Locale
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import au.com.atomicinsights.novarr.api.NovarrJson
import au.com.atomicinsights.novarr.api.ReaderRequest
import au.com.atomicinsights.novarr.api.ReadingStats
import au.com.atomicinsights.novarr.domain.Requests
import au.com.atomicinsights.novarr.domain.StatsFormat

/** "Listening now" on Stats and requests for titles that are not out yet: decoding and the line rules. */
class ListeningNowAndReleaseTest {
    private fun stats(json: String) = NovarrJson.decodeFromString(ReadingStats.serializer(), json)
    private fun request(json: String) = NovarrJson.decodeFromString(ReaderRequest.serializer(), json)

    // Listening now

    @Test
    fun decodesListeningNow() {
        val decoded = stats(
            """
            {"listening_now": [
              {"audiobook_id": 7, "title": "Project Hail Mary", "author": "Andy Weir", "novel_id": 3,
               "position_ms": 16080000, "duration_ms": 21060000, "percent": 76, "speed": 1.8,
               "updated_at": "2026-12-01T08:00:00Z", "future": true},
              {"audiobook_id": 8, "title": "No author", "author": null, "novel_id": null,
               "position_ms": 0, "duration_ms": 1000, "percent": 0, "speed": 1, "updated_at": "2026-12-01T07:00:00Z"}
            ]}
            """.trimIndent(),
        )
        assertEquals(2, decoded.listeningNow.size)
        val first = decoded.listeningNow[0]
        assertEquals(7, first.audiobookId)
        assertEquals("Andy Weir", first.author)
        assertEquals(3, first.novelId)
        assertEquals(16_080_000L, first.positionMs)
        assertEquals(76, first.percent)
        assertEquals(1.8f, first.speed)
        assertNull(decoded.listeningNow[1].author)
        assertNull(decoded.listeningNow[1].novelId)
        // Listening now alone is something to show.
        assertFalse(decoded.isEmpty)
    }

    @Test
    fun listeningNowEmptyAbsentOrMalformed() {
        assertTrue(stats("""{"listening_now": []}""").listeningNow.isEmpty())
        assertTrue(stats("{}").listeningNow.isEmpty())
        assertTrue(stats("""{"listening_now": null}""").listeningNow.isEmpty())
        assertTrue(stats("""{"listening_now": "nope"}""").listeningNow.isEmpty())
        // A malformed item is dropped; the rest (and the whole answer) decodes.
        val mixed = stats(
            """{"range": 90, "listening_now": [{"title": "no id"}, "junk", {"audiobook_id": 5, "title": "Kept", "position_ms": 1, "duration_ms": 2}]}""",
        )
        assertEquals(90, mixed.range)
        assertEquals(listOf(5), mixed.listeningNow.map { it.audiobookId })
    }

    @Test
    fun listeningNowLines() {
        val position = (4 * 60 + 28) * 60_000L
        val duration = (5 * 60 + 51) * 60_000L
        assertEquals("4 h 28 min of 5 h 51 min · 76%", StatsFormat.listeningProgress(position, duration, 76))
        assertEquals("76%", StatsFormat.listeningProgress(position, 0, 76))
        // 83 min left at 1.8× ≈ 46 min.
        assertEquals("At 1.8× the rest takes about 46 min.", StatsFormat.listeningRest(position, duration, 1.8f))
        assertEquals("At 1.25× the rest takes about 1 h 6 min.", StatsFormat.listeningRest(position, duration, 1.25f))
        assertEquals("At 2× the rest takes about 42 min.", StatsFormat.listeningRest(position, duration, 2f))
        // Nothing at 1×, with an unusable speed, an unknown length or nothing left.
        assertNull(StatsFormat.listeningRest(position, duration, 1f))
        assertNull(StatsFormat.listeningRest(position, duration, 0f))
        assertNull(StatsFormat.listeningRest(position, duration, Float.NaN))
        assertNull(StatsFormat.listeningRest(position, 0, 1.8f))
        assertNull(StatsFormat.listeningRest(duration, duration, 1.8f))
        assertEquals(0.5f, StatsFormat.listeningFraction(500, 1_000, 10), 0.0001f)
        assertEquals(0.76f, StatsFormat.listeningFraction(500, 0, 76), 0.0001f)
    }

    // Requests not out yet

    @Test
    fun decodesReleaseFields() {
        val out = request("""{"id": 1, "title": "Next", "status": "pending", "release_date": "2027-03-12", "unreleased": true}""")
        assertEquals("2027-03-12", out.releaseDate)
        assertTrue(out.unreleased)
        val older = request("""{"id": 2, "title": "Old server"}""")
        assertNull(older.releaseDate)
        assertFalse(older.unreleased)
        val nulls = request("""{"id": 3, "release_date": null, "unreleased": null}""")
        assertNull(nulls.releaseDate)
        assertFalse(nulls.unreleased)
    }

    @Test
    fun notOutYetLine() {
        val uk = Locale.UK
        val pending = request("""{"id": 1, "status": "pending", "release_date": "2027-03-12", "unreleased": true}""")
        assertEquals("Not out yet · out 12 Mar 2027", Requests.unreleasedLine(pending, uk))
        assertEquals("Not out yet", Requests.unreleasedLine(pending.copy(releaseDate = null), uk))
        assertEquals("Not out yet", Requests.unreleasedLine(pending.copy(releaseDate = "soon"), uk))
        // Released, or not pending: nothing.
        assertNull(Requests.unreleasedLine(pending.copy(unreleased = false), uk))
        assertNull(Requests.unreleasedLine(pending.copy(status = "approved"), uk))
        assertNull(Requests.unreleasedLine(pending.copy(status = "declined"), uk))
    }
}
