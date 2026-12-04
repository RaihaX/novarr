package au.com.atomicinsights.novarr

import java.io.File
import java.nio.file.Files
import kotlinx.coroutines.test.runTest
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import au.com.atomicinsights.novarr.api.AudiobookRef
import au.com.atomicinsights.novarr.api.NovarrJson
import au.com.atomicinsights.novarr.api.NovelDetail
import au.com.atomicinsights.novarr.api.NovelSummary
import au.com.atomicinsights.novarr.domain.AudiobookParts
import au.com.atomicinsights.novarr.domain.AutoBrowse
import au.com.atomicinsights.novarr.store.OfflineStore

/** A book with several audiobooks: decoding (new and older servers), the cache, the novel screen's labels, Android Auto. */
class AudiobookPartsTest {
    private val skyward = """
        {"id": 40, "name": "Skyward Flight: the Collection", "medium": "book", "author": "Brandon Sanderson",
         "audiobook": {"id": 12, "duration_ms": 21600000},
         "favourite": false,
         "audiobooks": [
           {"id": 12, "duration_ms": 21600000, "title": "Sunreach", "series_index": 1.0},
           {"id": 14, "duration_ms": 23400000, "title": "ReDawn", "series_index": 2.0},
           {"id": 13, "duration_ms": 25200000, "title": "Evershore", "series_index": null, "future": {"x": 1}}
         ]}
    """

    private fun decode(json: String) = NovarrJson.decodeFromString(NovelSummary.serializer(), json)

    @Test
    fun aBookWithSeveralAudiobooksKeepsThemInOrder() {
        val novel = decode(skyward)
        assertEquals(listOf(12, 14, 13), novel.audiobookParts.map { it.id })
        assertEquals(listOf("Sunreach", "ReDawn", "Evershore"), novel.audiobookParts.map { it.title })
        assertEquals(listOf(1.0, 2.0, null), novel.audiobookParts.map { it.seriesIndex })
        assertEquals(23_400_000L, novel.audiobookParts[1].durationMs)
        assertEquals(12, novel.audiobook?.id)
        assertTrue(novel.hasAudiobook)
    }

    @Test
    fun anEmptyListMeansNone() {
        val novel = decode("""{"id": 1, "audiobook": null, "audiobooks": []}""")
        assertEquals(emptyList<AudiobookRef>(), novel.audiobookParts)
        assertFalse(novel.hasAudiobook)
    }

    @Test
    fun anOlderServerFallsBackToItsOneAudiobook() {
        val one = decode("""{"id": 1, "audiobook": {"id": 7, "duration_ms": 1000}}""")
        assertNull(one.audiobooks)
        assertEquals(listOf(AudiobookRef(7, 1000)), one.audiobookParts)
        assertTrue(one.hasAudiobook)
        val none = decode("""{"id": 1}""")
        assertEquals(emptyList<AudiobookRef>(), none.audiobookParts)
        assertFalse(none.hasAudiobook)
        assertEquals(emptyList<AudiobookRef>(), decode("""{"id": 1, "audiobook": null}""").audiobookParts)
    }

    @Test
    fun oddValuesNeverBreakTheSeries() {
        // A null list is an older server's answer; a non-list too.
        assertEquals(listOf(7), decode("""{"id": 1, "audiobook": {"id": 7}, "audiobooks": null}""").audiobookParts.map { it.id })
        assertEquals(listOf(7), decode("""{"id": 1, "audiobook": {"id": 7}, "audiobooks": "x"}""").audiobookParts.map { it.id })
        // A malformed entry is skipped; null or odd title and series_index are null.
        val odd = decode(
            """{"id": 1, "audiobooks": [{"title": "no id"}, {"id": 3, "title": null, "series_index": "two"}, {"id": 4, "series_index": "2.5"}]}""",
        )
        assertEquals(listOf(AudiobookRef(3), AudiobookRef(4, seriesIndex = 2.5)), odd.audiobookParts)
    }

    @Test
    fun theOfflineCacheKeepsTheList() = runTest {
        val store = OfflineStore(Files.createTempDirectory("parts").toFile())
        val novel = decode(skyward)
        store.save(listOf(novel, decode("""{"id": 2, "audiobook": {"id": 9}}""")), OfflineStore.Key.novels)
        val back = store.load(OfflineStore.Key.novels)!!
        assertEquals(novel, back[0])
        assertEquals(listOf(12, 14, 13), back[0].audiobookParts.map { it.id })
        // An older payload stays an older payload: the fallback still applies after the round trip.
        assertNull(back[1].audiobooks)
        assertEquals(listOf(9), back[1].audiobookParts.map { it.id })
        // The novel's detail (flat) too.
        val detail = NovarrJson.decodeFromString(NovelDetail.serializer(), skyward)
        store.save(detail, OfflineStore.Key.novel(40))
        assertEquals(listOf("Sunreach", "ReDawn", "Evershore"), store.load(OfflineStore.Key.novel(40))?.summary?.audiobookParts?.map { it.title })
    }

    @Test
    fun anOldCacheFileStillReads() = runTest {
        val root = Files.createTempDirectory("parts-old").toFile()
        File(root, "novels.json").writeText("""[{"id": 5, "name": "Old", "audiobook": {"id": 8, "duration_ms": 60000}}]""")
        val back = OfflineStore(root).load(OfflineStore.Key.novels)!!
        assertEquals(listOf(AudiobookRef(8, 60_000)), back.single().audiobookParts)
    }

    @Test
    fun novelScreenLabels() {
        val sunreach = AudiobookRef(12, 21_600_000, title = "Sunreach")
        assertEquals("Audiobook · 3 parts", AudiobookParts.heading(3))
        assertEquals("Sunreach · 6 h", AudiobookParts.buttonLabel(sunreach, 0))
        assertEquals("Listen to Sunreach, 6 hours", AudiobookParts.spokenLabel(sunreach, 0))
        // No length: the name alone.
        assertEquals("Sunreach", AudiobookParts.buttonLabel(sunreach.copy(durationMs = 0), 0))
        assertEquals("Listen to Sunreach", AudiobookParts.spokenLabel(sunreach.copy(durationMs = 0), 0))
        // No title (or a blank one): "Part N" by its place.
        assertEquals("Part 2 · 6 h 30 min", AudiobookParts.buttonLabel(AudiobookRef(14, 23_400_000), 1))
        assertEquals("Part 3", AudiobookParts.buttonLabel(AudiobookRef(13, title = "  "), 2))
        assertEquals("Listen to Part 2, 6 hours 30 minutes", AudiobookParts.spokenLabel(AudiobookRef(14, 23_400_000), 1))
        assertEquals("1 hour 1 minute", AudiobookParts.spokenLength(3_660_000))
        assertEquals("45 minutes", AudiobookParts.spokenLength(2_700_000))
    }

    @Test
    fun autoGivesOneItemPerAudiobook() {
        val novels = mapOf(
            40 to decode(skyward),
            41 to NovelSummary(41, "Sabriel", author = "Garth Nix", coverUrl = "c41", audiobook = AudiobookRef(5, 900, title = "Sabriel (Unabridged)")),
            42 to NovelSummary(
                42, "Untitled Parts",
                audiobook = AudiobookRef(20),
                audiobooks = listOf(AudiobookRef(20), AudiobookRef(21, title = "")),
            ),
        )
        val books = AutoBrowse.booksFor(listOf(41, 40, 42), novels, known = emptyMap())
        assertEquals(listOf(5, 12, 14, 13, 20, 21), books.map { it.audiobookId })
        // One audiobook: exactly as before (the series' name, no series).
        assertEquals(AutoBrowse.Book(5, "Sabriel", author = "Garth Nix", coverUrl = "c41", durationMs = 900, novelId = 41), books[0])
        // Several: each its own title, the book's name as the series.
        assertEquals(listOf("Sunreach", "ReDawn", "Evershore"), books.subList(1, 4).map { it.title })
        assertEquals(listOf(21_600_000L, 23_400_000L, 25_200_000L), books.subList(1, 4).map { it.durationMs })
        assertTrue(books.subList(1, 4).all { it.series == "Skyward Flight: the Collection" && it.novelId == 40 })
        assertEquals(listOf("Untitled Parts · Part 1", "Untitled Parts · Part 2"), books.subList(4, 6).map { it.title })
        // What is known about one part (narrator, progress) wins, as for a single audiobook.
        val known = AutoBrowse.Book(14, "ReDawn", narrator = "Suzy Jackson", positionMs = 10)
        assertEquals(known, AutoBrowse.booksFor(listOf(40), novels, mapOf(14 to known))[1])
    }
}
