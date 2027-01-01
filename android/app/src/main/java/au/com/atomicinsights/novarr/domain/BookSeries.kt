package au.com.atomicinsights.novarr.domain

import java.math.BigDecimal
import java.util.Locale
import au.com.atomicinsights.novarr.api.AudiobookSummary
import au.com.atomicinsights.novarr.api.BookSeriesDetail
import au.com.atomicinsights.novarr.api.CatalogueLink
import au.com.atomicinsights.novarr.api.NovelSummary

/**
 * Book series (Skyward, Mistborn …): grouping their books and audiobooks into
 * one tile, and the series page's rows. "Book series" throughout, because the
 * rest of the app says "series" for any work in the library. Pure, for tests.
 */
object BookSeries {
    /** What a book series name is compared by: trimmed, inner spaces collapsed, case ignored; null for none. */
    fun key(name: String?): String? = display(name)?.lowercase(Locale.ROOT)

    /** A series name as shown: trimmed, inner spaces collapsed; null when blank. */
    fun display(name: String?): String? = name?.trim()?.replace(WHITESPACE, " ")?.takeIf { it.isNotEmpty() }

    private val WHITESPACE = Regex("\\s+")

    /** A book's place in its series: "1", "2.1", "0.5"; null when unknown (or not a finite number). */
    fun position(value: Double?): String? {
        if (value == null || !value.isFinite()) return null
        if (value == Math.floor(value) && Math.abs(value) < 1e15) return value.toLong().toString()
        return BigDecimal(value.toString()).stripTrailingZeros().toPlainString()
    }

    /** One place in a grouped list: an item on its own, or a series of two or more. */
    sealed interface Tile<out T> {
        data class Single<T>(val item: T) : Tile<T>

        /** [key]: the compared name ([BookSeries.key]); [name]: as the first listed member spells it. */
        data class Group<T>(val key: String, val name: String, val items: List<T>) : Tile<T>
    }

    /**
     * Groups [items] (in their current order) by book series. A series with
     * two or more of the items becomes one [Tile.Group] placed where its first
     * member was, its members in series order (number ascending, those without
     * a number last, then by title: [order]); everything else stays where it was.
     */
    fun <T> group(
        items: List<T>,
        series: (T) -> String?,
        index: (T) -> Double?,
        title: (T) -> String,
        order: Comparator<T> = memberOrder(index, title),
    ): List<Tile<T>> {
        val members = items.groupBy { key(series(it)) }
        val placed = HashSet<String>()
        return items.mapNotNull { item ->
            val key = key(series(item))
            val group = key?.let { members[it] }
            when {
                key == null || group == null || group.size < 2 -> Tile.Single(item)
                !placed.add(key) -> null
                else -> Tile.Group(key, display(series(item))!!, group.sortedWith(order))
            }
        }
    }

    /** Series order: number ascending, items without one last, then by title ([titles]: case ignored). Stable otherwise. */
    fun <T> memberOrder(
        index: (T) -> Double?,
        title: (T) -> String,
        titles: Comparator<String> = String.CASE_INSENSITIVE_ORDER,
    ): Comparator<T> =
        compareBy<T, Double?>(nullsLast<Double>()) { index(it)?.takeIf(Double::isFinite) }
            .thenComparator { a, b -> titles.compare(title(a), title(b)) }

    /** The Library's books grouped (in the Books shelf). */
    fun books(novels: List<NovelSummary>): List<Tile<NovelSummary>> =
        group(novels, { it.series }, { it.seriesIndex }, { it.name })

    // Comic collections: related comics ("Buffy … Season 8", "… Season 9") the owner put together. A comic's
    // `series` is its collection's name and `series_index` its place in it, so they group exactly as books do.

    /** A comic's collection; null for one without, and for any other medium (a book's `series` is its book series). */
    private fun collection(novel: NovelSummary): String? = if (novel.isComic) novel.series else null

    /** Collection order: as [memberOrder], but names in natural order ("Season 9" before "Season 10"): few comics are numbered. */
    private val collectionOrder: Comparator<NovelSummary> =
        memberOrder({ it.seriesIndex }, { it.name }, AudiobookUploads::naturalOrder)

    /** The Library's comics grouped by collection (in the Comics shelf). */
    fun comics(novels: List<NovelSummary>): List<Tile<NovelSummary>> =
        group(novels, ::collection, { it.seriesIndex }, { it.name }, collectionOrder)

    /** The collection screen: the comics of collection [name] among the library's [novels], in collection order. */
    fun collectionMembers(novels: Collection<NovelSummary>, name: String): List<NovelSummary> {
        val key = key(name) ?: return emptyList()
        return novels.filter { key(collection(it)) == key }.sortedWith(collectionOrder)
    }

    /**
     * A comic's title on its collection's page, where the collection's name is
     * already the heading: "Buffy the Vampire Slayer Season 8" is "Season 8".
     * Only when [name] is [collection] (case ignored), a separator and more;
     * a bracketed rest ("(2019)") says too little on its own. Else [name] as it is.
     */
    fun collectionTitle(name: String, collection: String): String {
        val full = name.trim()
        val prefix = collection.trim()
        if (prefix.isEmpty() || !full.startsWith(prefix, ignoreCase = true)) return name
        val after = full.substring(prefix.length)
        val rest = after.trimStart(::separatesTitle)
        val stands = rest.length < after.length && !rest.startsWith("(") && rest.any(Char::isLetterOrDigit)
        return if (stands) rest else name
    }

    private fun separatesTitle(char: Char): Boolean = char.isWhitespace() || char in ":-–—,"

    /**
     * The Library grid's tiles for [visible], what [shelf] lists now. Books of
     * one book series are one tile on the Books shelf, comics of one
     * collection on the Comics shelf, unless a search or a filter hides part
     * of the shelf (a group would show only some of its members) or a
     * multi-select is on (members are selected one by one). A category tab
     * keeps grouping: it is the reader's own shelf.
     */
    fun libraryTiles(
        visible: List<NovelSummary>,
        shelf: LibraryFilter.Shelf,
        search: String,
        filter: LibraryFilter.Filter,
        origin: Origin.Filter,
        selecting: Boolean,
        choices: LibraryFilter.Choices = LibraryFilter.Choices(),
    ): List<Tile<NovelSummary>> {
        val whole = search.isBlank() && LibraryFilter.active(filter, origin, choices).isEmpty() && !selecting
        return when {
            whole && shelf == LibraryFilter.Shelf.BOOKS -> books(visible)
            whole && shelf == LibraryFilter.Shelf.COMICS -> comics(visible)
            else -> visible.map { Tile.Single(it) }
        }
    }

    /** The Listen tab's audiobooks grouped. */
    fun audiobooks(items: List<AudiobookSummary>): List<Tile<AudiobookSummary>> =
        group(items, { it.series }, { it.seriesNumber }, { it.title })

    /**
     * A series tile's reading progress: each book counts alike (a finished
     * one as all read). Null when nothing is started or everything is
     * finished, as a single cover shows no line then either.
     */
    fun readProgress(novels: List<NovelSummary>): Float? {
        if (novels.isEmpty() || novels.none { it.chaptersRead > 0 || it.finished } || novels.all { it.finished }) return null
        return novels.map { if (it.finished) 1f else it.readFraction }.average().toFloat().coerceIn(0f, 1f)
    }

    /** A series tile's listening progress: time listened over the total length. Null as for [readProgress]. */
    fun listenProgress(items: List<AudiobookSummary>): Float? {
        if (items.isEmpty() || items.none { it.started } || items.all { it.progress?.finished == true }) return null
        val total = items.sumOf { it.durationMs.coerceAtLeast(0) }
        if (total <= 0) return items.map { it.fraction }.average().toFloat()
        val heard = items.sumOf { item ->
            val duration = item.durationMs.coerceAtLeast(0)
            if (item.progress?.finished == true) duration else (item.progress?.positionMs ?: 0).coerceIn(0, duration)
        }
        return (heard.toFloat() / total).coerceIn(0f, 1f)
    }

    // The series page

    /**
     * An audiobook a row offers: [title] is its own title when it has one
     * ("Sunreach"); [foreignLanguage] its language when not the library's.
     */
    data class Listen(val audiobookId: Int, val title: String? = null, val foreignLanguage: String? = null)

    /**
     * One book of a series page. In the library: [novelId] (null when only
     * the audiobook is) and its [audiobooks]. Missing: [requestQuery] is what
     * Requests searches for.
     */
    data class Row(
        val position: Double?,
        val title: String,
        val author: String? = null,
        val year: Int? = null,
        val coverUrl: String? = null,
        val novelId: Int? = null,
        val audiobooks: List<Listen> = emptyList(),
        val requestQuery: String? = null,
    ) {
        val inLibrary: Boolean get() = novelId != null || audiobooks.isNotEmpty()
    }

    /** What the series page shows: from the server's answer, or from the members this device has. */
    data class Page(
        val name: String,
        val author: String? = null,
        val description: String? = null,
        val booksCount: Int? = null,
        val completed: Boolean? = null,
        val inLibrary: Int = 0,
        val rows: List<Row> = emptyList(),
        /** The series' catalogue pages, as sent; none until the server has answered. */
        val catalogueLinks: List<CatalogueLink> = emptyList(),
    )

    /** The page from `GET /series`, in the server's order. [name]: the name it was opened with, if the answer has none. */
    fun page(detail: BookSeriesDetail, name: String): Page {
        val rows = detail.entries.map { entry ->
            val novel = entry.novel
            val audiobooks = entry.audiobooks.map { Listen(it.id, it.title.takeIf(String::isNotBlank), it.foreignLanguage) }
                .ifEmpty { novel?.audiobookParts.orEmpty().map { Listen(it.id, it.title?.takeIf(String::isNotBlank), it.foreignLanguage) } }
            val title = entry.title?.takeIf { it.isNotBlank() } ?: novel?.name ?: entry.audiobooks.firstOrNull()?.title ?: "Untitled"
            val author = entry.author?.takeIf { it.isNotBlank() } ?: novel?.authorOrNull ?: entry.audiobooks.firstOrNull()?.authorOrNull
            val held = novel != null || audiobooks.isNotEmpty()
            Row(
                position = entry.position?.takeIf { it.isFinite() },
                title = title,
                author = author,
                year = entry.year,
                coverUrl = entry.coverUrl?.takeIf { it.isNotBlank() } ?: novel?.coverUrl ?: entry.audiobooks.firstOrNull()?.coverUrl,
                novelId = novel?.id,
                audiobooks = audiobooks,
                // Only a missing book is requested; the server's query, else title and author.
                requestQuery = if (held) null else entry.requestQuery?.takeIf { it.isNotBlank() } ?: listOfNotNull(title, author).joinToString(" "),
            )
        }
        return Page(
            name = display(detail.name) ?: display(name) ?: name,
            author = detail.authorOrNull,
            description = detail.descriptionOrNull,
            booksCount = detail.booksCount?.takeIf { it > 0 },
            completed = detail.completed,
            inLibrary = detail.inLibrary ?: rows.count { it.inLibrary },
            rows = rows,
            catalogueLinks = detail.catalogueLinks,
        )
    }

    /**
     * The page from what this device has: the series' [novels] and
     * [audiobooks] (each list may hold others: only those of series [name]
     * are used, plus the books of its audiobooks). A book's row lists its
     * audiobooks; an audiobook without a listed book is a row of its own.
     * A comic's `series` is its collection, never a book series: left out.
     */
    fun localPage(name: String, novels: List<NovelSummary>, audiobooks: List<AudiobookSummary>): Page {
        val key = key(name)
        val ours = audiobooks.filter { key(it.series) == key }.distinctBy { it.id }
        val bookIds = ours.mapNotNull { it.novelId }.toSet()
        val books = novels.filter { (!it.isComic && key(it.series) == key) || it.id in bookIds }.distinctBy { it.id }
        val rows = books.map { novel ->
            val listen = novel.audiobookParts.map { Listen(it.id, it.title?.takeIf(String::isNotBlank), it.foreignLanguage ?: ours.firstOrNull { o -> o.id == it.id }?.foreignLanguage) }
                .ifEmpty { ours.filter { it.novelId == novel.id }.map { Listen(it.id, it.title.takeIf(String::isNotBlank), it.foreignLanguage) } }
            Row(novel.seriesIndex, novel.name, novel.authorOrNull, coverUrl = novel.coverUrl, novelId = novel.id, audiobooks = listen)
        } + ours.filter { item -> books.none { it.id == item.novelId } }.map { item ->
            Row(item.seriesNumber, item.title, item.authorOrNull, coverUrl = item.coverUrl, audiobooks = listOf(Listen(item.id, foreignLanguage = item.foreignLanguage)))
        }
        val authors = rows.mapNotNull { it.author?.trim()?.takeIf(String::isNotEmpty) }.distinctBy { it.lowercase(Locale.ROOT) }
        return Page(
            name = display(name) ?: name,
            author = authors.singleOrNull(),
            inLibrary = rows.size,
            rows = rows.sortedWith(memberOrder({ it.position }, { it.title })),
        )
    }

    /** Whether a row's author is worth showing: it differs from the series' (case and spacing ignored). */
    fun showsAuthor(row: Row, seriesAuthor: String?): Boolean {
        val author = key(row.author) ?: return false
        return author != key(seriesAuthor)
    }

    /** "1 book", "4 books" (the same for "audiobook"). */
    fun count(n: Int, noun: String): String = if (n == 1) "1 $noun" else "$n ${noun}s"
}
