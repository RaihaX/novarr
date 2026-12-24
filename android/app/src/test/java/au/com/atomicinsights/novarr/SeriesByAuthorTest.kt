package au.com.atomicinsights.novarr

import java.util.Locale
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertSame
import org.junit.Assert.assertTrue
import org.junit.Test
import au.com.atomicinsights.novarr.api.NovarrJson
import au.com.atomicinsights.novarr.api.SeriesByAuthorAnswer
import au.com.atomicinsights.novarr.domain.SeriesByAuthor
import au.com.atomicinsights.novarr.store.OfflineStore

/** "Series by author": the answer, its wording and the find field. */
class SeriesByAuthorTest {
    private fun decode(json: String) = NovarrJson.decodeFromString(SeriesByAuthorAnswer.serializer(), json)

    private val full = """
        {"authors": [
          {"key": "ada wren", "name": "Ada Wren", "initial": "A", "series": [
            {"key": "sea", "name": "Sea", "held": 2, "listed": 3, "known": true, "works": 2, "theirs": 2},
            {"key": "élan", "name": "Élan  Vital", "held": 1, "listed": 1, "known": false, "works": 1, "theirs": 1}]},
          {"key": "bo lark", "name": "Bo Łark", "initial": "B", "series": [
            {"key": "sea", "name": "Sea", "held": 2, "listed": 3, "known": true, "works": 2, "theirs": 1},
            {"key": "the owl's nest", "name": "The Owl’s Nest", "held": 4, "listed": 4, "known": false, "works": 4, "theirs": 4}]},
          {"key": "", "name": "Unknown author", "initial": "#", "series": [
            {"key": "stray", "name": "Stray", "held": 1, "listed": 5, "known": true, "works": 1, "theirs": 1}]}],
         "totals": {"authors": 2, "series": 4}, "author": null, "filtered": false}
    """.trimIndent()
    private val page = SeriesByAuthor.page(decode(full))

    /** "Ada Wren: Sea, Élan  Vital" per author. */
    private fun shape(authors: List<SeriesByAuthor.Author>) = authors.map { a -> "${a.name}: ${a.series.joinToString { it.name }}" }
    private fun found(query: String) = shape(SeriesByAuthor.find(page.authors, query))

    private fun series(held: Int, listed: Int, known: Boolean, works: Int = held, theirs: Int = works) =
        SeriesByAuthor.Series("id", "Sea", held, listed, known, works, theirs, "sea")

    // The answer

    @Test
    fun decodesAFullAnswerInTheServersOrder() {
        val answer = decode(full)
        assertEquals(listOf("ada wren", "bo lark", ""), answer.authors.map { it.key })
        assertEquals("A", answer.authors[0].initial)
        assertEquals(4, answer.totals?.series)
        assertNull(answer.author)
        assertFalse(answer.filtered)

        assertEquals(listOf("Ada Wren: Sea, Élan  Vital", "Bo Łark: Sea, The Owl’s Nest", "Unknown author: Stray"), shape(page.authors))
        assertEquals(4, page.totalSeries)
        assertEquals(2, page.totalAuthors)
        assertNull(page.notFound)
    }

    @Test
    fun looseAndWrongTypedFieldsNeverFailTheAnswer() {
        val answer = decode(
            """{"authors": [
                 {"key": 7, "name": "Ada Wren", "future": {"x": 1}, "series": [
                   {"key": "sea", "name": "Sea", "held": "2", "listed": "3", "known": 1, "works": 2, "theirs": [1]},
                   "not a series", {"key": "nameless", "held": 3},
                   {"name": "Odd", "held": {"n": 1}, "listed": null, "known": true}]},
                 null, 12, {"name": "Nobody", "series": "none"}],
               "totals": "many", "author": {"a": 1}, "filtered": "yes?"}""",
        )
        assertNull(answer.totals)
        assertNull(answer.author)
        assertFalse(answer.filtered)
        val page = SeriesByAuthor.page(answer)
        // A series without a name and an author without series are left out.
        assertEquals(listOf("Ada Wren: Sea, Odd"), shape(page.authors))
        assertEquals("2 of 3", SeriesByAuthor.line(page.authors[0].series[0]))
        assertEquals("0 books", SeriesByAuthor.line(page.authors[0].series[1]))
    }

    @Test
    fun missingFieldsReadAsNothing() {
        val empty = SeriesByAuthor.page(decode("{}"))
        assertTrue(empty.authors.isEmpty())
        assertEquals(0, empty.totalSeries)
        assertFalse(empty.filtered)

        // Without totals: counted from the list, a co-written series once, "Unknown author" not an author.
        val counted = SeriesByAuthor.page(decode(full).copy(totals = null))
        assertEquals(4, counted.totalSeries)
        assertEquals(2, counted.totalAuthors)
        assertEquals("Unknown author", SeriesByAuthor.page(decode("""{"authors": [{"series": [{"name": "Stray"}]}]}""")).authors.single().name)
    }

    @Test
    fun anAuthorAskedForIsFilteredOrNotFound() {
        val filtered = SeriesByAuthor.page(decode(full).copy(author = "Ada Wren", filtered = true))
        assertTrue(filtered.filtered)
        assertNull(filtered.notFound)
        val missing = SeriesByAuthor.page(decode(full).copy(author = " Cy Finch "))
        assertFalse(missing.filtered)
        assertEquals("Cy Finch", missing.notFound)
    }

    @Test
    fun rowsAreHeadingsThenSeriesWithUniqueIds() {
        val rows = SeriesByAuthor.rows(page.authors)
        assertEquals(8, rows.size)
        assertEquals(listOf(true, false), rows.subList(1, 3).map { (it as SeriesByAuthor.Row.Line).first })
        assertEquals(rows.size, rows.map { it.id }.toSet().size)
        // Even when the server repeats itself.
        val twice = decode(full).let { it.copy(authors = it.authors + it.authors.map { a -> a.copy(series = a.series + a.series) }) }
        val ids = SeriesByAuthor.rows(SeriesByAuthor.page(twice).authors).map { it.id }
        assertEquals(ids.size, ids.toSet().size)
    }

    // Wording

    @Test
    fun theLineSaysHowMuchTheLibraryHas() {
        val en = Locale.ENGLISH
        assertEquals("3 of 9", SeriesByAuthor.line(series(3, 9, known = true), en))
        assertEquals("3 of 9 in your library", SeriesByAuthor.spokenLine(series(3, 9, known = true), en))
        assertEquals("1 book", SeriesByAuthor.line(series(1, 1, known = false), en))
        assertEquals("2 books", SeriesByAuthor.spokenLine(series(2, 2, known = false), en))
        assertEquals("1,200 of 1,500", SeriesByAuthor.line(series(1200, 1500, known = true), en))
        assertEquals("3 of 9 · 1 by this author", SeriesByAuthor.line(series(3, 9, known = true, works = 3, theirs = 1), en))
        assertEquals("3 of 9 in your library · 1 by this author", SeriesByAuthor.spokenLine(series(3, 9, known = true, works = 3, theirs = 1), en))
        assertEquals("4 books · 2 by this author", SeriesByAuthor.line(series(4, 4, known = false, theirs = 2), en))
    }

    @Test
    fun aSeriesIsCompleteWhenTheLibraryHasAllOfAKnownList() {
        assertTrue(series(9, 9, known = true).complete)
        assertFalse(series(3, 9, known = true).complete)
        // Nothing says how long the series is: "2 books" is never all of it.
        assertFalse(series(2, 2, known = false).complete)
    }

    @Test
    fun theTotalsLine() {
        val en = Locale.ENGLISH
        assertEquals("1,017 series · 541 authors", SeriesByAuthor.totals(page.copy(totalSeries = 1017, totalAuthors = 541), en))
        assertEquals("1 series · 1 author", SeriesByAuthor.totals(page.copy(totalSeries = 1, totalAuthors = 1), en))
        assertEquals("2 series · 0 authors", SeriesByAuthor.totals(page.copy(totalSeries = 2, totalAuthors = 0), en))
    }

    // Find

    @Test
    fun anAuthorsNameShowsAllTheirSeries() {
        assertEquals(listOf("Ada Wren: Sea, Élan  Vital"), found("wren"))
        assertEquals(listOf("Unknown author: Stray"), found("unknown"))
    }

    @Test
    fun aSeriesNameShowsOnlyThatSeriesUnderEachAuthor() {
        assertEquals(listOf("Ada Wren: Sea", "Bo Łark: Sea"), found("sea"))
        assertEquals(listOf("Unknown author: Stray"), found("stray"))
    }

    @Test
    fun accentsCaseQuotesAndSpacesDontMatter() {
        assertEquals(listOf("Ada Wren: Élan  Vital"), found("  ELAN   vital "))
        assertEquals(listOf("Bo Łark: Sea, The Owl’s Nest"), found("bo lark"))
        assertEquals(listOf("Bo Łark: Sea, The Owl’s Nest"), found("BO ŁARK"))
        assertEquals(listOf("Bo Łark: The Owl’s Nest"), found("owl's"))
        assertEquals(listOf("Bo Łark: The Owl’s Nest"), found("owl‘s"))
        assertEquals("strasse aeoe do \"x\"", SeriesByAuthor.fold("\tStraße\u00a0ÆŒ  ĐØ “X” "))
    }

    @Test
    fun nothingMatchesAndAnEmptyQueryShowsEverybody() {
        assertTrue(found("zebra").isEmpty())
        assertSame(page.authors, SeriesByAuthor.find(page.authors, ""))
        assertSame(page.authors, SeriesByAuthor.find(page.authors, "   "))
    }

    // The saved copy

    @Test
    fun theSavedCopyIsKeptPerAuthorAskedFor() {
        val all = OfflineStore.Key.seriesByAuthor().path
        assertEquals(all, OfflineStore.Key.seriesByAuthor("  ").path)
        assertNotEquals(all, OfflineStore.Key.seriesByAuthor("Ada Wren").path)
        assertEquals(OfflineStore.Key.seriesByAuthor("Ada Wren").path, OfflineStore.Key.seriesByAuthor(" ada  wren").path)
        assertNotEquals(OfflineStore.Key.seriesByAuthor("Ada Wren").path, OfflineStore.Key.seriesByAuthor("Bo Lark").path)
    }
}
