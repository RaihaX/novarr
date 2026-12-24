package au.com.atomicinsights.novarr

import java.util.Locale
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import au.com.atomicinsights.novarr.api.AuthorCatalogueAnswer
import au.com.atomicinsights.novarr.api.NovarrJson
import au.com.atomicinsights.novarr.api.ServerMeta
import au.com.atomicinsights.novarr.domain.AuthorPage
import au.com.atomicinsights.novarr.domain.AuthorPage.Offer
import au.com.atomicinsights.novarr.domain.AuthorPage.State
import au.com.atomicinsights.novarr.domain.SeriesByAuthor
import au.com.atomicinsights.novarr.store.OfflineStore

/** An author's page: the answer, its wording, its rows and what an Add changes. */
class AuthorPageTest {
    private val en = Locale.ENGLISH
    private fun decode(json: String) = NovarrJson.decodeFromString(AuthorCatalogueAnswer.serializer(), json)
    private fun page(json: String): AuthorPage.Page = AuthorPage.page(decode(json), "Asked For")

    private val full = """
        {"author": {"name": "Ada Wren", "key": "ada wren"}, "also": ["Bo Lark"],
         "catalogue": {"state": "found", "name": "A. Wren", "url": "https://hardcover.app/authors/the-author",
                       "checked_at": "2026-12-24T10:00:00+00:00", "linked_by_owner": false},
         "can_add": true, "add_all_spacing_minutes": 45,
         "library": [{"key": "sea", "name": "Sea", "held": 1, "listed": 3, "known": true, "works": 1, "theirs": 1,
                      "description": "Salt.", "completed": false, "cover_url": null, "hardcover_name": "Sea Saga"}],
         "more": [{"hardcover_id": 92, "name": "Anthology", "url": "https://hardcover.app/series/series-92", "description": null,
                   "books_count": 5, "completed": null, "years": [2010, 2012], "cover_url": null, "held": 1, "missing": 3, "to_add": 2,
                   "entries": [
                     {"position": 1, "title": "Tide", "authors": ["Ada Wren"], "year": 2010, "cover_url": null, "in_library": true, "novel_id": 12, "wanted": null},
                     {"position": 2, "title": "Undertow", "authors": ["Cy Finch", "Ada Wren"], "year": 2011, "cover_url": "https://covers.example/2.jpg", "in_library": false, "novel_id": null, "wanted": null},
                     {"position": 2.5, "title": "Ebb", "authors": [], "year": null, "cover_url": null, "in_library": false, "novel_id": null, "wanted": true},
                     {"position": null, "title": "Drift", "authors": ["Ada Wren"], "year": 2012, "cover_url": null, "in_library": false, "novel_id": null, "wanted": null}]}],
         "minor": [{"hardcover_id": 93, "name": "Oddments", "url": null, "description": "Bits.", "books_count": 1, "completed": true,
                    "years": null, "cover_url": null, "held": 0, "missing": 1, "to_add": 1,
                    "entries": [{"position": 1, "title": "Scrap", "authors": ["Ada Wren"], "year": null, "cover_url": null, "in_library": false, "novel_id": null, "wanted": null}]}]}
    """.trimIndent()
    private val page: AuthorPage.Page = page(full)
    private val card = page.more.single()
    private val undertow = card.entries[1]

    private fun held(have: Int, of: Int, known: Boolean = true, works: Int = have, theirs: Int = works, complete: Boolean = false, hardcoverName: String? = null) =
        AuthorPage.Held(SeriesByAuthor.series("id", "Sea", have, of, known, works, theirs), null, complete, null, hardcoverName)

    // The answer

    @Test
    fun decodesAFullAnswer() {
        assertEquals("Ada Wren", page.name)
        assertEquals(listOf("Bo Lark"), page.also)
        assertEquals(State.FOUND, page.state)
        assertEquals("A. Wren", page.catalogueName)
        assertEquals("https://hardcover.app/authors/the-author", page.catalogueUrl)
        assertTrue(page.canAdd)
        assertEquals(45, page.spacingMinutes)

        val sea = page.library.single()
        assertEquals("Sea", sea.series.name)
        assertEquals("Salt.", sea.description)
        assertFalse(sea.complete)
        assertNull(sea.coverUrl)

        assertEquals(92, card.hardcoverId)
        assertEquals(2010 to 2012, card.years)
        assertFalse(card.complete)
        assertEquals(listOf(1, 3, 2), listOf(card.held, card.missing, card.toAdd))
        assertEquals(listOf("1", "2", "2.5", null), card.entries.map { it.number })
        assertEquals(12, card.entries[0].novelId)
        assertEquals(listOf(null, null, "On the wanted list", null), card.entries.map { it.asked })
        // Looked for by its first author, or the page's when it names none.
        assertEquals(listOf("Ada Wren", "Cy Finch", "Ada Wren", "Ada Wren"), card.entries.map { it.author })

        assertTrue(page.minor.single().complete)
        assertNull(page.minor.single().years)
        assertNull(page.minor.single().url)
    }

    @Test
    fun looseAndWrongTypedFieldsNeverFailTheAnswer() {
        val page = page(
            """{"author": "Ada", "also": ["Bo Lark", " ", {"x": 1}, null, "Bo Lark"], "catalogue": {"state": 5, "url": "javascript:alert(1)"},
                "can_add": 1, "add_all_spacing_minutes": -4,
                "library": [{"key": 7, "name": "Sea", "held": "2", "listed": {"n": 1}, "known": true}, {"held": 3}, "sea"],
                "more": [{"hardcover_id": "92", "name": "Anthology", "url": "ftp://x", "years": "2010", "completed": "perhaps",
                          "entries": [{"title": "Tide", "position": "x", "year": [], "authors": "Ada", "in_library": "true", "novel_id": "12", "wanted": "maybe"},
                                      {"title": " "}, 4, {"title": "Undertow", "authors": [null, "Cy Finch"]}]},
                         {"hardcover_id": 1}, null],
                "minor": {"a": 1}}""",
        )
        assertEquals("Asked For", page.name)
        assertEquals(listOf("Bo Lark"), page.also)
        assertEquals(State.OFF, page.state)
        assertNull(page.catalogueUrl)
        assertTrue(page.canAdd)
        assertEquals(0, page.spacingMinutes)
        assertEquals("2 books", AuthorPage.libraryLine(page.library.single(), en))
        val card = page.more.single()
        assertEquals(92, card.hardcoverId)
        assertNull(card.url)
        assertNull(card.years)
        assertFalse(card.complete)
        assertEquals(listOf("Tide", "Undertow"), card.entries.map { it.title })
        assertTrue(card.entries[0].inLibrary)
        assertNull(card.entries[0].number)
        assertNull(card.entries[0].year)
        assertNull(card.entries[0].asked)
        assertEquals("Cy Finch", card.entries[1].author)
        // The figures left out are counted from the books.
        assertEquals(listOf(1, 1, 1), listOf(card.held, card.missing, card.toAdd))
        assertTrue(page.minor.isEmpty())
    }

    @Test
    fun missingFieldsReadAsNothing() {
        val empty = page("{}")
        assertEquals("Asked For", empty.name)
        assertEquals(State.OFF, empty.state)
        assertFalse(empty.canAdd)
        assertEquals(30, empty.spacingMinutes)
        assertTrue(empty.also.isEmpty() && empty.library.isEmpty() && empty.more.isEmpty() && empty.minor.isEmpty())
        assertTrue(AuthorPage.rows(empty, emptySet(), minorShown = false).isEmpty())
    }

    // Rows

    @Test
    fun booksAndMinorSeriesShowOnlyWhenOpened() {
        val folded = AuthorPage.rows(page, emptySet(), minorShown = false)
        assertEquals(
            listOf("Heading", "Library", "Heading", "Series", "Books", "AddAll", "Minor"),
            folded.map { it::class.java.simpleName },
        )
        assertEquals(listOf("In the library", "More on Hardcover"), folded.filterIsInstance<AuthorPage.Row.Heading>().map { it.text })

        val open = AuthorPage.rows(page, setOf(card.id), minorShown = true)
        assertEquals(listOf("Tide", "Undertow", "Ebb", "Drift"), open.filterIsInstance<AuthorPage.Row.Book>().map { it.entry.title })
        assertEquals(listOf("Anthology", "Oddments"), open.filterIsInstance<AuthorPage.Row.Series>().map { it.card.name })
        assertEquals(open.size, open.map { it.id }.toSet().size)
    }

    @Test
    fun rowIdsAreUniqueEvenWhenTheServerRepeatsItselfAndTheSameAfterAReload() {
        val answer = decode(full)
        val twice = AuthorPage.page(answer.copy(library = answer.library + answer.library, more = answer.more + answer.more, minor = answer.more), "x")
        val ids = AuthorPage.rows(twice, (twice.more + twice.minor).map { it.id }.toSet(), minorShown = true).map { it.id }
        assertEquals(ids.size, ids.toSet().size)
        assertEquals(card.entries.map { it.id }, page(full).more.single().entries.map { it.id })
    }

    @Test
    fun addAllIsTheOwnersWhileSomethingIsLeftToAdd() {
        fun offered(page: AuthorPage.Page) = AuthorPage.rows(page, emptySet(), false).any { it is AuthorPage.Row.AddAll }
        assertTrue(offered(page))
        assertFalse(offered(page.copy(canAdd = false)))
        assertFalse(offered(page.copy(more = listOf(card.copy(toAdd = 0)))))
    }

    @Test
    fun whatABookOffers() {
        val (tide, missing, ebb) = card.entries
        assertEquals(Offer.Said("In the library"), AuthorPage.offer(tide, canAdd = true, requestsOffered = true))
        assertEquals(Offer.Said("In the library"), AuthorPage.offer(tide, canAdd = false, requestsOffered = false))
        assertEquals(Offer.Add, AuthorPage.offer(missing, canAdd = true, requestsOffered = true))
        assertEquals(Offer.Said("On the wanted list"), AuthorPage.offer(ebb, canAdd = true, requestsOffered = true))
        assertEquals(Offer.Request, AuthorPage.offer(missing, canAdd = false, requestsOffered = true))
        assertEquals(Offer.Nothing, AuthorPage.offer(missing, canAdd = false, requestsOffered = false))
        val waiting = page(full.replace("\"wanted\": true", "\"wanted\": false")).more.single().entries[2]
        assertEquals(Offer.Said("Waiting for review"), AuthorPage.offer(waiting, canAdd = true, requestsOffered = true))
    }

    @Test
    fun requestsIsSearchedForTheTitleAndItsAuthor() {
        assertEquals("Undertow Cy Finch", AuthorPage.query(undertow))
        assertEquals("Ebb Ada Wren", AuthorPage.query(card.entries[2]))
    }

    // An Add

    @Test
    fun anAddedBookSaysSoAndLeavesOneLessToAdd() {
        val after = AuthorPage.added(page, undertow.id, "Waiting for review")
        assertEquals(1, after.more.single().toAdd)
        assertEquals(listOf(null, "Waiting for review", "On the wanted list", null), after.more.single().entries.map { it.asked })
        // Nothing else changed.
        assertEquals(page.minor, after.minor)
        assertEquals(page, after.copy(more = page.more))
        // Said again, or for a book gone from the page: the same page.
        assertEquals(after, AuthorPage.added(after, undertow.id, "On the wanted list"))
        assertEquals(page, AuthorPage.added(page, "gone", "On the wanted list"))
    }

    @Test
    fun leftToAddNeverGoesBelowNoneAndMinorSeriesCountToo() {
        val none = page.copy(more = listOf(card.copy(toAdd = 0)))
        assertEquals(0, AuthorPage.added(none, undertow.id, null).more.single().toAdd)
        val scrap = AuthorPage.added(page, page.minor.single().entries.single().id, null).minor.single()
        assertEquals(0, scrap.toAdd)
        assertEquals("On the wanted list", scrap.entries.single().asked)
    }

    // Wording

    @Test
    fun theTotalsLine() {
        assertEquals("1 series in the library · 2 more on Hardcover", AuthorPage.totals(page, en))
        assertEquals("1 series in the library", AuthorPage.totals(page.copy(more = emptyList(), minor = emptyList()), en))
        assertEquals("1 series in the library", AuthorPage.totals(page.copy(state = State.HIDDEN), en))
        assertEquals("0 series in the library · 1,200 more on Hardcover", AuthorPage.totals(page.copy(library = emptyList(), more = List(1199) { card }), en))
    }

    @Test
    fun theNoteAboutHardcoversList() {
        fun note(state: String, name: String = "null") =
            AuthorPage.stateNote(page("""{"author": {"name": "Ada Wren"}, "catalogue": {"state": "$state", "name": $name}}"""))
        assertEquals("Series list from Hardcover: A. Wren", note("found", "\"A. Wren\""))
        assertEquals("Series list from Hardcover: Ada Wren", note("found"))
        assertEquals("Looking this author up on Hardcover. Pull down to refresh in a minute.", note("looking"))
        assertEquals("Hardcover lists no series for this author.", note("none"))
        assertNull(note("hidden"))
        assertNull(note("off"))
        assertNull(note("something new"))
    }

    @Test
    fun theLibraryLine() {
        assertEquals("1 of 3 · “Sea Saga” on Hardcover", AuthorPage.libraryLine(page.library.single(), en))
        assertEquals("1 of 3 in your library · “Sea Saga” on Hardcover", AuthorPage.spokenLibraryLine(page.library.single(), en))
        assertEquals("1 book", AuthorPage.libraryLine(held(1, 1, known = false), en))
        assertEquals(
            "3 of 9 · 1 by this author · Complete · “Sea Saga” on Hardcover",
            AuthorPage.libraryLine(held(3, 9, theirs = 1, complete = true, hardcoverName = "Sea Saga"), en),
        )
    }

    @Test
    fun theLineOfASeriesOnHardcover() {
        assertEquals("1 of 4 in the library · 1 asked for · 2010–2012", AuthorPage.moreLine(card, canAdd = true, locale = en))
        assertEquals("1 of 4 in the library · 1 asked for · 2010 to 2012", AuthorPage.spokenMoreLine(card, canAdd = true, locale = en))
        // What was asked for is the owner's to see.
        assertEquals("1 of 4 in the library · 2010–2012", AuthorPage.moreLine(card, canAdd = false, locale = en))
        assertEquals("4 books · none in the library · 2010", AuthorPage.moreLine(card.copy(held = 0, years = 2010 to 2010), canAdd = false, locale = en))
        assertEquals("1 book · none in the library · Complete", AuthorPage.moreLine(page.minor.single(), canAdd = true, locale = en))
    }

    @Test
    fun addAllSaysHowMany() {
        assertEquals("Add the other 2", AuthorPage.addAllLabel(card, en))
        assertEquals("Add all 3 missing", AuthorPage.addAllLabel(card.copy(toAdd = 3), en))
    }

    @Test
    fun addAllAsksFirst() {
        assertEquals(
            "Add 2 books of “Anthology” to the wanted list? They are searched one every 30 minutes, so they do not use up the day's searches.",
            AuthorPage.addAllText(card, 30, en),
        )
        assertEquals(
            "Add 1 book of “Anthology” to the wanted list? They are searched one every minute, so they do not use up the day's searches.",
            AuthorPage.addAllText(card.copy(toAdd = 1), 1, en),
        )
        assertEquals("Add 2 books of “Anthology” to the wanted list? Each is searched at once.", AuthorPage.addAllText(card, 0, en))
    }

    @Test
    fun theMinorSeriesLine() {
        assertEquals("1,234 more that hardly anyone on Hardcover has", AuthorPage.minorLabel(1234, en))
    }

    // Meta and the saved copy

    @Test
    fun metaSaysWhetherAuthorsPagesAreOffered() {
        fun meta(more: String) = NovarrJson.decodeFromString(ServerMeta.serializer(), """{"app":"novarr","api_version":1$more}""")
        assertTrue(meta(""","series_authors":true,"author_catalogue":true""").let { it.seriesAuthors && it.authorCatalogue })
        assertTrue(meta(""","series_authors":true,"author_catalogue":false""").let { it.seriesAuthors && !it.authorCatalogue })
        assertFalse(meta("").let { it.seriesAuthors || it.authorCatalogue })
        assertFalse(meta(""","series_authors":null""").seriesAuthors)
    }

    @Test
    fun theSavedCopyIsKeptPerAuthor() {
        fun path(author: String) = OfflineStore.Key.authorCatalogue(author).path
        assertEquals(path("Ada Wren"), path(" ada  wren"))
        assertNotEquals(path("Ada Wren"), path("Bo Lark"))
        assertNotEquals(path("Ada Wren"), path("Ada Wren, Bo Lark"))
        assertNotEquals(OfflineStore.Key.seriesByAuthor.path, path("Ada Wren"))
    }
}
