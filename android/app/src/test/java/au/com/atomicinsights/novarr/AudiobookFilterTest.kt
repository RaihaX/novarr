package au.com.atomicinsights.novarr

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import au.com.atomicinsights.novarr.api.AudiobookProgress
import au.com.atomicinsights.novarr.api.AudiobookSummary
import au.com.atomicinsights.novarr.api.AudiobooksPage
import au.com.atomicinsights.novarr.api.NovarrJson
import au.com.atomicinsights.novarr.domain.AudiobookFilter
import au.com.atomicinsights.novarr.domain.AudiobookFilter.Choices
import au.com.atomicinsights.novarr.domain.AudiobookFilter.Length
import au.com.atomicinsights.novarr.domain.AudiobookFilter.Offered
import au.com.atomicinsights.novarr.domain.AudiobookFilter.Progress
import au.com.atomicinsights.novarr.domain.LibraryFilter.Active
import au.com.atomicinsights.novarr.domain.LibraryFilter.Fiction

/** Listen's filters: genre, fiction, narrator, length, progress. */
class AudiobookFilterTest {
    private val hour = 3_600_000L
    private val items = listOf(
        AudiobookSummary(1, narrator = "Kate Reading, Michael Kramer", durationMs = 45 * hour, genres = listOf("Fantasy"), fiction = true, progress = AudiobookProgress(5)),
        AudiobookSummary(2, narrator = "michael kramer", durationMs = 24 * hour, genres = listOf("Fantasy", "Mystery & crime"), fiction = true, progress = AudiobookProgress(9, finished = true)),
        AudiobookSummary(3, narrator = "Derek Perkins", durationMs = 15 * hour, genres = listOf("History"), fiction = false),
        AudiobookSummary(4, durationMs = 0, progress = AudiobookProgress(0)),
    )

    private fun ids(choices: Choices) = AudiobookFilter.apply(items, choices).map { it.id }

    @Test
    fun genresFictionAndNarrator() {
        assertEquals(listOf(1, 2, 3, 4), ids(Choices()))
        assertEquals(listOf(1, 2), ids(Choices(genres = listOf("Fantasy"))))
        assertEquals(listOf(2), ids(Choices(genres = listOf("Fantasy", "Mystery & crime"))))
        assertEquals(listOf(1, 2), ids(Choices(fiction = Fiction.FICTION)))
        assertEquals(listOf(3), ids(Choices(fiction = Fiction.NON_FICTION)))
        assertEquals(listOf(1, 2), ids(Choices(narrator = "Michael Kramer")))
        assertEquals(listOf(1), ids(Choices(narrator = "kate reading")))
        // A whole name, never part of one.
        assertEquals(emptyList<Int>(), ids(Choices(narrator = "Kate")))
        assertEquals(listOf(1), ids(Choices(genres = listOf("Fantasy"), progress = Progress.IN_PROGRESS, length = Length.OVER_20)))
    }

    @Test
    fun narratorsAreSplitOnCommasAndSemicolonsOnly() {
        assertEquals(listOf("A", "B", "C"), AudiobookFilter.narrators(" A, B ;C,, "))
        assertEquals(listOf("A & B"), AudiobookFilter.narrators("A & B"))
        assertEquals(listOf("A and B"), AudiobookFilter.narrators("A and B"))
        assertEquals(emptyList<String>(), AudiobookFilter.narrators(null))
        assertEquals(emptyList<String>(), AudiobookFilter.narrators(" ; "))
    }

    @Test
    fun lengthBuckets() {
        fun bucket(ms: Long) = Length.entries.filter { it != Length.ALL && it.matches(ms) }
        assertEquals(emptyList<Length>(), bucket(0))
        assertEquals(listOf(Length.UNDER_5), bucket(1))
        assertEquals(listOf(Length.UNDER_5), bucket(5 * hour - 1))
        assertEquals(listOf(Length.FROM_5_TO_10), bucket(5 * hour))
        assertEquals(listOf(Length.FROM_5_TO_10), bucket(10 * hour - 1))
        assertEquals(listOf(Length.FROM_10_TO_20), bucket(10 * hour))
        assertEquals(listOf(Length.FROM_10_TO_20), bucket(20 * hour - 1))
        assertEquals(listOf(Length.OVER_20), bucket(20 * hour))
        assertTrue(Length.ALL.matches(0))
        assertEquals(listOf("All", "Under 5 hours", "5 to 10 hours", "10 to 20 hours", "Over 20 hours"), Length.entries.map { it.title })
    }

    @Test
    fun eachAudiobookHasOneProgress() {
        // Opened but at 0 is not started.
        assertEquals(listOf(3, 4), ids(Choices(progress = Progress.NOT_STARTED)))
        assertEquals(listOf(1), ids(Choices(progress = Progress.IN_PROGRESS)))
        assertEquals(listOf(2), ids(Choices(progress = Progress.FINISHED)))
        // Marked as finished without having been played.
        assertTrue(Progress.FINISHED.matches(AudiobookSummary(5, progress = AudiobookProgress(0, finished = true))))
        assertFalse(Progress.NOT_STARTED.matches(AudiobookSummary(5, progress = AudiobookProgress(0, finished = true))))
    }

    @Test
    fun offersWhatTheListCanAnswer() {
        val offered = AudiobookFilter.offered(items)
        assertEquals(
            Offered(
                genres = listOf("Fantasy", "History", "Mystery & crime"),
                fiction = true,
                narrators = listOf("Derek Perkins", "Kate Reading", "Michael Kramer"),
                length = true,
                progress = true,
            ),
            offered,
        )
        assertTrue(offered.any)
        val bare = AudiobookFilter.offered(listOf(AudiobookSummary(1)))
        assertEquals(Offered(), bare)
        assertFalse(bare.any)
        // An older server: no genres or fiction, the rest still works.
        val old = AudiobookFilter.offered(listOf(AudiobookSummary(1, narrator = "A", durationMs = 5)))
        assertEquals(Offered(narrators = listOf("A"), length = true), old)
    }

    @Test
    fun aChoiceNotOfferedIsIgnored() {
        val chosen = Choices(listOf("Fantasy", "Horror"), Fiction.FICTION, "MICHAEL KRAMER", Length.OVER_20, Progress.FINISHED)
        assertEquals(Choices(), AudiobookFilter.effective(chosen, Offered()))
        assertEquals(Choices(), AudiobookFilter.effective(chosen, Offered(), partial = true))
        assertEquals(chosen.copy(genres = listOf("Fantasy"), narrator = "Michael Kramer"), AudiobookFilter.effective(chosen, AudiobookFilter.offered(items)))
    }

    @Test
    fun whilePagesAreMissingAChoiceWaitsForThem() {
        val chosen = Choices(genres = listOf("Horror"), narrator = "Someone Later")
        val offered = AudiobookFilter.offered(items)
        assertEquals(chosen, AudiobookFilter.effective(chosen, offered, partial = true))
        assertEquals(Choices(), AudiobookFilter.effective(chosen, offered, partial = false))
    }

    @Test
    fun chipsCountsAndRemoval() {
        val choices = Choices(listOf("Fantasy"), Fiction.FICTION, "Michael Kramer", Length.OVER_20, Progress.FINISHED)
        val active = AudiobookFilter.active(choices)
        assertEquals(listOf("Fantasy", "Fiction", "Michael Kramer", "Over 20 hours", "Finished"), active.map { it.label })
        assertEquals(1, AudiobookFilter.count(items, choices))
        active.forEach { chip -> assertEquals(active - chip, AudiobookFilter.active(choices.without(chip))) }
        assertEquals(Choices(), active.fold(choices) { left, chip -> left.without(chip) })
        assertEquals(emptyList<Active>(), AudiobookFilter.active(Choices()))
        assertEquals(Choices(), Choices().toggled("Fantasy").toggled("Fantasy"))
    }

    @Test
    fun choicesAreRemembered() {
        val choices = Choices(listOf("Fantasy"), Fiction.NON_FICTION, "Zoë O'Neil", Length.UNDER_5, Progress.NOT_STARTED)
        assertEquals(choices, Choices.decoded(choices.encoded()))
        assertEquals(Choices(), Choices.decoded(null))
        assertEquals(Choices(), Choices.decoded("{"))
        assertEquals(Choices(narrator = "A"), Choices.decoded("""{"narrator":"A","length":"EPIC"}"""))
    }

    @Test
    fun decodesWithAndWithoutTheFields() {
        val page = NovarrJson.decodeFromString(
            AudiobooksPage.serializer(),
            """{"audiobooks":[
                {"id":1,"genres":["Fantasy"],"fiction":true},
                {"id":2,"genres":[],"fiction":null},
                {"id":3},
                {"id":4,"genres":{},"fiction":"odd"}
            ],"page":1,"has_more":false}""",
        )
        assertEquals(listOf(1, 2, 3, 4), page.audiobooks.map { it.id })
        assertEquals(listOf(listOf("Fantasy"), emptyList(), emptyList(), emptyList()), page.audiobooks.map { it.genres })
        assertEquals(listOf(true, null, null, null), page.audiobooks.map { it.fiction })
        // Saved for offline and read back with them.
        val again = NovarrJson.decodeFromString(AudiobooksPage.serializer(), NovarrJson.encodeToString(AudiobooksPage.serializer(), page))
        assertEquals(page, again)
        assertNull(again.audiobooks[1].fiction)
    }
}
