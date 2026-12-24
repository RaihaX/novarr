package au.com.atomicinsights.novarr.domain

import java.util.Locale
import au.com.atomicinsights.novarr.api.AuthorCatalogueAnswer
import au.com.atomicinsights.novarr.api.CatalogueEntry
import au.com.atomicinsights.novarr.api.CatalogueSeries

/**
 * An author's page: the library's series of theirs, and the ones Hardcover
 * lists that the library lacks, as the website's page of that name. The
 * order is the server's. Pure, for tests.
 */
object AuthorPage {
    const val ON_WANTED_LIST = "On the wanted list"
    const val WAITING_FOR_REVIEW = "Waiting for review"
    const val IN_LIBRARY = "In the library"
    const val ADD_ALL_TITLE = "Add the missing books?"

    /** Add all timed out or lost its connection: the server may have done some of it. */
    const val ADD_ALL_NO_ANSWER = "No answer from the server. Some of the books may have been added."

    /**
     * Whether an HTTP [status] is Novarr's own answer. A gateway's is not
     * (502, 504, and 520 to 527 of the tunnel in front of it): the request
     * may have reached the server and run all the same.
     */
    fun isAnswer(status: Int): Boolean = status != 502 && status != 504 && status !in 520..527

    /** The refusal of an author the library has nothing by; any other 404 is a server from before the page. */
    const val UNKNOWN_AUTHOR_CODE = "unknown_author"

    /** The refusal of an Add for a book the library has by now. */
    const val IN_LIBRARY_CODE = "in_library"

    /** The refusal of an Add all for an author picked by name alone ([Page.uncertain]). */
    const val AUTHOR_UNCERTAIN_CODE = "author_uncertain"

    const val ADD_ALL_OFF =
        "Add all is off until the author is confirmed: open this author's page on the Novarr website and choose “This is the right author”."
    private const val DEFAULT_ADD_ALL_NOTE = "They are searched one after another."

    /** What is known of the author on Hardcover. An answer this app doesn't know says nothing, like [OFF]. */
    enum class State(val sent: String) {
        FOUND("found"), NONE("none"), LOOKING("looking"), HIDDEN("hidden"), OFF("off");

        companion object {
            fun from(sent: String?): State = entries.firstOrNull { it.sent.equals(sent?.trim(), ignoreCase = true) } ?: OFF
        }
    }

    data class Page(
        val name: String,
        /** The other people the field asked for names. */
        val also: List<String>,
        val state: State,
        /** Hardcover's name for the author ([name] when it gives none), and their page there. */
        val catalogueName: String,
        val catalogueUrl: String?,
        /** Hardcover's author was picked by name alone: no Add all until the owner confirms it on the website. */
        val uncertain: Boolean,
        /** The owner, while requests are on: Add, Search and Add all. */
        val canAdd: Boolean,
        /** What Add all costs, in the server's words; null when it gives none. */
        val addAllNote: String?,
        val library: List<Held>,
        val more: List<Card>,
        val minor: List<Card>,
    )

    /** One of the library's series. */
    data class Held(
        /** Its figures, as in the Series by author list. */
        val series: SeriesByAuthor.Series,
        val description: String?,
        val complete: Boolean,
        val coverUrl: String?,
        val hardcoverName: String?,
    )

    /** A series Hardcover lists. [id]: unique on the page, and the same after a reload. */
    data class Card(
        val id: String,
        val hardcoverId: Int?,
        val name: String,
        val url: String?,
        val description: String?,
        val complete: Boolean,
        val years: Pair<Int, Int>?,
        val coverUrl: String?,
        val held: Int,
        val missing: Int,
        /** How many of the missing books a set in the library holds. */
        val inSets: Int,
        /** What Add all would add: the missing books in no set and with no open request. */
        val toAdd: Int,
        val entries: List<Entry>,
    )

    /** A book of a [Card]. [id] as for [Card]. */
    data class Entry(
        val id: String,
        /** Its number as shown; null when it has none. */
        val number: String?,
        val title: String,
        /** Who to look for it by: its first author, else the page's. */
        val author: String,
        val year: Int?,
        val coverUrl: String?,
        val inLibrary: Boolean,
        val novelId: Int?,
        /** The library's set that holds it, when the library lacks the book by itself. */
        val inSet: InSet?,
        /** The owner's open request for it ("On the wanted list"); null when there is none. */
        val asked: String?,
    )

    /** A set in the library: its book there and its title, where known. */
    data class InSet(val novelId: Int?, val title: String?)

    /** What a book's row offers. */
    sealed interface Offer {
        /** Nothing to do, only said. */
        data class Said(val text: String) : Offer
        /** The owner's Add and Search. */
        data object Add : Offer
        data object Request : Offer
        data object Nothing : Offer
    }

    /** A line of the screen's list. */
    sealed interface Row {
        val id: String

        data class Heading(val text: String) : Row {
            override val id get() = "heading:$text"
        }
        data class Library(val held: Held, val first: Boolean) : Row {
            override val id get() = held.series.id
        }
        data class Series(val card: Card, val first: Boolean) : Row {
            override val id get() = card.id
        }
        /** The card's "Books", which folds its books away. */
        data class Books(val card: Card, val expanded: Boolean) : Row {
            override val id get() = "${card.id}/books"
        }
        data class Book(val card: Card, val entry: Entry) : Row {
            override val id get() = entry.id
        }
        data class AddAll(val card: Card) : Row {
            override val id get() = "${card.id}/all"
        }
        /** In place of [AddAll] while the author is uncertain: [ADD_ALL_OFF]. */
        data class AddAllOff(val card: Card) : Row {
            override val id get() = "${card.id}/all"
        }
        /** The fold over the series hardly anyone has. */
        data class Minor(val count: Int, val expanded: Boolean) : Row {
            override val id get() = "minor"
        }
    }

    /**
     * The page of an answer; [asked] names the author when the answer
     * doesn't. A series or book without a name is left out.
     */
    fun page(answer: AuthorCatalogueAnswer, asked: String): Page {
        // List keys must be unique whatever the server sent: a repeated one is numbered.
        val used = HashSet<String>()
        fun unique(id: String): String = if (used.add(id)) id else generateSequence(2) { it + 1 }.map { "$id#$it" }.first(used::add)

        val name = answer.author?.name.text() ?: asked.trim()
        val state = State.from(answer.catalogue?.state)

        fun entry(cardId: String, one: CatalogueEntry): Entry? {
            val title = one.title.text() ?: return null
            val number = BookSeries.position(one.position)
            return Entry(
                id = unique("$cardId/${number.orEmpty()}/$title"),
                number = number,
                title = title,
                author = one.authors.firstNotNullOfOrNull { it.text() } ?: name,
                year = one.year,
                coverUrl = one.coverUrl.text(),
                inLibrary = one.inLibrary,
                novelId = one.novelId,
                inSet = one.inSet?.let { InSet(it.novelId, it.title.text()) },
                asked = one.wanted?.let { if (it) ON_WANTED_LIST else WAITING_FOR_REVIEW },
            )
        }

        fun card(one: CatalogueSeries): Card? {
            val series = one.name.text() ?: return null
            val id = unique("series:${one.hardcoverId ?: series}")
            val entries = one.entries.mapNotNull { entry(id, it) }
            val missing = one.missing ?: entries.count { !it.inLibrary }
            return Card(
                id = id,
                hardcoverId = one.hardcoverId,
                name = series,
                url = CatalogueLinks.webAddress(one.url),
                description = one.description.text(),
                complete = one.completed == true,
                years = one.years.takeIf { it.size == 2 }?.let { it[0] to it[1] },
                coverUrl = one.coverUrl.text(),
                held = one.held ?: entries.count { it.inLibrary },
                missing = missing,
                inSets = (one.inSets ?: entries.count { it.inSet != null }).coerceAtLeast(0),
                toAdd = (one.toAdd ?: entries.count { !it.inLibrary && it.inSet == null && it.asked == null }).coerceAtLeast(0),
                entries = entries,
            )
        }

        return Page(
            name = name,
            also = answer.also.mapNotNull { it.text() }.distinct(),
            state = state,
            catalogueName = answer.catalogue?.name.text() ?: name,
            catalogueUrl = CatalogueLinks.webAddress(answer.catalogue?.url),
            uncertain = state == State.FOUND && answer.catalogue?.uncertain == true,
            canAdd = answer.canAdd,
            addAllNote = answer.addAllNote.text(),
            library = answer.library.mapNotNull { one ->
                val series = one.name.text() ?: return@mapNotNull null
                Held(
                    series = SeriesByAuthor.series(unique("library:${one.key ?: series}"), series, one.held, one.listed, one.known, one.works, one.theirs),
                    description = one.description.text(),
                    complete = one.completed == true,
                    coverUrl = one.coverUrl.text(),
                    hardcoverName = one.hardcoverName.text(),
                )
            },
            more = answer.more.mapNotNull(::card),
            minor = answer.minor.mapNotNull(::card),
        )
    }

    /** The page as the list's lines: [expanded] are the cards ([Card.id]) whose books show, [minorShown] whether the minor ones do. */
    fun rows(page: Page, expanded: Set<String>, minorShown: Boolean): List<Row> = buildList {
        fun cards(cards: List<Card>) = cards.forEachIndexed { index, card ->
            add(Row.Series(card, first = index == 0))
            if (card.entries.isNotEmpty()) {
                val open = card.id in expanded
                add(Row.Books(card, open))
                if (open) card.entries.forEach { add(Row.Book(card, it)) }
            }
            if (page.canAdd && card.toAdd > 0 && card.hardcoverId != null) {
                add(if (page.uncertain) Row.AddAllOff(card) else Row.AddAll(card))
            }
        }
        if (page.library.isNotEmpty()) {
            add(Row.Heading("In the library"))
            page.library.forEachIndexed { index, held -> add(Row.Library(held, first = index == 0)) }
        }
        if (page.more.isNotEmpty()) {
            add(Row.Heading("More on Hardcover"))
            cards(page.more)
        }
        if (page.minor.isNotEmpty()) {
            add(Row.Minor(page.minor.size, minorShown))
            if (minorShown) cards(page.minor)
        }
    }

    /** What [entry]'s row offers: the owner Add, everyone else Request while the server takes requests. */
    fun offer(entry: Entry, canAdd: Boolean, requestsOffered: Boolean): Offer = when {
        entry.inLibrary -> Offer.Said(IN_LIBRARY)
        canAdd -> entry.asked?.let(Offer::Said) ?: Offer.Add
        requestsOffered -> Offer.Request
        else -> Offer.Nothing
    }

    /** What Requests is searched for: "Undertow Ada Wren". */
    fun query(entry: Entry): String = "${entry.title} ${entry.author}".trim()

    /**
     * The page once the book [entryId] was added: its row says [label] in
     * place of the buttons, as does every other row of the same title and
     * author (the server goes by those, not by the series), and each series
     * has that many less to add (a book a set holds was never counted). The
     * same page when that book is gone from it or already said so.
     */
    fun added(page: Page, entryId: String, label: String?): Page {
        val book = (page.more + page.minor).firstNotNullOfOrNull { card -> card.entries.firstOrNull { it.id == entryId } }
        if (book == null || book.asked != null) return page
        val title = SeriesByAuthor.fold(book.title)
        val author = book.author.trim()
        val said = label.text() ?: ON_WANTED_LIST

        fun isIt(entry: Entry) = !entry.inLibrary && entry.asked == null &&
            entry.author.trim().equals(author, ignoreCase = true) && SeriesByAuthor.fold(entry.title) == title

        fun update(cards: List<Card>) = cards.map { card ->
            val marked = card.entries.filter(::isIt)
            if (marked.isEmpty()) return@map card
            val ids = marked.map { it.id }.toSet()
            card.copy(
                toAdd = (card.toAdd - marked.count { it.inSet == null }).coerceAtLeast(0),
                entries = card.entries.map { if (it.id in ids) it.copy(asked = said) else it },
            )
        }
        return page.copy(more = update(page.more), minor = update(page.minor))
    }

    // Wording

    /** "3 series in the library · 12 more on Hardcover". */
    fun totals(page: Page, locale: Locale = Locale.getDefault()): String {
        val held = "${SeriesByAuthor.seriesCount(page.library.size, locale)} in the library"
        val others = page.more.size + page.minor.size
        return if (page.state == State.FOUND && others > 0) "$held · ${number(others, locale)} more on Hardcover" else held
    }

    /** What is said about Hardcover's list; null when there is nothing to say. */
    fun stateNote(page: Page): String? = when (page.state) {
        State.FOUND -> "Series list from Hardcover: ${page.catalogueName}"
        State.LOOKING -> "Looking this author up on Hardcover. Pull down to refresh in a minute."
        State.NONE -> "Hardcover lists no series for this author."
        State.HIDDEN, State.OFF -> null
    }

    /** Said under [stateNote] while the author is uncertain; null otherwise. */
    fun uncertainNote(page: Page): String? =
        "Hardcover's author was picked by name alone and may be another writer of that name.".takeIf { page.uncertain }

    /** "3 of 9 · 1 by this author · Complete · “Sea Saga” on Hardcover". */
    fun libraryLine(held: Held, locale: Locale = Locale.getDefault()): String =
        libraryLine(SeriesByAuthor.line(held.series, locale), held)

    /** [libraryLine] read out: "3 of 9 in your library …". */
    fun spokenLibraryLine(held: Held, locale: Locale = Locale.getDefault()): String =
        libraryLine(SeriesByAuthor.spokenLine(held.series, locale), held)

    private fun libraryLine(count: String, held: Held): String = listOfNotNull(
        count,
        "Complete".takeIf { held.complete },
        held.hardcoverName?.let { "“$it” on Hardcover" },
    ).joinToString(" · ")

    /** "1 of 5 in the library · 2 in a set of the library · 1 asked for · 2010–2014 · Complete". */
    fun moreLine(card: Card, canAdd: Boolean, locale: Locale = Locale.getDefault()): String = moreLine(card, canAdd, "–", locale)

    /** [moreLine] read out: "2010 to 2012". */
    fun spokenMoreLine(card: Card, canAdd: Boolean, locale: Locale = Locale.getDefault()): String = moreLine(card, canAdd, " to ", locale)

    private fun moreLine(card: Card, canAdd: Boolean, to: String, locale: Locale): String {
        val total = card.entries.size
        return listOfNotNull(
            if (card.held > 0) "${number(card.held, locale)} of ${number(total, locale)} in the library" else "${books(total, locale)} · none in the library",
            card.inSets.takeIf { it > 0 }?.let { "${number(it, locale)} in a set of the library" },
            (card.missing - card.inSets - card.toAdd).takeIf { canAdd && it > 0 }?.let { "${number(it, locale)} asked for" },
            card.years?.let { (from, until) -> if (from == until) "$from" else "$from$to$until" },
            "Complete".takeIf { card.complete },
        ).joinToString(" · ")
    }

    /** "In a set you have: Sea, Books 1 to 3", under a book only a set in the library holds; null for any other. */
    fun setNote(entry: Entry): String? = entry.inSet?.let { set ->
        if (set.title != null) "In a set you have: ${set.title}" else "In a set you have"
    }

    /** "Add all 3 missing" (those in no set), or "Add the other 2" when some are asked for already. */
    fun addAllLabel(card: Card, locale: Locale = Locale.getDefault()): String =
        if (card.toAdd == card.missing - card.inSets) "Add all ${number(card.toAdd, locale)} missing" else "Add the other ${number(card.toAdd, locale)}"

    /** What Add all asks before it does it; [note] is [Page.addAllNote]. */
    fun addAllText(card: Card, note: String?, locale: Locale = Locale.getDefault()): String =
        "Add ${books(card.toAdd, locale)} of “${card.name}” to the wanted list? ${note.text() ?: DEFAULT_ADD_ALL_NOTE}"

    /** "7 more that hardly anyone on Hardcover has". */
    fun minorLabel(count: Int, locale: Locale = Locale.getDefault()): String = "${number(count, locale)} more that hardly anyone on Hardcover has"

    private fun books(n: Int, locale: Locale): String = "${number(n, locale)} ${if (n == 1) "book" else "books"}"
    private fun number(n: Int, locale: Locale): String = StatsFormat.grouped(n.toLong(), locale)
    private fun String?.text(): String? = this?.trim()?.takeIf { it.isNotEmpty() }
}
