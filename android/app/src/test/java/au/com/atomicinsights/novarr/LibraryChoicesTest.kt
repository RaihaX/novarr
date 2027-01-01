package au.com.atomicinsights.novarr

import java.io.File
import java.nio.file.Files
import kotlinx.coroutines.test.runTest
import kotlinx.serialization.builtins.ListSerializer
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test
import au.com.atomicinsights.novarr.api.AudiobookRef
import au.com.atomicinsights.novarr.api.NovarrJson
import au.com.atomicinsights.novarr.api.NovelSummary
import au.com.atomicinsights.novarr.api.NovelsEnvelope
import au.com.atomicinsights.novarr.api.ReadingList
import au.com.atomicinsights.novarr.domain.BookSeries
import au.com.atomicinsights.novarr.domain.LibraryFilter
import au.com.atomicinsights.novarr.domain.LibraryFilter.Active
import au.com.atomicinsights.novarr.domain.LibraryFilter.Choices
import au.com.atomicinsights.novarr.domain.LibraryFilter.Fiction
import au.com.atomicinsights.novarr.domain.LibraryFilter.Filter
import au.com.atomicinsights.novarr.domain.LibraryFilter.HasAudiobook
import au.com.atomicinsights.novarr.domain.LibraryFilter.InSeries
import au.com.atomicinsights.novarr.domain.LibraryFilter.Offered
import au.com.atomicinsights.novarr.domain.LibraryFilter.SeriesStatus
import au.com.atomicinsights.novarr.domain.LibraryFilter.Shelf
import au.com.atomicinsights.novarr.domain.LibraryFilter.Sort
import au.com.atomicinsights.novarr.domain.Origin
import au.com.atomicinsights.novarr.store.OfflineStore

/** The Library's per-shelf filters: genre, fiction, series status, audiobook, series, publisher. */
class LibraryChoicesTest {
    private val books = listOf(
        NovelSummary(1, "Dune", medium = "book", author = "Herbert", genres = listOf("Science fiction", "Literary & classics"), fiction = true, series = "Dune", chaptersRead = 2),
        NovelSummary(2, "Mistborn", medium = "book", genres = listOf("Fantasy"), fiction = true, series = "Mistborn", audiobook = AudiobookRef(9)),
        NovelSummary(3, "Sapiens", medium = "book", genres = listOf("History"), fiction = false, series = " "),
        NovelSummary(4, "Mystery Box", medium = "book"),
        NovelSummary(5, "Star Magic", medium = "book", genres = listOf("Fantasy", "Science fiction"), fiction = true, audiobooks = listOf(AudiobookRef(10))),
    )
    private val comics = listOf(
        NovelSummary(11, "Saga", medium = "comic", publisher = "Image", genres = listOf("Fantasy"), completed = true),
        NovelSummary(12, "Monstress", medium = "comic", publisher = " image "),
        NovelSummary(13, "Batman", medium = "comic", publisher = "DC Comics"),
        NovelSummary(14, "Zine", medium = "comic", publisher = " "),
        NovelSummary(15, "Old Zine", medium = "comic"),
    )

    private fun ids(
        novels: List<NovelSummary>,
        choices: Choices,
        filter: Filter = Filter.ALL,
        search: String = "",
        list: ReadingList? = null,
        origin: Origin.Filter = Origin.Filter.ALL,
    ) = LibraryFilter.apply(novels, filter, Sort.NAME, search, list, origin, choices).map { it.id }.sorted()

    // Matching

    @Test
    fun everyChosenGenreIsNeeded() {
        assertEquals(listOf(1, 2, 3, 4, 5), ids(books, Choices()))
        assertEquals(listOf(2, 5), ids(books, Choices(genres = listOf("Fantasy"))))
        assertEquals(listOf(5), ids(books, Choices(genres = listOf("Fantasy", "Science fiction"))))
        assertEquals(emptyList<Int>(), ids(books, Choices(genres = listOf("Fantasy", "History"))))
    }

    @Test
    fun unknownFictionIsNeither() {
        assertEquals(listOf(1, 2, 5), ids(books, Choices(fiction = Fiction.FICTION)))
        assertEquals(listOf(3), ids(books, Choices(fiction = Fiction.NON_FICTION)))
    }

    @Test
    fun audiobookAndSeries() {
        assertEquals(listOf(2, 5), ids(books, Choices(audiobook = HasAudiobook.YES)))
        // A blank series is none.
        assertEquals(listOf(1, 2), ids(books, Choices(series = InSeries.IN_SERIES)))
        assertEquals(listOf(3, 4, 5), ids(books, Choices(series = InSeries.STANDALONE)))
    }

    @Test
    fun seriesStatusIsTheSeriesNotTheReader() {
        val read = NovelSummary(20, "Read up", finished = true)
        assertEquals(listOf(11), ids(comics + read, Choices(seriesStatus = SeriesStatus.COMPLETED)))
        assertEquals(listOf(12, 13, 14, 15, 20), ids(comics + read, Choices(seriesStatus = SeriesStatus.ONGOING)))
    }

    @Test
    fun publisherIgnoresCaseAndNeverMatchesAMissingOne() {
        assertEquals(listOf(11, 12), ids(comics, Choices(publisher = "IMAGE")))
        assertEquals(listOf(13), ids(comics, Choices(publisher = "DC Comics")))
        assertEquals(emptyList<Int>(), ids(comics, Choices(publisher = "DC")))
    }

    @Test
    fun combinesWithStatusSearchListAndOrigin() {
        val fantasy = Choices(genres = listOf("Science fiction"))
        assertEquals(listOf(1), ids(books, fantasy, filter = Filter.READING))
        assertEquals(listOf(1), ids(books, fantasy, search = "herbert"))
        assertEquals(listOf(5), ids(books, fantasy, list = ReadingList(7, "Mine", novelIds = listOf(2, 5))))
        val manga = listOf(
            NovelSummary(1, "A", medium = "manga", originCountry = "JP", completed = true),
            NovelSummary(2, "B", medium = "manga", originCountry = "KR", completed = true),
        )
        assertEquals(listOf(2), ids(manga, Choices(seriesStatus = SeriesStatus.COMPLETED), origin = Origin.Filter.KOREAN))
        // And with each other.
        assertEquals(listOf(2), ids(books, Choices(genres = listOf("Fantasy"), audiobook = HasAudiobook.YES, series = InSeries.IN_SERIES)))
    }

    @Test
    fun countsFollowTheChoices() {
        assertEquals(2, LibraryFilter.count(books, null, Filter.ALL, choices = Choices(genres = listOf("Fantasy"))))
        assertEquals(1, LibraryFilter.count(books, null, Filter.READING, choices = Choices(fiction = Fiction.FICTION)))
        assertEquals(1, LibraryFilter.count(books, ReadingList(7, "Mine", novelIds = listOf(2, 3)), Filter.ALL, choices = Choices(genres = listOf("Fantasy"))))
    }

    // Offered, in effect

    @Test
    fun eachShelfOffersItsOwnFilters() {
        val onBooks = LibraryFilter.offered(books, Shelf.BOOKS)
        assertEquals(
            Offered(
                genres = listOf("Fantasy", "Science fiction", "History", "Literary & classics"),
                fiction = true, audiobook = true, series = true,
            ),
            onBooks,
        )
        assertEquals(
            Offered(genres = listOf("Fantasy"), seriesStatus = true, publishers = listOf("DC Comics", "Image")),
            LibraryFilter.offered(comics, Shelf.COMICS),
        )
        // Fields another shelf's filter reads are not offered where the filter isn't.
        val novel = NovelSummary(1, genres = listOf("Isekai"), fiction = true, publisher = "Yen", series = "S", audiobook = AudiobookRef(1), completed = true)
        listOf(Shelf.NOVELS, Shelf.MANGA).forEach {
            assertEquals(Offered(genres = listOf("Isekai"), seriesStatus = true), LibraryFilter.offered(listOf(novel), it))
        }
    }

    @Test
    fun anOlderServerOffersNothingAndRememberedChoicesAreIgnored() {
        val old = listOf(NovelSummary(1, medium = "book"), NovelSummary(2, medium = "book"))
        val chosen = Choices(listOf("Fantasy"), Fiction.FICTION, SeriesStatus.COMPLETED, HasAudiobook.YES, InSeries.IN_SERIES, "Image")
        assertEquals(Offered(), LibraryFilter.offered(old, Shelf.BOOKS))
        assertEquals(Choices(), LibraryFilter.effective(chosen, Offered()))
        // Every server says whether a series is complete: that filter stays.
        val comics = LibraryFilter.offered(listOf(NovelSummary(1, medium = "comic")), Shelf.COMICS)
        assertEquals(Offered(seriesStatus = true), comics)
        assertEquals(Choices(seriesStatus = SeriesStatus.COMPLETED), LibraryFilter.effective(chosen, comics))
        Shelf.entries.forEach { assertEquals(Offered(), LibraryFilter.offered(emptyList(), it)) }
    }

    @Test
    fun aGenreOrPublisherNoLongerThereIsIgnored() {
        val offered = LibraryFilter.offered(comics, Shelf.COMICS)
        val effective = LibraryFilter.effective(Choices(genres = listOf("History", "Fantasy"), publisher = "Marvel"), offered)
        assertEquals(Choices(genres = listOf("Fantasy")), effective)
        // Another spelling of a publisher is the same one, shown as listed.
        assertEquals("Image", LibraryFilter.effective(Choices(publisher = "image"), offered).publisher)
        // What is offered stays.
        val kept = Choices(listOf("Fantasy"), Fiction.NON_FICTION, audiobook = HasAudiobook.YES, series = InSeries.STANDALONE)
        assertEquals(kept, LibraryFilter.effective(kept, LibraryFilter.offered(books, Shelf.BOOKS)))
    }

    @Test
    fun optionsAreOrdered() {
        // The most common first, then by name.
        assertEquals(listOf("B", "A", "C"), LibraryFilter.genreOptions(listOf(listOf("C", "B"), listOf("B", "A"), emptyList())))
        assertEquals(listOf("Ångström", "beta", "Zed"), LibraryFilter.names(listOf("Zed", " beta ", "", "  ", "BETA", "Ångström")))
    }

    // Chips

    @Test
    fun everyChoiceIsAChipAndCounts() {
        val choices = Choices(listOf("Fantasy", "Horror"), Fiction.NON_FICTION, SeriesStatus.ONGOING, HasAudiobook.YES, InSeries.STANDALONE, "Image")
        val active = LibraryFilter.active(Filter.READING, Origin.Filter.KOREAN, choices)
        assertEquals(
            listOf("Reading", "Korean", "Fantasy", "Horror", "Non-fiction", "Ongoing", "Has an audiobook", "Standalone", "Image"),
            active.map { it.label },
        )
        assertEquals("Filters · 9", LibraryFilter.filtersLabel(active.size))
        assertEquals(listOf("In a series"), LibraryFilter.active(Filter.ALL, Origin.Filter.ALL, Choices(series = InSeries.IN_SERIES)).map { it.label })
        assertEquals(emptyList<Active>(), LibraryFilter.active(Filter.ALL, Origin.Filter.ALL, Choices()))
    }

    @Test
    fun removingEachChipLeavesNothing() {
        val choices = Choices(listOf("Fantasy", "Horror"), Fiction.FICTION, SeriesStatus.COMPLETED, HasAudiobook.YES, InSeries.IN_SERIES, "Image")
        val active = LibraryFilter.active(Filter.ALL, Origin.Filter.ALL, choices)
        active.forEach { chip -> assertEquals(active - chip, LibraryFilter.active(Filter.ALL, Origin.Filter.ALL, choices.without(chip))) }
        assertEquals(Choices(), active.fold(choices) { left, chip -> left.without(chip) })
        // The reading status is not one of these.
        assertEquals(choices, choices.without(Active.Status(Filter.READING)))
    }

    @Test
    fun chipKeysDifferForTheSameWord() {
        val active = LibraryFilter.active(Filter.ALL, Origin.Filter.ALL, Choices(genres = listOf("Horror"), publisher = "Horror"))
        assertEquals(2, active.map { it.key }.distinct().size)
    }

    @Test
    fun aGenreIsToggled() {
        val one = Choices().toggled("Fantasy")
        assertEquals(listOf("Fantasy"), one.genres)
        assertEquals(listOf("Fantasy", "Horror"), one.toggled("Horror").genres)
        assertEquals(Choices(), one.toggled("Fantasy"))
    }

    @Test
    fun aFilteredShelfIsNotGrouped() {
        val series = listOf(NovelSummary(1, "One", medium = "book", series = "S", fiction = true), NovelSummary(2, "Two", medium = "book", series = "S", fiction = true))
        fun tiles(choices: Choices) = BookSeries.libraryTiles(series, Shelf.BOOKS, "", Filter.ALL, Origin.Filter.ALL, selecting = false, choices = choices).size
        assertEquals(1, tiles(Choices()))
        assertEquals(2, tiles(Choices(fiction = Fiction.FICTION)))
    }

    // Remembered

    @Test
    fun choicesAreRemembered() {
        val choices = Choices(listOf("Comedy & humour", "Children's"), Fiction.NON_FICTION, SeriesStatus.ONGOING, HasAudiobook.YES, InSeries.STANDALONE, "Dark Horse")
        assertEquals(choices, Choices.decoded(choices.encoded()))
        assertEquals(Choices(), Choices.decoded(Choices().encoded()))
        assertEquals(Choices(), Choices.decoded(null))
        assertEquals(Choices(), Choices.decoded("not json"))
        // A later version's option or field costs only itself.
        assertEquals(Choices(genres = listOf("Fantasy")), Choices.decoded("""{"genres":["Fantasy"],"fiction":"SOMETIMES","era":"1990s"}"""))
    }

    // Decoding

    @Test
    fun decodesWithAndWithoutTheFields() {
        val novels = NovarrJson.decodeFromString(
            NovelsEnvelope.serializer(),
            """{"novels":[
                {"id":1,"medium":"book","genres":["Fantasy","Horror"],"fiction":true,"publisher":null},
                {"id":2,"medium":"book","genres":[],"fiction":false},
                {"id":3,"medium":"comic","genres":["Horror"],"fiction":null,"publisher":"Image"},
                {"id":4},
                {"id":5,"genres":null,"fiction":"perhaps","publisher":{"name":"X"}},
                {"id":6,"genres":"Fantasy","fiction":{}}
            ]}""",
        ).novels
        // A malformed value never drops the series.
        assertEquals(listOf(1, 2, 3, 4, 5, 6), novels.map { it.id })
        assertEquals(listOf(listOf("Fantasy", "Horror"), emptyList(), listOf("Horror"), emptyList(), emptyList(), emptyList()), novels.map { it.genres })
        assertEquals(listOf(true, false, null, null, null, null), novels.map { it.fiction })
        assertEquals(listOf(null, null, "Image", null, null, null), novels.map { it.publisher })
    }

    @Test
    fun theOfflineLibraryKeepsTheFieldsAndAnOldOneStillLoads() = runTest {
        val dir = Files.createTempDirectory("choices").toFile()
        val store = OfflineStore(dir)
        val library = listOf(books[0], comics[0], books[3])
        store.save(library, OfflineStore.Key.novels)
        assertEquals(library, store.load(OfflineStore.Key.novels))

        // As 1.49 wrote it: none of the new fields.
        val old = NovarrJson.encodeToString(ListSerializer(NovelSummary.serializer()), listOf(NovelSummary(1, "One"))).replace(",\"genres\":[]", "")
        assertEquals(false, listOf("genres", "fiction", "publisher").any { old.contains("\"$it\"") })
        File(dir, "novels.json").writeText(old)
        val back = OfflineStore(dir).load(OfflineStore.Key.novels)!!.single()
        assertEquals(emptyList<String>(), back.genres)
        assertNull(back.fiction)
        assertNull(back.publisher)
    }
}
