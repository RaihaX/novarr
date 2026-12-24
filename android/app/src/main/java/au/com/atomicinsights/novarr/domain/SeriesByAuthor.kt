package au.com.atomicinsights.novarr.domain

import java.text.Normalizer
import java.util.Locale
import au.com.atomicinsights.novarr.api.SeriesByAuthorAnswer

/**
 * "Series by author": every book series of the library under its authors, as
 * the website's page of that name. The order is the server's. Pure, for tests.
 */
object SeriesByAuthor {
    const val UNKNOWN_AUTHOR = "Unknown author"

    /** A series under one author. [folded]: its name as [find] compares it. [id]: unique on the page. */
    data class Series(
        val id: String,
        val name: String,
        val held: Int,
        val listed: Int,
        val known: Boolean,
        val works: Int,
        val theirs: Int,
        val folded: String,
    ) {
        /** The library has every book of the series ("9 of 9"). */
        val complete: Boolean get() = known && held == listed
    }

    /** An author's heading and series. [folded] and [id] as for [Series]. */
    data class Author(
        val id: String,
        val name: String,
        val series: List<Series>,
        val folded: String,
        /** Somebody, with a page of their own; false for "Unknown author". */
        val known: Boolean,
    )

    data class Page(
        val authors: List<Author>,
        val totalSeries: Int,
        val totalAuthors: Int,
    )

    /** A line of the list: an author's heading, or one of their series ([first]: right under the heading). */
    sealed interface Row {
        val id: String

        data class Heading(val author: Author) : Row {
            override val id get() = author.id
        }

        data class Line(val series: Series, val first: Boolean) : Row {
            override val id get() = series.id
        }
    }

    /**
     * The page of an answer, its names folded once for [find]. A series
     * without a name can't be opened and is left out, as is an author left
     * with none.
     */
    fun page(answer: SeriesByAuthorAnswer): Page {
        // List keys must be unique whatever the server sent: a repeated one is numbered.
        val used = HashSet<String>()
        fun unique(id: String): String = if (used.add(id)) id else generateSequence(2) { it + 1 }.map { "$id#$it" }.first(used::add)

        val authors = answer.authors.mapNotNull { author ->
            val key = author.key.orEmpty()
            val id = unique("author:$key")
            val series = author.series.mapNotNull { one ->
                val name = one.name?.takeIf(String::isNotBlank) ?: return@mapNotNull null
                series(unique("$id/${one.key ?: name}"), name, one.held, one.listed, one.known, one.works, one.theirs)
            }
            val name = author.name?.takeIf(String::isNotBlank) ?: key.ifBlank { UNKNOWN_AUTHOR }
            if (series.isEmpty()) null else Author(id, name, series, fold(name), known = key.isNotBlank())
        }
        return Page(
            authors = authors,
            totalSeries = answer.totals?.series ?: answer.authors.flatMap { it.series }.mapNotNull { it.key ?: it.name }.distinct().size,
            // "Unknown author" is a heading, not an author.
            totalAuthors = answer.totals?.authors ?: answer.authors.count { !it.key.isNullOrBlank() },
        )
    }

    /** A series of the figures the server sent, those it left out filled in (an author's page has the same: [AuthorPage]). */
    fun series(id: String, name: String, held: Int?, listed: Int?, known: Boolean, works: Int?, theirs: Int?): Series {
        val have = held ?: works ?: 0
        val all = works ?: have
        return Series(
            id = id,
            name = name,
            held = have,
            listed = listed ?: have,
            known = known && listed != null,
            works = all,
            theirs = theirs ?: all,
            folded = fold(name),
        )
    }

    /**
     * What the find field leaves: an author whose name holds [query] with all
     * their series, else the author with the series whose names hold it.
     * Everybody for an empty query.
     */
    fun find(authors: List<Author>, query: String): List<Author> {
        val wanted = fold(query)
        if (wanted.isEmpty()) return authors
        return authors.mapNotNull { author ->
            if (wanted in author.folded) return@mapNotNull author
            author.series.filter { wanted in it.folded }.takeIf { it.isNotEmpty() }?.let { author.copy(series = it) }
        }
    }

    /** The authors as the list's lines. */
    fun rows(authors: List<Author>): List<Row> = authors.flatMap { author ->
        listOf(Row.Heading(author)) + author.series.mapIndexed { index, series -> Row.Line(series, first = index == 0) }
    }

    /** A name as [find] compares it, the website's rule: lower case, no accents, plain quotes, single spaces. */
    fun fold(text: String): String {
        val plain = Normalizer.normalize(text.lowercase(Locale.ROOT), Normalizer.Form.NFD)
        val folded = StringBuilder(plain.length)
        for (c in plain) {
            when {
                c in '\u0300'..'\u036f' -> Unit
                // Spaces of any kind as one, none at the start.
                c.isWhitespace() -> if (folded.isNotEmpty() && folded.last() != ' ') folded.append(' ')
                else -> folded.append(WHOLE[c] ?: c)
            }
        }
        return folded.trimEnd().toString()
    }

    /** The letters NFD leaves whole, and a phone keyboard's curly quotes. */
    private val WHOLE = mapOf(
        'ł' to "l", 'ø' to "o", 'đ' to "d", 'ß' to "ss", 'æ' to "ae", 'œ' to "oe",
        '‘' to "'", '’' to "'", '“' to "\"", '”' to "\"",
    )

    /** "1,017 series · 541 authors". */
    fun totals(page: Page, locale: Locale = Locale.getDefault()): String =
        "${seriesCount(page.totalSeries, locale)} · ${number(page.totalAuthors, locale)} ${if (page.totalAuthors == 1) "author" else "authors"}"

    /** "3 series" (the same for one). */
    fun seriesCount(n: Int, locale: Locale = Locale.getDefault()): String = "${number(n, locale)} series"

    /**
     * How much of a series the library has: "3 of 9", or "2 books" when
     * nobody knows how many there are; " · 1 by this author" when only some
     * of them are theirs.
     */
    fun line(series: Series, locale: Locale = Locale.getDefault()): String = line(series, "", locale)

    /** [line] read out: "3 of 9 in your library". */
    fun spokenLine(series: Series, locale: Locale = Locale.getDefault()): String = line(series, " in your library", locale)

    private fun line(series: Series, afterOf: String, locale: Locale): String {
        val held = when {
            series.known -> "${number(series.held, locale)} of ${number(series.listed, locale)}$afterOf"
            series.held == 1 -> "1 book"
            else -> "${number(series.held, locale)} books"
        }
        return if (series.theirs < series.works) "$held · ${number(series.theirs, locale)} by this author" else held
    }

    private fun number(n: Int, locale: Locale): String = StatsFormat.grouped(n.toLong(), locale)
}
